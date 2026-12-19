<?php
/**
 * Runs automations (spec 6.7).
 *
 * Triggers are the domain events fired by the services (form submitted, message and
 * comment received, tracked-link conversion, deal stage change, tag added) plus a
 * scheduled "no reply in X minutes" check. For each active automation whose trigger and
 * conditions match, a run is recorded in automation_runs and its actions execute in
 * order. A "wait" action parks the run; WP-Cron resumes it (every 5 minutes, or sooner
 * via tick()). Each finished run is summarised on the contact's timeline.
 *
 * Safety:
 * - A failing automation never breaks what triggered it (a visitor's form submission,
 *   a webhook): runs are isolated and errors land in the run log.
 * - Actions can trigger further automations (moving a deal fires "stage changed"), but
 *   the same automation never re-enters for the same contact within one request, and
 *   chains stop at MAX_DEPTH.
 *
 * @package LeadNest
 */

namespace LeadNest\Automation;

use LeadNest\Events;
use LeadNest\Models\Activity;
use LeadNest\Models\Automation;
use LeadNest\Models\AutomationRun;
use LeadNest\Models\Conversation;
use LeadNest\Models\Product;
use LeadNest\Services\ActivityService;
use LeadNest\Support\Clock;

defined( 'ABSPATH' ) || exit;

final class AutomationEngine {

	const CRON_HOOK     = 'leadnest_automation_tick';
	const CRON_SCHEDULE = 'leadnest_five_minutes';
	const MAX_DEPTH     = 3;

	private static int $depth = 0;

	/** @var array<string,bool> "automation:contact" pairs running in this request. */
	private static array $active = array();

	public static function register(): void {
		$engine = new self();

		add_filter(
			'cron_schedules',
			static function ( array $schedules ): array {
				$schedules[ self::CRON_SCHEDULE ] = array(
					'interval' => 5 * MINUTE_IN_SECONDS,
					'display'  => __( 'Every 5 minutes (LeadNest)', 'leadnest' ),
				);
				return $schedules;
			}
		);
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::CRON_HOOK, array( self::class, 'tick' ) );

