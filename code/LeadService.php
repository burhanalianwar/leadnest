<?php
/**
 * Contacts: validation, create/update/delete, dedupe and merge, bulk actions.
 *
 * Every entry point that creates people (admin UI, CSV import, forms, channel
 * webhooks) goes through create(), so dedupe and sanitizing happen in one place.
 *
 * @package LeadNest
 */

namespace LeadNest\Services;

use LeadNest\Events;
use LeadNest\Exceptions\ConflictException;
use LeadNest\Exceptions\NotFoundException;
use LeadNest\Exceptions\ValidationException;
use LeadNest\Installer;
use LeadNest\Models\Activity;
use LeadNest\Models\Contact;
use LeadNest\Models\Deal;
use LeadNest\Models\Task;
use LeadNest\Support\Phone;
use LeadNest\Support\Sources;
use LeadNest\Support\Tags;

defined( 'ABSPATH' ) || exit;

class LeadService {

	/**
	 * Dedupe order from the spec: field => columns it is compared against. A phone
	 * number is also matched against WhatsApp numbers (and vice versa) because it is
	 * the same person whichever field it was saved in.
	 */
	const IDENTITY_ORDER = array(
		'phone'            => array( 'phone', 'whatsapp_number' ),
		'email'            => array( 'email' ),
		'instagram_handle' => array( 'instagram_handle' ),
		'facebook_psid'    => array( 'facebook_psid' ),
		'whatsapp_number'  => array( 'whatsapp_number', 'phone' ),
	);

	/** Fields copied onto an existing contact during a merge, only when it has no value yet. */
	const MERGE_FILL = array( 'name', 'phone', 'email', 'instagram_handle', 'facebook_psid', 'whatsapp_number', 'city', 'owner_user_id' );

	const BULK_LIMIT = 500;

	private TeamService $team;
	private ActivityService $activities;

	public function __construct( ?TeamService $team = null, ?ActivityService $activities = null ) {
		$this->team       = $team ?? new TeamService();
		$this->activities = $activities ?? new ActivityService( $this->team );
	}

	public function get( int $id ): array {
		$contact = Contact::find( $id );
		if ( ! $contact ) {
			throw NotFoundException::for( __( 'Contact', 'leadnest' ), $id );
		}
		return $contact;
	}

	/**
	 * @param array<string,mixed> $input
	 * @param array{on_duplicate?:string,activity?:array} $opts
	 *        on_duplicate: "error" (admin UI: tell the user) or "merge" (events/imports: attach to the existing contact).
	 *        activity: extra payload for the timeline entry (e.g. which form or import created the contact).
	 * @return array{contact:array,created:bool}
	 */
	public function create( array $input, array $opts = array() ): array {
		$data = $this->sanitize( $input, false );

		$duplicate = $this->find_duplicate( $data );
		if ( $duplicate ) {
			if ( ( $opts['on_duplicate'] ?? 'error' ) !== 'merge' ) {
				throw new ConflictException(
					/* translators: 1: field label, e.g. "phone number". 2: existing contact name. */
					sprintf( __( 'A contact with this %1$s already exists: %2$s.', 'leadnest' ), $this->field_label( $duplicate['field'] ), $duplicate['contact']['name'] ),
					array(
						'contact_id' => $duplicate['contact']['id'],
						'field'      => $duplicate['field'],
					)
				);
			}
			return array(
				'contact' => $this->merge_into( $duplicate['contact'], $data, $duplicate['field'], $opts['activity'] ?? array() ),
				'created' => false,
			);
		}

		$data += array(
			'source' => 'manual',
			'tags'   => array(),
		);
		$id      = Contact::insert( $data );
		$contact = Contact::find( $id );

		$this->activities->log( Activity::TYPE_CONTACT_CREATED, $id, null, array( 'source' => $contact['source'] ) + ( $opts['activity'] ?? array() ) );
		do_action( Events::CONTACT_CREATED, $contact, $opts['activity'] ?? array() );
		foreach ( $contact['tags'] as $tag ) {
			do_action( Events::TAG_ADDED, $id, $tag );
		}

		return array(
			'contact' => $contact,
			'created' => true,
		);
	}

