<?php
/**
 * Turns a form submission into a lead: contact (deduped), deal in the form's target
 * stage, timeline entry, and the form-submitted event.
 *
 * Transport-agnostic: the front-end handler does spam checks, then calls submit().
 *
 * @package LeadNest
 */

namespace LeadNest\Services;

use LeadNest\Events;
use LeadNest\Exceptions\NotFoundException;
use LeadNest\Exceptions\ValidationException;
use LeadNest\Models\Activity;
use LeadNest\Models\Deal;
use LeadNest\Models\Form;
use LeadNest\Models\Pipeline;
use LeadNest\Models\Product;
use LeadNest\Models\Stage;
use LeadNest\Support\Clock;
use LeadNest\Support\Phone;

defined( 'ABSPATH' ) || exit;

class FormSubmissionService {

	const TEXT_MAX    = 500;
	const MESSAGE_MAX = 2000;

	private FormService $forms;
	private LeadService $leads;
	private DealService $deals;
	private ActivityService $activities;
	private TrackingService $tracking;

	public function __construct( ?FormService $forms = null, ?LeadService $leads = null, ?DealService $deals = null, ?ActivityService $activities = null, ?TrackingService $tracking = null ) {
		$this->forms      = $forms ?? new FormService();
		$this->activities = $activities ?? new ActivityService();
		$this->leads      = $leads ?? new LeadService( null, $this->activities );
		$this->deals      = $deals ?? new DealService( null, $this->activities );
		$this->tracking   = $tracking ?? new TrackingService();
	}

	/**
	 * @param array<string,mixed> $raw     Answers keyed by field ID.
	 * @param array{page_url?:string,visitor_id?:?string} $context Where the form was submitted
	 *        from, and the ln_vid cookie (tracked-link attribution).
	 * @return array{contact:array,deal:?array,created:bool,message:string}
	 * @throws ValidationException Field ID => message, shown next to each field.
	 * @throws NotFoundException   Form missing or paused.
	 */
	public function submit( int $form_id, array $raw, array $context = array() ): array {
		$form = $this->forms->get( $form_id );
		if ( ! $form['is_active'] ) {
			throw new NotFoundException( __( 'This form is not accepting submissions right now.', 'leadnest' ) );
		}

		$values = $this->validate( $form, $raw );
		$page   = $this->page_context( (string) ( $context['page_url'] ?? '' ) );

		// Did this visitor arrive through a tracked product link? (Last click wins.)
		$visitor = (string) ( $context['visitor_id'] ?? '' );
		$touch   = $visitor ? $this->tracking->last_touch( $visitor ) : null;
		// The product they picked, else the one whose link they clicked.
		$product = $values['product'] ?? ( $touch['product'] ?? null );

		$contact_input = array_filter(
			array(
				'name'  => $values['name'] ?? '',
				'phone' => $values['phone'] ?? '',
				'email' => $values['email'] ?? '',
				'city'  => $values['city'] ?? '',
			),
			'strlen'
		) + array(
			'source'        => 'form',
			'source_detail' => array_filter(
				array(
					'form_id' => $form['id'],
					'form'    => $form['name'],
					'product' => $product['name'] ?? null,
				) + $page
			),
			'tags'          => $form['tags_to_apply'],
		);

		if ( $touch ) {
			// Credit the social post: source "tracked_link", tagged with the product.
			$contact_input['source']                        = 'tracked_link';
			$contact_input['source_detail']['tracked_link'] = TrackingService::touch_summary( $touch );
			if ( $touch['product'] ) {
				$contact_input['tags'][] = $touch['product']['name'];
			}
		}

		$outcome = $this->leads->create(
			$contact_input,
			array(
				'on_duplicate' => 'merge',
				'activity'     => array( 'via' => 'form', 'form' => $form['name'] ),
			)
		);
		$contact = $outcome['contact'];

		if ( $touch ) {
			$this->tracking->mark_converted( $visitor, $contact, $touch );
		}

		[ $deal, $reused ] = $form['settings']['create_deal'] ? $this->deal_for( $form, $contact, $product ) : array( null, false );

		if ( $touch ) {
			$page['tracked_link'] = TrackingService::touch_summary( $touch );
		}
		$this->log_submission( $form, $contact, $deal, $values, $page, $reused );
		Form::record_submission( $form['id'], Clock::now() );

		do_action( Events::FORM_SUBMITTED, $form, $contact, $deal, $values, $page );

		return array(
			'contact' => $contact,
			'deal'    => $deal,
			'created' => $outcome['created'],
			'message' => $form['success_message'],
		);
	}

