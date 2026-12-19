<?php
/**
 * Executes one automation action. Every action reports what it did in one line
 * (shown in the run log and on the contact timeline) and never throws for expected
 * situations: "nothing to do" is "skipped", a channel refusing to send is "failed".
 *
 * The run context ($ctx) is passed by reference: actions add what later actions need
 * (e.g. create_deal stores deal_id, send_reply stores conversation_id).
 *
 * @package LeadNest
 */

namespace LeadNest\Automation;

use LeadNest\Capabilities;
use LeadNest\Exceptions\ConflictException;
use LeadNest\Exceptions\NotFoundException;
use LeadNest\Exceptions\ValidationException;
use LeadNest\Models\Activity;
use LeadNest\Models\Contact;
use LeadNest\Models\Conversation;
use LeadNest\Models\Deal;
use LeadNest\Models\Product;
use LeadNest\Models\Stage;
use LeadNest\Models\TrackedLink;
use LeadNest\Services\ActivityService;
use LeadNest\Services\DealService;
use LeadNest\Services\InboxService;
use LeadNest\Services\LeadService;
use LeadNest\Services\TaskService;
use LeadNest\Services\TeamService;
use LeadNest\Services\TrackingService;
use LeadNest\Support\Clock;
use LeadNest\Support\Money;
use LeadNest\Support\Tags;

defined( 'ABSPATH' ) || exit;

class ActionRunner {

	const DONE    = 'done';
	const SKIPPED = 'skipped';
	const FAILED  = 'failed';
	const WAIT    = 'wait';

	private ActivityService $activities;

	public function __construct( ?ActivityService $activities = null ) {
		$this->activities = $activities ?? new ActivityService();
	}

	/**
	 * @return array{status:string,summary:string,until?:string}
	 */
	public function run( array $action, array &$ctx, array $automation ): array {
		try {
			$method = 'do_' . $action['type'];
			if ( ! method_exists( $this, $method ) ) {
				return $this->result( self::FAILED, __( 'Unknown action.', 'leadnest' ) );
			}
			if ( 'wait' !== $action['type'] && empty( $ctx['contact_id'] ) ) {
				return $this->result( self::SKIPPED, __( 'No contact to act on.', 'leadnest' ) );
			}
			return $this->$method( $action, $ctx, $automation );
		} catch ( ValidationException | ConflictException | NotFoundException $e ) {
			return $this->result( self::FAILED, $e->getMessage() );
		}
	}

	private function do_create_deal( array $action, array &$ctx ): array {
		$stage = Stage::find( (int) $action['stage_id'] );
		if ( ! $stage ) {
			return $this->result( self::FAILED, __( 'The stage no longer exists.', 'leadnest' ) );
		}
		$contact  = Contact::find( (int) $ctx['contact_id'] );
		$existing = Deal::first(
			array(
				'contact_id'  => $contact['id'],
				'pipeline_id' => $stage['pipeline_id'],
				'status'      => 'open',
			),
			'updated_at DESC'
		);

		// One open deal per contact per pipeline: advance it rather than duplicate it.
		if ( $existing ) {
			$ctx['deal_id'] = $existing['id'];
			$current        = Stage::find( $existing['stage_id'] );
			if ( $current && $current['position'] < $stage['position'] ) {
				( new DealService() )->move( $existing['id'], $stage['id'] );
				/* translators: %s: stage name. */
				return $this->result( self::DONE, sprintf( __( 'Moved the existing deal to %s', 'leadnest' ), $stage['name'] ) );
			}
			/* translators: %s: stage name. */
			return $this->result( self::SKIPPED, sprintf( __( 'Already has an open deal (in %s)', 'leadnest' ), $current['name'] ?? '?' ) );
		}

		$product = $this->product( $ctx );
		$title   = ! empty( $action['title'] ) ? $this->render( $action['title'], $ctx ) : ( $product['name'] ?? $contact['name'] );
		$deal    = ( new DealService() )->create(
			array_filter(
				array(
					'contact_id'    => $contact['id'],
					'pipeline_id'   => $stage['pipeline_id'],
					'stage_id'      => $stage['id'],
					'title'         => $title,
					'value'         => $product['price'] ?? null,
					'product_id'    => $product['id'] ?? null,
					'owner_user_id' => $contact['owner_user_id'],
				),
				static fn( $v ) => null !== $v
			)
		);
		$ctx['deal_id'] = $deal['id'];
		/* translators: 1: deal title, 2: stage name. */
		return $this->result( self::DONE, sprintf( __( 'Created deal “%1$s” in %2$s', 'leadnest' ), $deal['title'], $stage['name'] ) );
	}