	/**
	 * @param array<string,mixed> $input Only the keys present are changed.
	 */
	public function update( int $id, array $input ): array {
		$contact = $this->get( $id );
		$data    = $this->sanitize( $input, true );

		// Identity fields must stay unique; changing them to another contact's value is a conflict.
		$changed_identity = array_filter(
			array_intersect_key( $data, self::IDENTITY_ORDER ),
			static fn( $value, $field ) => null !== $value && $value !== $contact[ $field ],
			ARRAY_FILTER_USE_BOTH
		);
		$duplicate = $changed_identity ? $this->find_duplicate( $changed_identity, $id ) : null;
		if ( $duplicate ) {
			throw new ConflictException(
				/* translators: 1: field label, e.g. "phone". 2: other contact's name. */
				sprintf( __( 'Another contact already has this %1$s: %2$s.', 'leadnest' ), $this->field_label( $duplicate['field'] ), $duplicate['contact']['name'] ),
				array(
					'contact_id' => $duplicate['contact']['id'],
					'field'      => $duplicate['field'],
				)
			);
		}

		$changed = array_keys( array_filter( $data, static fn( $value, $field ) => $value !== $contact[ $field ], ARRAY_FILTER_USE_BOTH ) );
		if ( ! $changed ) {
			return $contact;
		}

		Contact::update( $id, $data );
		$this->activities->log( Activity::TYPE_CONTACT_UPDATED, $id, null, array( 'fields' => $changed ) );
		if ( isset( $data['tags'] ) ) {
			$this->fire_new_tags( $id, $contact['tags'], $data['tags'] );
		}
		return Contact::find( $id );
	}

