<?php
/**
 * The unified inbox: stores incoming messages in conversations, sends replies through
 * the channel adapters, and handles read/assign/close.
 *
 * Who sees what: CRM admins see every conversation; agents only those assigned to them
 * (spec 6.8). can_view() is the single place that rule lives.
 *
 * @package LeadNest
 */

namespace LeadNest\Services;

use LeadNest\Capabilities;
use LeadNest\Channels\ChannelRegistry;
use LeadNest\Channels\InboundEvent;
use LeadNest\Channels\SendResult;
use LeadNest\Events;
use LeadNest\Exceptions\NotFoundException;
use LeadNest\Exceptions\ValidationException;
use LeadNest\Models\Activity;
use LeadNest\Models\Contact;
use LeadNest\Models\Conversation;
use LeadNest\Models\Message;
use LeadNest\Support\Clock;

defined( 'ABSPATH' ) || exit;

class InboxService {

	const BODY_MAX    = 4000;
	const PREVIEW_MAX = 180;

	private TeamService $team;
	private ActivityService $activities;

	public function __construct( ?TeamService $team = null, ?ActivityService $activities = null ) {
		$this->team       = $team ?? new TeamService();
		$this->activities = $activities ?? new ActivityService( $this->team );
	}

	/**
	 * The conversation an event belongs to, if it already exists. DMs are threaded per
	 * sender; comments per sender per post.
	 */
	public function find_thread( InboundEvent $event ): ?array {
		return Conversation::first(
			array(
				'channel'            => $event->channel,
				'external_thread_id' => self::thread_key( $event ),
			)
		);
	}

	/**
	 * Stores an incoming message or comment.
	 *
	 * @return array{conversation:array,message:?array,duplicate:bool}
	 */
	public function receive( array $contact, InboundEvent $event ): array {
		$is_comment   = InboundEvent::COMMENT_RECEIVED === $event->type;
		$conversation = $this->find_thread( $event );
		if ( ! $conversation ) {
			$id           = Conversation::insert(
				array(
					'contact_id'         => $contact['id'],
					'channel'            => $event->channel,
					'kind'               => $is_comment ? Conversation::KIND_COMMENT : Conversation::KIND_DM,
					'post_ref'           => $event->post_ref,
					'external_thread_id' => self::thread_key( $event ),
					'status'             => 'open',
					'unread_count'       => 0,
				)
			);
			$conversation = Conversation::find( $id );
		}

		// Platforms retry webhooks; the same message must not appear twice.
		if ( $event->message_id && Message::exists_external( $conversation['id'], $event->message_id ) ) {
			return array(
				'conversation' => $conversation,
				'message'      => null,
				'duplicate'    => true,
			);
		}

		$message_id = Message::insert(
			array(
				'conversation_id'     => $conversation['id'],
				'direction'           => Message::DIRECTION_IN,
				'body'                => $event->text,
				'attachments'         => $is_comment ? array( 'kind' => 'comment', 'post_ref' => $event->post_ref ) : array(),
				'external_message_id' => $event->message_id,
				'channel_status'      => SendResult::DELIVERED,
				'created_at'          => $event->occurred_at,
			)
		);

		$this->touch( $conversation['id'], $event->text, Message::DIRECTION_IN, $event->occurred_at );
		$conversation = Conversation::find( $conversation['id'] );
		$message      = Message::find( $message_id );

		$this->activities->log(
			Activity::TYPE_MESSAGE,
			$conversation['contact_id'],
			null,
			array(
				'conversation_id' => $conversation['id'],
				'channel'         => $conversation['channel'],
				'direction'       => Message::DIRECTION_IN,
				'kind'            => $conversation['kind'],
				'preview'         => self::preview( $event->text ),
			),
			array(
				'user_id'    => null,
				'created_at' => $event->occurred_at,
			)
		);

		return array(
			'conversation' => $conversation,
			'message'      => $message,
			'duplicate'    => false,
		);
	}