	private function do_move_deal( array $action, array &$ctx ): array {
		$deal  = Matcher::deal( $ctx );
		$stage = Stage::find( (int) $action['stage_id'] );
		if ( ! $deal ) {
			return $this->result( self::SKIPPED, __( 'The contact has no open deal to move.', 'leadnest' ) );
		}
		if ( ! $stage ) {
			return $this->result( self::FAILED, __( 'The stage no longer exists.', 'leadnest' ) );
		}
		if ( $deal['stage_id'] === $stage['id'] ) {
			/* translators: %s: stage name. */
			return $this->result( self::SKIPPED, sprintf( __( 'Deal is already in %s', 'leadnest' ), $stage['name'] ) );
		}
		( new DealService() )->move( $deal['id'], $stage['id'] );
		$ctx['deal_id'] = $deal['id'];
		/* translators: %s: stage name. */
		return $this->result( self::DONE, sprintf( __( 'Moved the deal to %s', 'leadnest' ), $stage['name'] ) );
	}

	private function do_add_tag( array $action, array &$ctx ): array {
		return $this->change_tag( $action, $ctx, true );
	}

	private function do_remove_tag( array $action, array &$ctx ): array {
		return $this->change_tag( $action, $ctx, false );
	}

	private function change_tag( array $action, array $ctx, bool $add ): array {
		$tag = trim( $this->render( $action['tag'], $ctx ) );
		if ( '' === $tag ) {
			return $this->result( self::SKIPPED, __( 'The tag came out empty (no product?).', 'leadnest' ) );
		}
		$contact = Contact::find( (int) $ctx['contact_id'] );
		$tags    = $add ? Tags::merge( $contact['tags'], array( $tag ) ) : Tags::remove( $contact['tags'], array( $tag ) );
		if ( $tags === $contact['tags'] ) {
			/* translators: %s: tag. */
			return $this->result( self::SKIPPED, sprintf( $add ? __( 'Already tagged “%s”', 'leadnest' ) : __( 'Not tagged “%s”', 'leadnest' ), $tag ) );
		}
		( new LeadService() )->update( $contact['id'], array( 'tags' => $tags ) );
		/* translators: %s: tag. */
		return $this->result( self::DONE, sprintf( $add ? __( 'Tagged “%s”', 'leadnest' ) : __( 'Removed tag “%s”', 'leadnest' ), $tag ) );
	}

	private function do_assign( array $action, array &$ctx, array $automation ): array {
		$user_id = 'fixed' === $action['mode'] ? (int) ( $action['user_id'] ?? 0 ) : $this->next_round_robin( $automation['id'] );
		if ( ! $user_id ) {
			return $this->result( self::SKIPPED, __( 'Nobody on the team to assign to.', 'leadnest' ) );
		}
		Contact::update( (int) $ctx['contact_id'], array( 'owner_user_id' => $user_id ) );
		$deal = Matcher::deal( $ctx );
		if ( $deal ) {
			Deal::update( $deal['id'], array( 'owner_user_id' => $user_id ) );
		}
		if ( ! empty( $ctx['conversation_id'] ) ) {
			Conversation::update( (int) $ctx['conversation_id'], array( 'assigned_user_id' => $user_id ) );
		}
		$names = ( new TeamService() )->names( array( $user_id ) );
		/* translators: %s: team member name. */
		return $this->result( self::DONE, sprintf( __( 'Assigned to %s', 'leadnest' ), $names[ $user_id ] ?? '#' . $user_id ) );
	}

