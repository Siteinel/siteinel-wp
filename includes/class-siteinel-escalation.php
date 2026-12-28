<?php
/**
 * Guardian/Sentinel behavior escalation: POST /ip-check for unlisted IPs that behaved badly.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\Api\ApiException;
use Siteinel\WP\Core\Behavior\Suspicion;
use Siteinel\WP\Core\Decision\Plan;
use Siteinel\WP\Gate\EscalationStore;
use Siteinel\WP\Gate\Storage;

/**
 * The gate queues suspicious unlisted IPs (it cannot make HTTP calls before WordPress loads).
 * At `shutdown`, after the response has been sent to the visitor where the server allows it,
 * this asks the App for a verdict and stores it for the IP's next request:
 *
 * - challenge / block: applied by the gate (App challenge via #24, else L0);
 * - allow: nothing changes until the verdict's ttl ends;
 * - App unreachable or slow: L0 on the next request (Design: local fallback), never a block.
 *
 * Circuit breaker: after BREAKER_FAILURES consecutive failed App calls, no call is made for
 * BREAKER_SECONDS; queued IPs get the local challenge instead.
 */
class Siteinel_Escalation {

	const MAX_PER_REQUEST = 3;

	const BREAKER_FAILURES = 3;

	const BREAKER_SECONDS = 300;

	const BREAKER_OPTION = 'siteinel_escalation_breaker_until';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'shutdown', array( __CLASS__, 'on_shutdown' ), 1000 );
	}

	/**
	 * @return void
	 */
	public static function on_shutdown() {
		if ( ! class_exists( EscalationStore::class ) ) {
			return; // The plugin was deleted during this request.
		}
		$store = new EscalationStore( Storage::state() );
		if ( array() === $store->pending( time(), 1 ) ) {
			return; // Nearly every request: one small read, no App call.
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request(); // The visitor already has the page; never make them wait on the App.
		}
		self::run( $store, time() );
	}

	/**
	 * Check up to MAX_PER_REQUEST queued IPs.
	 *
	 * @param EscalationStore $store Store.
	 * @param int             $now   Unix time.
	 * @return int Number of App calls made.
	 */
	public static function run( EscalationStore $store, $now ) {
		$plan = Plan::tryFrom( (string) get_option( 'siteinel_plan', 'no_account' ) );
		if ( null === $plan || ! $plan->hasEscalation() || ! get_option( 'siteinel_connected' ) ) {
			return 0;
		}

		$client = Siteinel_Sync::client();
		$calls  = 0;
		foreach ( $store->pending( $now, self::MAX_PER_REQUEST ) as $ip => $item ) {
			if ( (int) get_option( self::BREAKER_OPTION, 0 ) > $now ) {
				self::without_answer( $store, (string) $ip, $item['signals'], $now );
				continue;
			}
			++$calls;
			try {
				$verdict = $client->ipCheck( (string) $ip, $item['user_agent'], $item['signals'] );
			} catch ( ApiException $e ) {
				if ( $e->isUnreachable() || 401 === $e->status || 429 === $e->status ) {
					// No answer we can use (down, slow, rate-limited, or our credential is
					// stale): the suspicious IP still gets the local challenge.
					self::without_answer( $store, (string) $ip, $item['signals'], $now );
					if ( 429 === $e->status || $client->failures()->consecutiveFailures() >= self::BREAKER_FAILURES ) {
						update_option( self::BREAKER_OPTION, $now + self::BREAKER_SECONDS, false );
					}
				} else {
					$store->forget( (string) $ip, $now ); // Refused for this site (plan, validation): do not retry.
				}
				continue;
			}
			$store->setVerdict(
				(string) $ip,
				is_string( $verdict['level'] ?? null ) ? $verdict['level'] : 'low',
				is_string( $verdict['action'] ?? null ) ? $verdict['action'] : 'allow',
				(int) ( $verdict['ttl'] ?? 3600 ),
				$now
			);
		}

		return $calls;
	}

	/**
	 * The App cannot say: challenge a suspicious address here, but let one faint sign pass.
	 *
	 * @param EscalationStore            $store   Store.
	 * @param string                     $ip      Address.
	 * @param list<array<string, mixed>> $signals Its signals.
	 * @param int                        $now     Unix time.
	 * @return void
	 */
	private static function without_answer( EscalationStore $store, $ip, array $signals, $now ) {
		if ( Suspicion::isFaint( array_map( 'strval', array_column( $signals, 'type' ) ), Storage::detection() ) ) {
			$store->forget( $ip, $now );
		} else {
			$store->markLocalChallenge( $ip, $now );
		}
	}
}