		// Priority 20: after the services' own listeners (e.g. comment capture tags first).
		add_action(
			Events::FORM_SUBMITTED,
			static function ( $form, $contact, $deal, $values ) use ( $engine ) {
				$engine->fire(
					'form.submitted',
					array(
						'contact_id' => $contact['id'],
						'deal_id'    => $deal['id'] ?? null,
						'form_id'    => $form['id'],
						'product_id' => $values['product']['id'] ?? ( $deal['product_id'] ?? null ),
						'channel'    => 'website',
					)
				);
			},
			20,
			4
		);
		foreach ( array( Events::MESSAGE_RECEIVED => 'message.received', Events::COMMENT_RECEIVED => 'comment.received' ) as $hook => $trigger ) {
			add_action(
				$hook,
				static function ( $message, $conversation, $contact, $event, $is_new ) use ( $engine, $trigger ) {
					$product = $conversation['post_ref'] ? Product::find_by_post_ref( $conversation['post_ref'] ) : null;
					$engine->fire(
						$trigger,
						array(
							'contact_id'      => $contact['id'],
							'conversation_id' => $conversation['id'],
							'channel'         => $conversation['channel'],
							'text'            => (string) $message['body'],
							'post_ref'        => $conversation['post_ref'],
							'product_id'      => $product['id'] ?? null,
							'is_new_contact'  => (bool) $is_new,
						)
					);
				},
				20,
				5
			);
		}
		add_action(
			Events::LINK_CONVERTED,
			static function ( $contact, $link, $product ) use ( $engine ) {
				$engine->fire(
					'link.converted',
					array(
						'contact_id' => $contact['id'],
						'channel'    => $link['channel'],
						'product_id' => $product['id'] ?? null,
						'link_code'  => $link['code'],
					)
				);
			},
			20,
			3
		);
		add_action(
			Events::DEAL_STAGE_CHANGED,
			static function ( $deal, $from, $to ) use ( $engine ) {
				$engine->fire(
					'deal.stage_changed',
					array(
						'contact_id'    => $deal['contact_id'],
						'deal_id'       => $deal['id'],
						'stage_id'      => $to['id'],
						'from_stage_id' => $from['id'] ?? null,
						'product_id'    => $deal['product_id'],
					)
				);
			},
			20,
			3
		);
		add_action(
			Events::TAG_ADDED,
			static function ( $contact_id, $tag ) use ( $engine ) {
				$engine->fire(
					'tag.added',
					array(
						'contact_id' => (int) $contact_id,
						'tag'        => (string) $tag,
					)
				);
			},
			20,
			2
		);
	}

	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * Runs every matching active automation for an event.
	 *
	 * @return int[] IDs of the runs started.
	 */
	public function fire( string $trigger, array $ctx, ?string $dedupe_key = null ): array {
		if ( self::$depth >= self::MAX_DEPTH ) {
			return array();
		}
		$runs   = array();
		$run_id = null;
		foreach ( Automation::active_for( $trigger ) as $automation ) {
			$guard = $automation['id'] . ':' . ( $ctx['contact_id'] ?? 0 );
			if ( isset( self::$active[ $guard ] ) ) {
				continue; // Would loop: this automation is already running for this contact.
			}
			if ( ! Matcher::trigger_matches( $automation['trigger_config'], $ctx ) || ! Matcher::conditions_pass( $automation['conditions'], $ctx ) ) {
				continue;
			}
			$key = $dedupe_key ? $dedupe_key . ':' . $automation['id'] : null;
			if ( $key && AutomationRun::first( array( 'dedupe_key' => $key ) ) ) {
				continue;
			}

			try {
				$run_id = AutomationRun::insert(
					array(
						'automation_id' => $automation['id'],
						'contact_id'    => $ctx['contact_id'] ?? null,
						'trigger_type'  => $trigger,
						'status'        => AutomationRun::STATUS_RUNNING,
						'step'          => 0,
						'context'       => $ctx,
						'log'           => array(),
						'run_at'        => Clock::now(),
						'dedupe_key'    => $key,
					)
				);
				$this->execute( AutomationRun::find( $run_id ), $automation );
				$runs[] = $run_id;
			} catch ( \Throwable $e ) {
				// Never let an automation break the request that triggered it.
				if ( ! empty( $run_id ) ) {
					AutomationRun::update( $run_id, array( 'status' => AutomationRun::STATUS_PARTIAL ) );
				}
				error_log( 'LeadNest automation #' . $automation['id'] . ' failed: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
			$run_id = null;
		}
		return $runs;
	}

	/**
	 * Executes a run from its current step until it finishes or reaches a wait.
	 */
	public function execute( array $run, array $automation ): void {
		$ctx    = (array) $run['context'];
		$log    = (array) $run['log'];
		$guard  = $automation['id'] . ':' . ( $ctx['contact_id'] ?? 0 );
		$runner = new ActionRunner();
		$steps  = array_values( (array) $automation['actions'] );
		$first  = count( $log ); // Timeline entries only list this stretch of steps.

		self::$active[ $guard ] = true;
		++self::$depth;
		try {
			for ( $i = (int) $run['step'], $n = count( $steps ); $i < $n; $i++ ) {
				$action = $steps[ $i ];
				try {
					$result = $runner->run( $action, $ctx, $automation );
				} catch ( \Throwable $e ) {
					$result = array(
						'status'  => ActionRunner::FAILED,
						'summary' => $e->getMessage(),
						'at'      => Clock::now(),
					);
				}
				$log[] = array( 'action' => $action['type'] ) + $result;

				if ( ActionRunner::WAIT === $result['status'] ) {
					AutomationRun::update(
						$run['id'],
						array(
							'status'  => AutomationRun::STATUS_WAITING,
							'step'    => $i + 1,
							'context' => $ctx,
							'log'     => $log,
							'run_at'  => $result['until'],
						)
					);
					$this->summarise( $automation, $run['id'], $ctx, array_slice( $log, $first ), AutomationRun::STATUS_WAITING );
					return;
				}
			}

			$failed = (bool) array_filter( $log, static fn( $entry ) => ActionRunner::FAILED === $entry['status'] );
			$status = $failed ? AutomationRun::STATUS_PARTIAL : AutomationRun::STATUS_COMPLETED;
			AutomationRun::update(
				$run['id'],
				array(
					'status'  => $status,
					'step'    => count( $steps ),
					'context' => $ctx,
					'log'     => $log,
				)
			);
			Automation::record_run( $automation['id'], Clock::now() );
			$this->summarise( $automation, $run['id'], $ctx, array_slice( $log, $first ), $status );
		} finally {
			--self::$depth;
			unset( self::$active[ $guard ] );
		}
	}

	/**
	 * Cron entry point (and demo "run now"): resumes due waits, then checks "no reply".
	 *
	 * @return array{resumed:int,no_reply:int}
	 */
	public static function tick(): array {
		$engine  = new self();
		$resumed = 0;
		$now     = Clock::now();

		foreach ( AutomationRun::due( $now ) as $run ) {
			if ( ! AutomationRun::claim( $run['id'], $now ) ) {
				continue; // Another tick got it.
			}
			$automation = Automation::find( $run['automation_id'] );
			if ( ! $automation || ! $automation['is_active'] ) {
				AutomationRun::update( $run['id'], array( 'status' => AutomationRun::STATUS_PARTIAL, 'log' => array_merge( (array) $run['log'], array( array( 'action' => 'wait', 'status' => ActionRunner::SKIPPED, 'summary' => __( 'Stopped: the automation was turned off or deleted.', 'leadnest' ), 'at' => $now ) ) ) ) );
				continue;
			}
			try {
				$engine->execute( AutomationRun::find( $run['id'] ), $automation );
				++$resumed;
			} catch ( \Throwable $e ) {
				AutomationRun::update( $run['id'], array( 'status' => AutomationRun::STATUS_PARTIAL ) );
			}
		}

		return array(
			'resumed'  => $resumed,
			'no_reply' => $engine->check_no_reply(),
		);
	}

	/**
	 * "Nobody has replied for X minutes": open conversations whose last message is the
	 * customer's and older than X. Each silence fires once (dedupe on the message time);
	 * silences older than a day are ignored so switching the rule on doesn't flood
	 * old conversations.
	 *
	 * @return int Runs started.
	 */
	public function check_no_reply(): int {
		global $wpdb;
		$started = 0;
		$table   = Conversation::table();

		foreach ( Automation::active_for( 'no_reply' ) as $automation ) {
			$minutes = max( 1, (int) ( $automation['trigger_config']['minutes'] ?? 30 ) );
			$rows    = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
					"SELECT * FROM {$table} WHERE status = 'open' AND last_message_direction = 'in' AND (last_outbound_at IS NULL OR last_outbound_at < last_inbound_at) AND last_inbound_at <= %s AND last_inbound_at >= %s ORDER BY last_inbound_at ASC LIMIT 50",
					Clock::ago( $minutes * MINUTE_IN_SECONDS ),
					Clock::ago( $minutes * MINUTE_IN_SECONDS + DAY_IN_SECONDS )
				),
				ARRAY_A
			);
			foreach ( $rows as $row ) {
				$conversation = Conversation::hydrate( $row );
				$started     += count(
					$this->fire(
						'no_reply',
						array(
							'contact_id'      => $conversation['contact_id'],
							'conversation_id' => $conversation['id'],
							'channel'         => $conversation['channel'],
						),
						'no_reply:' . $conversation['id'] . ':' . $conversation['last_inbound_at']
					)
				);
			}
		}
		return $started;
	}

	/** One timeline entry per run (and one when it pauses at a wait). */
	private function summarise( array $automation, int $run_id, array $ctx, array $log, string $status ): void {
		if ( empty( $ctx['contact_id'] ) ) {
			return;
		}
		( new ActivityService() )->log(
			Activity::TYPE_AUTOMATION,
			(int) $ctx['contact_id'],
			$ctx['deal_id'] ?? null,
			array(
				'automation_id' => $automation['id'],
				'automation'    => $automation['name'],
				'run_id'        => $run_id,
				'status'        => $status,
				'steps'         => array_map( static fn( $entry ) => array( 'status' => $entry['status'], 'summary' => $entry['summary'] ), $log ),
			),
			array( 'user_id' => null )
		);
	}
}