	private function do_send_reply( array $action, array &$ctx ): array {
		$inbox        = new InboxService();
		$conversation = null;
		if ( 'whatsapp' === $action['channel'] ) {
			$conversation = $inbox->start_conversation( Contact::find( (int) $ctx['contact_id'] ), 'whatsapp' );
			if ( ! $conversation ) {
				return $this->result( self::SKIPPED, __( 'The contact has no phone number for WhatsApp.', 'leadnest' ) );
			}
		} else {
			$conversation = ! empty( $ctx['conversation_id'] ) ? Conversation::find( (int) $ctx['conversation_id'] ) : null;
			// Else where we last spoke to them, else WhatsApp if we have their number.
			$conversation = $conversation ?? Conversation::first( array( 'contact_id' => (int) $ctx['contact_id'] ), 'last_message_at DESC' );
			$conversation = $conversation ?? $inbox->start_conversation( Contact::find( (int) $ctx['contact_id'] ), 'whatsapp' );
			if ( ! $conversation ) {
				return $this->result( self::SKIPPED, __( 'No conversation with this contact and no phone number to message.', 'leadnest' ) );
			}
		}
		return $this->send( $conversation, $action['message'], $ctx );
	}

	/**
	 * Private reply to a comment. The live Instagram/Facebook adapters send replies in
	 * comment threads as private replies (a DM to the commenter); see Channels/Meta.
	 */
	private function do_send_dm( array $action, array &$ctx ): array {
		$conversation = ! empty( $ctx['conversation_id'] ) ? Conversation::find( (int) $ctx['conversation_id'] ) : null;
		if ( ! $conversation ) {
			return $this->result( self::SKIPPED, __( 'There is no comment or conversation to reply to.', 'leadnest' ) );
		}
		return $this->send( $conversation, $action['message'], $ctx );
	}

	private function send( array $conversation, string $template, array &$ctx ): array {
		$message                = ( new InboxService() )->reply( $conversation['id'], $this->render( $template, $ctx ), array( 'user_id' => null, 'automation' => true ) );
		$ctx['conversation_id'] = $conversation['id'];
		$channel                = $this->channel_label( $conversation['channel'] );
		if ( 'failed' === $message['channel_status'] ) {
			/* translators: 1: channel, 2: error. */
			return $this->result( self::FAILED, sprintf( __( 'Could not send on %1$s: %2$s', 'leadnest' ), $channel, $message['attachments']['error'] ?? '' ) );
		}
		/* translators: %s: channel name. */
		return $this->result( self::DONE, sprintf( __( 'Sent a message on %s', 'leadnest' ), $channel ) );
	}

	private function do_create_task( array $action, array &$ctx ): array {
		$deal     = Matcher::deal( $ctx );
		$contact  = Contact::find( (int) $ctx['contact_id'] );
		$assignee = $deal['owner_user_id'] ?? null;
		if ( ! $assignee && ! empty( $ctx['conversation_id'] ) ) {
			$assignee = Conversation::find( (int) $ctx['conversation_id'] )['assigned_user_id'] ?? null;
		}
		$assignee = $assignee ?: $contact['owner_user_id'];

		$task = ( new TaskService() )->create(
			array(
				'title'            => $this->render( $action['title'], $ctx ),
				'contact_id'       => $contact['id'],
				'deal_id'          => $deal['id'] ?? null,
				'due_at'           => gmdate( 'Y-m-d H:i:s', time() + 60 * (int) ( $action['due_minutes'] ?? 60 ) ),
				'assigned_user_id' => $assignee,
			)
		);
		/* translators: %s: task title. */
		return $this->result( self::DONE, sprintf( __( 'Created task “%s”', 'leadnest' ), $task['title'] ) );
	}