	/**
	 * Sends a reply through the conversation's channel. A failed send is still stored
	 * (status "failed" with the reason) so the agent sees it and can retry.
	 *
	 * @param array{user_id?:?int,automation?:bool} $opts
	 */
	public function reply( int $conversation_id, string $body, array $opts = array() ): array {
		$conversation = $this->get( $conversation_id );
		$body         = trim( sanitize_textarea_field( $body ) );
		if ( '' === $body ) {
			throw ValidationException::field( 'body', __( 'Type a message first.', 'leadnest' ) );
		}
		if ( mb_strlen( $body ) > self::BODY_MAX ) {
			/* translators: %d: maximum characters. */
			throw ValidationException::field( 'body', sprintf( __( 'Messages can be at most %d characters.', 'leadnest' ), self::BODY_MAX ) );
		}

		$result  = ChannelRegistry::get( $conversation['channel'] )->sendMessage( $conversation, $body );
		$user_id = array_key_exists( 'user_id', $opts ) ? $opts['user_id'] : ( get_current_user_id() ?: null );
		$now     = Clock::now();

		$message_id = Message::insert(
			array(
				'conversation_id'     => $conversation_id,
				'direction'           => Message::DIRECTION_OUT,
				'body'                => $body,
				'attachments'         => $result->error ? array( 'error' => $result->error ) : array(),
				'external_message_id' => $result->external_message_id,
				'sent_by_user_id'     => $user_id,
				'sent_by_automation'  => ! empty( $opts['automation'] ),
				'channel_status'      => $result->status,
				'created_at'          => $now,
			)
		);

		if ( $result->ok() ) {
			$this->touch( $conversation_id, $body, Message::DIRECTION_OUT, $now, empty( $opts['automation'] ) );
		}
		$message = $this->present_messages( array( Message::find( $message_id ) ) )[0];

		$this->activities->log(
			Activity::TYPE_MESSAGE,
			$conversation['contact_id'],
			null,
			array(
				'conversation_id' => $conversation_id,
				'channel'         => $conversation['channel'],
				'direction'       => Message::DIRECTION_OUT,
				'status'          => $result->status,
				'automation'      => ! empty( $opts['automation'] ),
				'preview'         => self::preview( $body ),
			),
			array( 'user_id' => $user_id )
		);
		do_action( Events::MESSAGE_SENT, $message, Conversation::find( $conversation_id ) );

		return $message;
	}

	public function get( int $id ): array {
		$conversation = $this->find_with_contact( $id );
		if ( ! $conversation ) {
			throw NotFoundException::for( __( 'Conversation', 'leadnest' ), $id );
		}
		return $conversation;
	}

	/** Agents only see conversations assigned to them. */
	public function can_view( array $conversation, ?int $user_id = null ): bool {
		$user_id = $user_id ?? get_current_user_id();
		return user_can( $user_id, Capabilities::MANAGE ) || $conversation['assigned_user_id'] === $user_id;
	}

	/**
	 * @return array{items:array[],total:int}
	 */
	public function list( array $filters, int $page, int $per_page ): array {
		if ( ! Capabilities::can_manage() ) {
			$filters['visible_to'] = get_current_user_id();
		}
		return Conversation::inbox( $filters, $page, $per_page );
	}

	/** @return array[] Oldest first, with sender names. */
	public function messages( int $conversation_id, int $limit = 50, ?int $before_id = null, ?int $after_id = null ): array {
		return $this->present_messages( Message::thread( $conversation_id, $limit, $before_id, $after_id ) );
	}

	public function mark_read( int $id ): array {
		$conversation = $this->get( $id );
		if ( $conversation['unread_count'] ) {
			Conversation::update( $id, array( 'unread_count' => 0 ) );
		}
		return $this->get( $id );
	}

	/**
	 * @param array{assigned_user_id?:mixed,status?:string} $input
	 */
	public function update( int $id, array $input ): array {
		$this->get( $id );
		$data = array();
		if ( array_key_exists( 'assigned_user_id', $input ) ) {
			$data['assigned_user_id'] = $this->team->sanitize_member( $input['assigned_user_id'], 'assigned_user_id' );
		}
		if ( array_key_exists( 'status', $input ) ) {
			$status = sanitize_key( (string) $input['status'] );
			if ( ! in_array( $status, array( 'open', 'closed' ), true ) ) {
				throw ValidationException::field( 'status', __( 'Status must be open or closed.', 'leadnest' ) );
			}
			$data['status'] = $status;
		}
		if ( $data ) {
			Conversation::update( $id, $data );
		}
		return $this->get( $id );
	}