	/**
	 * Validates answers against the form's fields.
	 *
	 * @return array<string,mixed> Values keyed by field type for standard fields
	 *                             (product => product row), and by field ID for custom text.
	 */
	public function validate( array $form, array $raw ): array {
		$values = array();
		$errors = array();

		foreach ( $form['fields'] as $field ) {
			$id    = $field['id'];
			$input = $raw[ $id ] ?? '';
			$input = is_scalar( $input ) ? trim( (string) $input ) : '';
			$key   = 'text' === $field['type'] ? $id : $field['type'];

			if ( '' === $input ) {
				if ( $field['required'] ) {
					$errors[ $id ] = __( 'This field is required.', 'leadnest' );
				}
				continue;
			}

			switch ( $field['type'] ) {
				case 'phone':
					$phone = Phone::normalize( $input );
					if ( ! $phone ) {
						$errors[ $id ] = __( 'Enter a valid phone number, e.g. 0300 1234567.', 'leadnest' );
					}
					$values[ $key ] = $phone;
					break;
				case 'email':
					$email = sanitize_email( $input );
					if ( ! is_email( $email ) ) {
						$errors[ $id ] = __( 'Enter a valid email address.', 'leadnest' );
					}
					$values[ $key ] = strtolower( $email );
					break;
				case 'product':
					$product = Product::find( (int) $input );
					if ( ! $product ) {
						$errors[ $id ] = __( 'Choose a product from the list.', 'leadnest' );
					}
					$values[ $key ] = $product;
					break;
				case 'message':
					$values[ $key ] = mb_substr( sanitize_textarea_field( $input ), 0, self::MESSAGE_MAX );
					break;
				default:
					$values[ $key ] = mb_substr( sanitize_text_field( $input ), 0, self::TEXT_MAX );
			}
		}

		// Optional phone and email fields can't both be left empty: we need a way to reply.
		if ( ! $errors && empty( $values['phone'] ) && empty( $values['email'] ) ) {
			foreach ( $form['fields'] as $field ) {
				if ( in_array( $field['type'], array( 'phone', 'email' ), true ) ) {
					$errors[ $field['id'] ] = __( 'Enter a phone number or email so we can reply.', 'leadnest' );
					break;
				}
			}
		}

		if ( $errors ) {
			throw new ValidationException( $errors, __( 'Please check the highlighted fields.', 'leadnest' ) );
		}
		return $values;
	}

	/**
	 * The contact's open deal in the target pipeline if there is one (repeat enquiries
	 * shouldn't create duplicate deals), otherwise a new deal in the target stage.
	 *
	 * @return array{0:?array,1:bool} Deal and whether it already existed.
	 */
	private function deal_for( array $form, array $contact, ?array $product ): array {
		[ $pipeline_id, $stage_id ] = $this->target( $form );
		if ( ! $pipeline_id ) {
			return array( null, false );
		}

		$existing = Deal::first(
			array(
				'contact_id'  => $contact['id'],
				'pipeline_id' => $pipeline_id,
				'status'      => 'open',
			),
			'updated_at DESC'
		);
		if ( $existing ) {
			return array( $this->deals->get( $existing['id'] ), true );
		}

		$deal = $this->deals->create(
			array_filter(
				array(
					'contact_id'  => $contact['id'],
					'pipeline_id' => $pipeline_id,
					'stage_id'    => $stage_id,
					'title'       => $product['name'] ?? $form['name'],
					'value'       => $product['price'] ?? null,
					'product_id'  => $product['id'] ?? null,
				),
				static fn( $value ) => null !== $value
			)
		);
		return array( $deal, false );
	}

	/**
	 * Form target, falling back gracefully if its stage or pipeline was deleted since.
	 *
	 * @return array{0:?int,1:?int}
	 */
	private function target( array $form ): array {
		$stage = $form['target_stage_id'] ? Stage::find( $form['target_stage_id'] ) : null;
		if ( $stage ) {
			return array( $stage['pipeline_id'], $stage['id'] );
		}
		$pipeline = ( $form['target_pipeline_id'] ? Pipeline::find( $form['target_pipeline_id'] ) : null ) ?? Pipeline::default_pipeline();
		return array( $pipeline['id'] ?? null, null );
	}

	private function log_submission( array $form, array $contact, ?array $deal, array $values, array $page, bool $reused ): void {
		$answers = array();
		foreach ( $form['fields'] as $field ) {
			$key   = 'text' === $field['type'] ? $field['id'] : $field['type'];
			$value = $values[ $key ] ?? null;
			if ( null === $value || '' === $value ) {
				continue;
			}
			$answers[] = array(
				'label' => $field['label'],
				'value' => 'product' === $field['type'] ? $value['name'] : $value,
			);
		}

		$this->activities->log(
			Activity::TYPE_FORM_SUBMIT,
			$contact['id'],
			$deal['id'] ?? null,
			// form_id must stay the first key: FormService::submissions() matches on it.
			array(
				'form_id'     => $form['id'],
				'form'        => $form['name'],
				'fields'      => $answers,
				'deal_reused' => $reused,
			) + $page,
			array( 'user_id' => null )
		);
	}

	/**
	 * Page URL and UTM parameters, for attribution.
	 *
	 * @return array<string,string>
	 */
	private function page_context( string $url ): array {
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return array();
		}
		$context = array( 'page_url' => mb_substr( $url, 0, 500 ) );
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content' ) as $key ) {
			if ( ! empty( $query[ $key ] ) && is_string( $query[ $key ] ) ) {
				$context[ $key ] = mb_substr( sanitize_text_field( $query[ $key ] ), 0, 100 );
			}
		}
		return $context;
	}
}