	private function do_wait( array $action ): array {
		$minutes = (int) $action['minutes'];
		return array(
			'status'  => self::WAIT,
			/* translators: %d: minutes. */
			'summary' => sprintf( _n( 'Waiting %d minute', 'Waiting %d minutes', $minutes, 'leadnest' ), $minutes ),
			'until'   => gmdate( 'Y-m-d H:i:s', time() + 60 * $minutes ),
		);
	}

	private function do_add_note( array $action, array &$ctx ): array {
		$this->activities->log( Activity::TYPE_NOTE, (int) $ctx['contact_id'], $ctx['deal_id'] ?? null, array( 'body' => $this->render( $action['text'], $ctx ), 'automation' => true ), array( 'user_id' => null ) );
		return $this->result( self::DONE, __( 'Added a note', 'leadnest' ) );
	}

	// Helpers.

	/**
	 * Fills placeholders: {name} {first_name} {product} {price} {link} {channel} {stage}.
	 */
	public function render( string $template, array $ctx ): string {
		if ( ! str_contains( $template, '{' ) ) {
			return $template;
		}
		$contact = ! empty( $ctx['contact_id'] ) ? Contact::find( (int) $ctx['contact_id'] ) : null;
		$product = $this->product( $ctx );
		$deal    = Matcher::deal( $ctx );
		$stage   = $deal ? Stage::find( $deal['stage_id'] ) : null;
		$name    = (string) ( $contact['name'] ?? '' );

		return strtr(
			$template,
			array(
				'{name}'       => $name,
				'{first_name}' => strtok( $name, ' ' ) ?: $name,
				'{product}'    => $product['name'] ?? '',
				'{price}'      => $product ? Money::format( (float) $product['price'] ) : '',
				'{link}'       => $product ? $this->product_link( $product['id'], (string) ( $ctx['channel'] ?? '' ) ) : '',
				'{channel}'    => $this->channel_label( (string) ( $ctx['channel'] ?? '' ) ),
				'{stage}'      => $stage['name'] ?? '',
			)
		);
	}

	private function product( array $ctx ): ?array {
		if ( ! empty( $ctx['product_id'] ) ) {
			return Product::find( (int) $ctx['product_id'] );
		}
		$deal = Matcher::deal( $ctx );
		return $deal && $deal['product_id'] ? Product::find( $deal['product_id'] ) : null;
	}

	/** The product's tracked link for this channel (Instagram's if there is none). */
	private function product_link( int $product_id, string $channel ): string {
		$link = TrackedLink::first( array( 'product_id' => $product_id, 'channel' => in_array( $channel, TrackedLink::CHANNELS, true ) ? $channel : 'instagram' ) )
			?? TrackedLink::first( array( 'product_id' => $product_id ) );
		return $link ? TrackingService::url_for( $link['code'] ) : '';
	}

	/**
	 * Next agent in turn for this automation. Agents are users with the CRM Agent role;
	 * if there are none, anyone on the CRM team.
	 */
	private function next_round_robin( int $automation_id ): int {
		$ids = array_map( 'intval', get_users( array( 'role' => Capabilities::AGENT_ROLE, 'fields' => 'ID', 'orderby' => 'ID' ) ) );
		if ( ! $ids ) {
			$ids = array_column( ( new TeamService() )->members(), 'id' );
			sort( $ids );
		}
		if ( ! $ids ) {
			return 0;
		}
		$option = 'leadnest_rr_' . $automation_id;
		$index  = (int) get_option( $option, -1 ) + 1;
		update_option( $option, $index % count( $ids ), false );
		return $ids[ $index % count( $ids ) ];
	}

	private function channel_label( string $channel ): string {
		$labels = array(
			'instagram' => __( 'Instagram', 'leadnest' ),
			'facebook'  => __( 'Facebook', 'leadnest' ),
			'whatsapp'  => __( 'WhatsApp', 'leadnest' ),
			'website'   => __( 'website chat', 'leadnest' ),
		);
		return $labels[ $channel ] ?? $channel;
	}

	private function result( string $status, string $summary ): array {
		return array(
			'status'  => $status,
			'summary' => $summary,
			'at'      => Clock::now(),
		);
	}
}