	/**
	 * Deletes the contact and everything hanging off it.
	 */
	public function delete( int $id ): void {
		global $wpdb;
		$this->get( $id );

		$conversations = Installer::table( 'conversations' );
		$messages      = Installer::table( 'messages' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$wpdb->query( $wpdb->prepare( "DELETE m FROM {$messages} m INNER JOIN {$conversations} cv ON cv.id = m.conversation_id WHERE cv.contact_id = %d", $id ) );
		$wpdb->delete( $conversations, array( 'contact_id' => $id ), array( '%d' ) );

		Task::delete_where( array( 'contact_id' => $id ) );
		Activity::delete_where( array( 'contact_id' => $id ) );
		Deal::delete_where( array( 'contact_id' => $id ) );
		Contact::delete( $id );
	}

	/**
	 * @param int[]    $ids
	 * @param string[] $add
	 * @param string[] $remove
	 * @return int Contacts changed.
	 */
	public function bulk_tag( array $ids, array $add, array $remove = array() ): int {
		$add    = Tags::normalize( $add );
		$remove = Tags::normalize( $remove );
		if ( ! $add && ! $remove ) {
			throw ValidationException::field( 'tags', __( 'Choose at least one tag.', 'leadnest' ) );
		}

		$changed = 0;
		foreach ( Contact::find_many( $this->bulk_ids( $ids ) ) as $contact ) {
			$tags = Tags::remove( Tags::merge( $contact['tags'], $add ), $remove );
			if ( $tags !== $contact['tags'] ) {
				Contact::update( $contact['id'], array( 'tags' => $tags ) );
				$this->fire_new_tags( $contact['id'], $contact['tags'], $tags );
				++$changed;
			}
		}
		return $changed;
	}

	/**
	 * @param int[]    $ids
	 * @param int|null $owner_user_id Null unassigns.
	 * @return int Contacts changed.
	 */
	public function bulk_assign( array $ids, $owner_user_id ): int {
		$owner   = $this->team->sanitize_member( $owner_user_id, 'owner_user_id' );
		$changed = 0;
		foreach ( Contact::find_many( $this->bulk_ids( $ids ) ) as $contact ) {
			if ( $contact['owner_user_id'] !== $owner ) {
				Contact::update( $contact['id'], array( 'owner_user_id' => $owner ) );
				++$changed;
			}
		}
		return $changed;
	}

	/**
	 * First existing contact sharing any identity field, checked in IDENTITY_ORDER.
	 *
	 * @param array<string,mixed> $data Sanitized values.
	 * @return array{contact:array,field:string}|null
	 */
	public function find_duplicate( array $data, ?int $exclude_id = null ): ?array {
		foreach ( self::IDENTITY_ORDER as $field => $columns ) {
			if ( empty( $data[ $field ] ) ) {
				continue;
			}
			$match = Contact::find_by_any( $columns, (string) $data[ $field ], $exclude_id );
			if ( $match ) {
				return array(
					'contact' => $match,
					'field'   => $field,
				);
			}
		}
		return null;
	}

	/**
	 * Fills blanks on the existing contact and unions tags; never overwrites data the
	 * business already has. Logged on the timeline so merges are traceable.
	 */
	private function merge_into( array $existing, array $data, string $matched_on, array $activity ): array {
		$updates = array();
		foreach ( self::MERGE_FILL as $field ) {
			if ( ! empty( $data[ $field ] ) && empty( $existing[ $field ] ) ) {
				$updates[ $field ] = $data[ $field ];
			}
		}
		if ( ! empty( $data['tags'] ) ) {
			$tags = Tags::merge( $existing['tags'], $data['tags'] );
			if ( $tags !== $existing['tags'] ) {
				$updates['tags'] = $tags;
			}
		}

		if ( $updates ) {
			Contact::update( $existing['id'], $updates );
		}
		$this->activities->log(
			Activity::TYPE_CONTACT_MERGED,
			$existing['id'],
			null,
			array(
				'matched_on' => $matched_on,
				'source'     => $data['source'] ?? null,
				'fields'     => array_keys( $updates ),
			) + $activity
		);
		if ( isset( $updates['tags'] ) ) {
			$this->fire_new_tags( $existing['id'], $existing['tags'], $updates['tags'] );
		}
		return Contact::find( $existing['id'] );
	}

	/**
	 * Validates and normalizes input. With $partial, only keys present are returned;
	 * otherwise the contact must end up with a name or at least one way to reach them.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public function sanitize( array $input, bool $partial ): array {
		$data   = array();
		$errors = array();
		$text   = static fn( $value, int $max ) => mb_substr( trim( sanitize_text_field( (string) $value ) ), 0, $max );

		if ( array_key_exists( 'name', $input ) ) {
			$data['name'] = $text( $input['name'], 191 );
		}
		if ( array_key_exists( 'email', $input ) ) {
			$email = strtolower( trim( (string) $input['email'] ) );
			if ( '' !== $email && ! is_email( $email ) ) {
				$errors['email'] = __( 'Enter a valid email address.', 'leadnest' );
			}
			$data['email'] = '' === $email ? null : sanitize_email( $email );
		}
		foreach ( array( 'phone', 'whatsapp_number' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$raw          = trim( (string) $input[ $field ] );
				$data[ $field ] = Phone::normalize( $raw );
				if ( '' !== $raw && null === $data[ $field ] ) {
					$errors[ $field ] = __( 'Enter a valid phone number, e.g. 0300 1234567 or +92 300 1234567.', 'leadnest' );
				}
			}
		}
		if ( array_key_exists( 'instagram_handle', $input ) ) {
			$handle = strtolower( ltrim( trim( (string) $input['instagram_handle'] ), '@' ) );
			if ( '' !== $handle && ! preg_match( '/^[a-z0-9._]{1,30}$/', $handle ) ) {
				$errors['instagram_handle'] = __( 'Instagram usernames use letters, numbers, dots and underscores (max 30).', 'leadnest' );
			}
			$data['instagram_handle'] = '' === $handle ? null : $handle;
		}
		if ( array_key_exists( 'facebook_psid', $input ) ) {
			$psid = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $input['facebook_psid'] );
			$data['facebook_psid'] = '' === $psid ? null : substr( $psid, 0, 64 );
		}
		if ( array_key_exists( 'city', $input ) ) {
			$city         = $text( $input['city'], 100 );
			$data['city'] = '' === $city ? null : $city;
		}
		if ( array_key_exists( 'source', $input ) ) {
			$source = sanitize_key( (string) $input['source'] );
			if ( ! Sources::is_valid( $source ) ) {
				$errors['source'] = __( 'Unknown source.', 'leadnest' );
			}
			$data['source'] = $source;
		}
		if ( array_key_exists( 'source_detail', $input ) ) {
			$data['source_detail'] = is_array( $input['source_detail'] ) ? map_deep( $input['source_detail'], 'sanitize_text_field' ) : array();
		}
		if ( array_key_exists( 'tags', $input ) ) {
			$data['tags'] = Tags::normalize( $input['tags'] );
		}
		if ( array_key_exists( 'owner_user_id', $input ) ) {
			try {
				$data['owner_user_id'] = $this->team->sanitize_member( $input['owner_user_id'], 'owner_user_id' );
			} catch ( ValidationException $e ) {
				$errors += $e->errors();
			}
		}
		if ( array_key_exists( 'notes', $input ) ) {
			$notes         = trim( sanitize_textarea_field( (string) $input['notes'] ) );
			$data['notes'] = '' === $notes ? null : $notes;
		}

		if ( ! $partial ) {
			$reachable = array_filter( array_intersect_key( $data, self::IDENTITY_ORDER ) );
			// Skip this when an identity was given but invalid; that field's own error says why.
			if ( empty( $data['name'] ) && ! $reachable && ! array_intersect_key( $errors, self::IDENTITY_ORDER ) ) {
				$errors['name'] = __( 'Enter a name, phone number, email or social handle.', 'leadnest' );
			}
			// Nameless contacts (e.g. a WhatsApp number) are shown by their first identity.
			if ( empty( $data['name'] ) && $reachable ) {
				$data['name'] = (string) reset( $reachable );
			}
		} elseif ( array_key_exists( 'name', $data ) && '' === $data['name'] ) {
			$errors['name'] = __( 'Name cannot be empty.', 'leadnest' );
		}

		if ( $errors ) {
			throw new ValidationException( $errors );
		}
		return $data;
	}

	private function fire_new_tags( int $contact_id, array $before, array $after ): void {
		$before = array_map( 'mb_strtolower', $before );
		foreach ( $after as $tag ) {
			if ( ! in_array( mb_strtolower( $tag ), $before, true ) ) {
				do_action( Events::TAG_ADDED, $contact_id, $tag );
			}
		}
	}

	/**
	 * @param mixed $ids
	 * @return int[]
	 */
	private function bulk_ids( $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $ids ) ) ) );
		if ( ! $ids ) {
			throw ValidationException::field( 'ids', __( 'Select at least one contact.', 'leadnest' ) );
		}
		if ( count( $ids ) > self::BULK_LIMIT ) {
			/* translators: %d: maximum number of contacts. */
			throw ValidationException::field( 'ids', sprintf( __( 'Select at most %d contacts at a time.', 'leadnest' ), self::BULK_LIMIT ) );
		}
		return $ids;
	}

	private function field_label( string $field ): string {
		$labels = array(
			'phone'            => __( 'phone number', 'leadnest' ),
			'email'            => __( 'email', 'leadnest' ),
			'instagram_handle' => __( 'Instagram username', 'leadnest' ),
			'facebook_psid'    => __( 'Facebook ID', 'leadnest' ),
			'whatsapp_number'  => __( 'WhatsApp number', 'leadnest' ),
		);
		return $labels[ $field ] ?? $field;
	}
}