	/**
	 * The contact's conversation on a channel we can message first, created if needed.
	 * Only WhatsApp works this way (the phone number is the address); Instagram and
	 * Messenger only allow replying to people who wrote first.
	 *
	 * Note for the live WhatsApp adapter: outside the 24-hour window the first message
	 * must be an approved template.
	 */
	public function start_conversation( array $contact, string $channel ): ?array {
		if ( 'whatsapp' !== $channel ) {
			return null;
		}
		$phone = $contact['whatsapp_number'] ?: $contact['phone'];
		if ( ! $phone ) {
			return null;
		}
		$thread   = ltrim( $phone, '+' );
		$existing = Conversation::first( array( 'channel' => 'whatsapp', 'external_thread_id' => $thread ) );
		if ( $existing ) {
			return $existing;
		}
		$id = Conversation::insert(
			array(
				'contact_id'         => $contact['id'],
				'channel'            => 'whatsapp',
				'kind'               => Conversation::KIND_DM,
				'external_thread_id' => $thread,
				'status'             => 'open',
				'unread_count'       => 0,
				'assigned_user_id'   => $contact['owner_user_id'],
			)
		);
		return Conversation::find( $id );
	}

	/**
	 * Deletes a conversation and its messages (e.g. spam). Timeline entries stay.
	 */
	public function delete( int $id ): void {
		$this->get( $id );
		Message::delete_where( array( 'conversation_id' => $id ) );
		Conversation::delete( $id );
	}

	/**
	 * After a new message: last-message fields, unread counter, and reopening a closed
	 * conversation when the customer writes again. Incoming messages count as unread; a
	 * reply from a person marks the conversation read, an automated one leaves it unread
	 * so the team still sees there is something new.
	 */
	private function touch( int $id, string $body, string $direction, string $at, bool $by_person = false ): void {
		global $wpdb;
		$table   = Conversation::table();
		$in      = Message::DIRECTION_IN === $direction;
		$preview = self::preview( $body );
		$now     = Clock::now();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		if ( $in ) {
			// A late-delivered (older) message must not overwrite the preview/direction of
			// a newer one, or a conversation the team already answered would look waiting.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET
						last_message_preview = IF(%s >= COALESCE(last_message_at, '1970-01-01'), %s, last_message_preview),
						last_message_direction = IF(%s >= COALESCE(last_message_at, '1970-01-01'), 'in', last_message_direction),
						last_message_at = GREATEST(COALESCE(last_message_at, %s), %s),
						last_inbound_at = GREATEST(COALESCE(last_inbound_at, %s), %s),
						unread_count = unread_count + 1, status = 'open', updated_at = %s
					WHERE id = %d",
					$at,
					$preview,
					$at,
					$at,
					$at,
					$at,
					$at,
					$now,
					$id
				)
			);
		} else {
			$unread = $by_person ? 0 : 'unread_count';
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET last_message_at = %s, last_message_preview = %s, last_message_direction = 'out', last_outbound_at = %s, unread_count = {$unread}, updated_at = %s WHERE id = %d", $at, $preview, $at, $now, $id ) );
		}
		// phpcs:enable
	}

	private function find_with_contact( int $id ): ?array {
		global $wpdb;
		$cv       = Conversation::table();
		$contacts = Contact::table();
		$row      = $wpdb->get_row(
			$wpdb->prepare( "SELECT cv.*, c.name AS contact_name, c.source AS contact_source, c.instagram_handle AS contact_instagram, c.phone AS contact_phone FROM {$cv} cv LEFT JOIN {$contacts} c ON c.id = cv.contact_id WHERE cv.id = %d", $id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return $row ? Conversation::hydrate_with_contact( $row ) : null;
	}

	private function present_messages( array $messages ): array {
		$names = $this->team->names( array_column( $messages, 'sent_by_user_id' ) );
		foreach ( $messages as &$message ) {
			$message['sent_by_name'] = $message['sent_by_user_id'] ? ( $names[ $message['sent_by_user_id'] ] ?? null ) : null;
		}
		return $messages;
	}

	public static function thread_key( InboundEvent $event ): string {
		if ( InboundEvent::COMMENT_RECEIVED === $event->type ) {
			return 'comment:' . ( $event->post_ref ?? 'post' ) . ':' . $event->external_user['id'];
		}
		return $event->thread_id ?: $event->external_user['id'];
	}

	public static function preview( string $text ): string {
		$flat = trim( preg_replace( '/\s+/', ' ', $text ) );
		return mb_strlen( $flat ) > self::PREVIEW_MAX ? mb_substr( $flat, 0, self::PREVIEW_MAX - 1 ) . '…' : $flat;
	}
}
