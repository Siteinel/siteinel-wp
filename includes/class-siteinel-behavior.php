<?php
/**
 * Flushes gate-buffered behavior events to the App.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\Api\ApiException;
use Siteinel\WP\Core\Api\RetrySchedule;
use Siteinel\WP\Gate\BehaviorRecorder;
use Siteinel\WP\Gate\Storage;

/**
 * POST /behavior/events from WP-Cron: every minute on paid plans, daily on Free (core
 * EventBuffer decides), or as soon as the buffer is full. On sites with DISABLE_WP_CRON a real
 * cron must hit wp-cron.php (see the readme); events are kept (bounded) until then.
 */
class Siteinel_Behavior {

	const CRON_HOOK = 'siteinel_behavior_flush';

	const SCHEDULE = 'siteinel_minute';

	const FAILURES_OPTION = 'siteinel_behavior_failures';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'flush' ) );
		add_action( 'siteinel_activate', array( __CLASS__, 'schedule' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) );
		add_action( 'siteinel_deactivate', array( __CLASS__, 'unschedule' ) );
	}

	/**
	 * @param array<string, array{interval: int, display: string}> $schedules Schedules.
	 * @return array<string, array{interval: int, display: string}>
	 */
	public static function add_schedule( $schedules ) {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 60,
			// Some plugins ask for the schedules before WordPress can load translations.
			'display'  => did_action( 'init' ) ? __( 'Every minute (Siteinel)', 'siteinel' ) : 'Every minute (Siteinel)',
		);

		return $schedules;
	}

	/**
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, self::SCHEDULE, self::CRON_HOOK );
		}
	}

	/**
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * WP-Cron callback.
	 *
	 * @return void
	 */
	public static function flush() {
		self::send_due( time() );
	}

	/**
	 * Send buffered events when due. A failed send puts the batch back (bounded by core).
	 *
	 * @param int $now Unix time.
	 * @return string|null sent|failed, or null when nothing was due.
	 */
	public static function send_due( $now ) {
		Storage::counters()->prune( $now );
		Storage::activity()->prune( $now );

		$recorder = BehaviorRecorder::forPlan( (string) get_option( 'siteinel_plan', 'no_account' ) );
		if ( ! get_option( 'siteinel_connected' ) ) {
			return null;
		}
		if ( ! $recorder->buffer()->shouldFlush( $now ) ) {
			return null;
		}
		// After a failed report: retry hourly, then daily after six failures (fail-open policy).
		$failures = get_option( self::FAILURES_OPTION, array() );
		$count    = is_array( $failures ) ? (int) ( $failures['count'] ?? 0 ) : 0;
		if ( $count > 0 && $now < RetrySchedule::nextAttemptAt( (int) ( $failures['last'] ?? 0 ), $count ) ) {
			return null;
		}

		$batch = $recorder->takeBatch( $recorder->state(), $now );
		if ( null === $batch ) {
			return null;
		}
		$events = $batch['events'];
		try {
			$result = Siteinel_Sync::client()->behaviorEvents( $events );
		} catch ( ApiException $e ) {
			// Network, auth or server trouble: keep the batch. A 400 batch would never be accepted.
			$recorder->returnBatch( $recorder->state(), $events, $batch['previous_flush'], 400 !== $e->status );
			update_option( self::FAILURES_OPTION, array( 'count' => $count + 1, 'last' => $now ), false );
			Siteinel_Sync::record( array( 'last_behavior_error' => $e->getMessage(), 'last_behavior_error_at' => $now ) );
			return 'failed';
		}

		delete_option( self::FAILURES_OPTION );
		Siteinel_Sync::record(
			array(
				'last_behavior_flush_at' => $now,
				'last_behavior_accepted' => (int) ( $result['accepted'] ?? 0 ),
				'last_behavior_error'    => null,
			)
		);

		return 'sent';
	}
}
