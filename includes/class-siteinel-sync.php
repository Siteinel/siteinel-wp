<?php
/**
 * Two-way sync with the App: account refresh and the signed IP list pull.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Core\Api\ApiClient;
use Siteinel\WP\Core\Api\ApiException;
use Siteinel\WP\Core\Api\ClientConfig;
use Siteinel\WP\Core\Country\CountryFile;
use Siteinel\WP\Core\Country\CountryUpdater;
use Siteinel\WP\Core\Decision\Plan;
use Siteinel\WP\Core\IpList\ApplyOutcome;
use Siteinel\WP\Core\IpList\IpListUpdater;
use Siteinel\WP\Core\Signing\ArrayPublicKeyResolver;
use Siteinel\WP\Gate\ActivityLog;
use Siteinel\WP\Gate\Config;
use Siteinel\WP\Gate\Storage;

/**
 * Account refresh (#22) and list pull. Runs from wp-admin and WP-Cron, never on visitor requests.
 * The pull is due when the App's next_list_due_at (from /account) has passed; the App enforces
 * plan cadence and answers 304 when nothing newer is due.
 */
class Siteinel_Sync {

	const CRON_HOOK = 'siteinel_sync';

	const PULL_NOW_HOOK = 'siteinel_pull_now';

	const COUNTRIES_HOOK = 'siteinel_pull_countries';

	const STATUS_OPTION = 'siteinel_sync_status';

	const APP_KEYS_OPTION = 'siteinel_app_keys';

	/**
	 * @var ApiClient|null Test seam.
	 */
	public static $client = null;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'siteinel_connected', array( __CLASS__, 'on_connected' ), 20 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_scheduled' ) );
		add_action( self::PULL_NOW_HOOK, array( __CLASS__, 'pull_now' ) );
		add_action( self::COUNTRIES_HOOK, array( __CLASS__, 'pull_countries_now' ) );
		add_action( 'add_option_' . Siteinel_Settings::BLOCKED_COUNTRIES, array( __CLASS__, 'queue_countries' ) );
		add_action( 'update_option_' . Siteinel_Settings::BLOCKED_COUNTRIES, array( __CLASS__, 'queue_countries' ) );
		add_action( 'siteinel_activate', array( __CLASS__, 'schedule' ) );
		add_action( 'admin_init', array( __CLASS__, 'schedule' ) ); // Covers updates of an already-active plugin.
		add_action( 'siteinel_deactivate', array( __CLASS__, 'unschedule' ) );
		add_action( 'admin_post_siteinel_refresh_account', array( __CLASS__, 'handle_refresh_request' ) );
	}

	/**
	 * Core API client for this site.
	 *
	 * @return ApiClient
	 */
	public static function client() {
		if ( null !== self::$client ) {
			return self::$client;
		}
		$domain = (string) get_option( 'siteinel_domain', '' );

		return new ApiClient( new ClientConfig( Siteinel\WP\Gate\Config::apiBase(), $domain, 'wp', SITEINEL_VERSION ), new Siteinel_Wp_Transport(), new Siteinel_State_Store() );
	}

	/**
	 * After the handshake: store the credential and App key, then pull the App snapshot that
	 * replaces the bundled baseline.
	 *
	 * @param array<string, mixed> $result Handshake response.
	 * @return void
	 */
	public static function on_connected( $result ) {
		$id     = $result['secret_id'] ?? $result['key_id'] ?? null;
		$secret = $result['secret'] ?? null;
		if ( is_string( $id ) && is_string( $secret ) && '' !== $secret ) {
			self::client()->credentials()->store( $id, $secret );
		}
		if ( is_string( $result['app_key_id'] ?? null ) && is_string( $result['app_public_key'] ?? null ) ) {
			self::trust_app_key( $result['app_key_id'], $result['app_public_key'] );
		}
		self::refresh_account();
		self::pull_list( true );
	}

	/**
	 * Trust an App signing key (handshake, or a verified key_rotation push).
	 *
	 * @param string $id         App key id.
	 * @param string $public_key Base64 Ed25519 public key.
	 * @return void
	 */
	public static function trust_app_key( $id, $public_key ) {
		$keys        = self::app_keys();
		$keys[ $id ] = $public_key;
		update_option( self::APP_KEYS_OPTION, $keys, false );
	}

	/**
	 * @return array<string, string>
	 */
	public static function app_keys() {
		$keys = get_option( self::APP_KEYS_OPTION, array() );

		return is_array( $keys ) ? array_filter( $keys, 'is_string' ) : array();
	}

	/**
	 * GET /account: plan, cadence and list state. Updates the gate config on a plan change.
	 *
	 * @return bool
	 */
	public static function refresh_account() {
		try {
			$account = self::client()->account();
		} catch ( ApiException $e ) {
			self::record( array( 'last_error' => self::describe( $e ), 'last_error_at' => time() ) );
			return false;
		}

		self::apply_account( $account );

		return true;
	}

	/**
	 * Store an /account payload (from a refresh or a signed `plan` push) and update the gate.
	 *
	 * @param array<string, mixed> $account Account payload.
	 * @return void
	 */
	public static function apply_account( array $account ) {
		if ( is_string( $account['plan'] ?? null ) ) {
			update_option( 'siteinel_plan', $account['plan'], false );
		}
		self::record(
			array(
				'plan'             => $account['plan'] ?? null,
				'status'           => $account['status'] ?? null,
				'cadence'          => $account['cadence'] ?? null,
				'list_scope'       => $account['list_scope'] ?? null,
				'features'         => $account['features'] ?? array(),
				'ends_at'          => $account['ends_at'] ?? null,
				'next_list_due_at' => $account['next_list_due_at'] ?? null,
				'account_at'       => time(),
				'last_error'       => null,
			)
		);
		Siteinel_Gate_Sync::sync();

		// A plan change comes with another list: fetch it now, not when the next update is due.
		$held = Storage::ipList()->load();
		if ( null !== $held && is_string( $account['list_scope'] ?? null ) && $account['list_scope'] !== $held['scope'] ) {
			self::queue_pull();
		}
	}

	/**
	 * Pull the IP list when due (or forced) and apply it after verifying the App signature.
	 *
	 * @param bool $force Pull even if not due.
	 * @return string|null Outcome: applied|not_modified|stale|bad_signature|invalid|storage_failed|error, or null when not due.
	 */
	public static function pull_list( $force = false ) {
		$status = self::status();
		if ( ! $force && ! self::list_due( $status ) ) {
			return null;
		}

		// The updater sees only App deliveries, never the bundled baseline (see Storage).
		$store   = Storage::ipList();
		$updater = new IpListUpdater( $store, new ArrayPublicKeyResolver( self::app_keys() ) );
		$current = $updater->current();

		try {
			$artifact = self::client()->ipList( $current?->version, $current?->scope );
			$outcome  = null === $artifact ? 'not_modified' : self::apply( $updater, $artifact );
			if ( 'needs_full_list' === $outcome ) {
				$artifact = self::client()->ipList( null );
				$outcome  = null === $artifact ? 'not_modified' : self::apply( $updater, $artifact );
			}
		} catch ( ApiException $e ) {
			self::record( array( 'last_error' => self::describe( $e ), 'last_error_at' => time(), 'last_pull_attempt_at' => time() ) );
			return 'error';
		}

		$list = $updater->current();
		self::record(
			array(
				'last_pull_at'         => time(),
				'last_pull_attempt_at' => time(),
				'last_pull_outcome'    => $outcome,
				'list_version'         => null !== $list ? $list->version : null,
			)
		);

		return $outcome;
	}

	/**
	 * One-off pull queued by a push (policy change, delta that did not fit).
	 *
	 * @return void
	 */
	public static function pull_now() {
		self::pull_list( true );
	}

	/**
	 * Queue a pull for the next WP-Cron run (never inside the push request).
	 *
	 * @return void
	 */
	public static function queue_pull() {
		if ( ! wp_next_scheduled( self::PULL_NOW_HOOK ) ) {
			wp_schedule_single_event( time(), self::PULL_NOW_HOOK );
		}
	}

	/**
	 * WP-Cron entry: account refresh daily, list pull when due.
	 *
	 * @return void
	 */
	public static function run_scheduled() {
		if ( ! get_option( 'siteinel_connected' ) ) {
			return;
		}
		$status = self::status();
		if ( (int) ( $status['account_at'] ?? 0 ) < time() - DAY_IN_SECONDS ) {
			self::refresh_account();
		}
		self::pull_list();
		self::pull_countries();
		self::send_visits( time() );
	}

	/**
	 * Do not wait an hour for the country file after the owner chose countries.
	 *
	 * @return void
	 */
	public static function queue_countries() {
		if ( ! wp_next_scheduled( self::COUNTRIES_HOOK ) ) {
			wp_schedule_single_event( time(), self::COUNTRIES_HOOK );
		}
	}

	/**
	 * WP-Cron callback of that.
	 *
	 * @return void
	 */
	public static function pull_countries_now() {
		self::pull_countries();
	}

	/**
	 * Fetch the file that says which country an address is in, when this site blocks countries.
	 *
	 * @return string|null updated|current|failed, or null when it is not needed.
	 */
	public static function pull_countries() {
		$path = Config::countryPath();
		if ( ! get_option( 'siteinel_connected' ) || ! Siteinel_Settings::has_country_file() ) {
			if ( is_file( $path ) ) {
				wp_delete_file( $path ); // It came with a paid plan, and nobody would update it.
			}
			return null;
		}
		if ( array() === Siteinel_Settings::blocked_countries() || ! Config::ensureDataDir() ) {
			return null;
		}
		$have = CountryFile::open( $path )?->version;
		if ( null !== $have && (int) filemtime( $path ) > time() - DAY_IN_SECONDS ) {
			return 'current'; // Asked today.
		}
		try {
			$artifact = self::client()->countries( $have );
		} catch ( ApiException $e ) {
			return 'failed';
		}
		if ( null === $artifact ) {
			touch( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_touch -- only sets the time; WP_Filesystem may need FTP details that cron does not have.
			return 'current';
		}

		return CountryUpdater::apply( $artifact, new ArrayPublicKeyResolver( self::app_keys() ), $path ) ? 'updated' : 'failed';
	}

	/**
	 * Send the numbers of all visits: hourly on paid plans, else once a day. No addresses.
	 *
	 * @param int              $now Unix time.
	 * @param ActivityLog|null $log Test seam.
	 * @return string|null sent|failed, or null when it was not due.
	 */
	public static function send_visits( $now, ?ActivityLog $log = null ) {
		$log = $log ?? Storage::activity();
		if ( ! $log->countsPassed() ) {
			return null; // Without all visits, the numbers would not add up.
		}
		$status = self::status();
		$sent   = (int) ( $status['visits_sent_at'] ?? 0 );
		$plan   = Plan::tryFrom( (string) get_option( 'siteinel_plan', 'no_account' ) ) ?? Plan::NoAccount;
		// A minute less than an hour: WP-Cron is not exact.
		if ( max( $sent, (int) ( $status['visits_tried_at'] ?? 0 ) ) > $now - 3540 || ( $plan->batchesReportsDaily() && $sent > $now - DAY_IN_SECONDS ) ) {
			return null;
		}
		$hours = array();
		foreach ( $log->visits( $now ) as $hour => $counts ) {
			// The hour of the last report again: it was not over.
			if ( $hour >= max( intdiv( $sent, 3600 ), intdiv( $now, 3600 ) - 47 ) ) {
				$hours[] = array(
					'hour'   => gmdate( 'Y-m-d\TH:00:00\Z', $hour * 3600 ),
					'counts' => $counts,
				);
			}
		}
		if ( array() !== $hours ) {
			try {
				self::client()->visits( $hours );
			} catch ( ApiException $e ) {
				self::record( array( 'visits_tried_at' => $now ) );
				return 'failed';
			}
		}
		self::record( array( 'visits_sent_at' => $now ) );

		return 'sent';
	}

	/**
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * @return void
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::COUNTRIES_HOOK );
	}

	/**
	 * Handle the "Refresh account" button.
	 *
	 * @return void
	 */
	public static function handle_refresh_request() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'siteinel' ), 403 );
		}
		check_admin_referer( 'siteinel_refresh_account' );

		$ok = self::refresh_account();
		if ( $ok ) {
			self::pull_list( true );
		}
		wp_safe_redirect( add_query_arg( 'siteinel_refreshed', $ok ? '1' : '0', admin_url( 'options-general.php?page=siteinel&tab=connection' ) ) );
		exit;
	}

	/**
	 * Sync health for the settings screen.
	 *
	 * @return array<string, mixed>
	 */
	public static function status() {
		$status = get_option( self::STATUS_OPTION, array() );

		return is_array( $status ) ? $status : array();
	}

	/**
	 * The version of a list is the time it was made in UTC, as a number: 20261215230721. Older lists have a counter.
	 *
	 * @param int $version Version.
	 * @return string Such as "2026-12-15 23:07:21 UTC", the same as in the Siteinel dashboard.
	 */
	public static function version_label( $version ) {
		return (string) preg_replace( '/^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)$/', '$1-$2-$3 $4:$5:$6 UTC', (string) $version );
	}

	/**
	 * @param array<string, mixed> $status Status.
	 * @return bool
	 */
	private static function list_due( array $status ) {
		$due = is_string( $status['next_list_due_at'] ?? null ) ? strtotime( $status['next_list_due_at'] ) : false;
		if ( false === $due ) {
			// Unknown cadence: at most daily (Free snapshot cadence).
			return (int) ( $status['last_pull_attempt_at'] ?? 0 ) < time() - DAY_IN_SECONDS;
		}

		return time() >= $due && (int) ( $status['last_pull_attempt_at'] ?? 0 ) < time() - HOUR_IN_SECONDS;
	}

	/**
	 * @param IpListUpdater        $updater  Updater.
	 * @param array<string, mixed> $artifact Signed artifact.
	 * @return string
	 */
	public static function apply( IpListUpdater $updater, array $artifact ) {
		try {
			// One writer at a time: a push and a pull (or two pushes) must not both pass the
			// version check and let the slower save replace a newer list.
			$outcome = Siteinel\WP\Gate\Config::withLock( 'list', static fn () => $updater->apply( $artifact ) );
		} catch ( RuntimeException $e ) {
			return 'storage_failed';
		}

		return match ( $outcome ) {
			ApplyOutcome::Applied => 'applied',
			ApplyOutcome::Stale => 'stale',
			ApplyOutcome::BadSignature => 'bad_signature',
			ApplyOutcome::Invalid => 'invalid',
			ApplyOutcome::NeedsFullList => 'needs_full_list',
		};
	}

	/**
	 * @param array<string, mixed> $values Values to merge.
	 * @return void
	 */
	public static function record( array $values ) {
		update_option( self::STATUS_OPTION, array_merge( self::status(), $values ), false );
	}

	/**
	 * @param ApiException $e Error.
	 * @return string
	 */
	private static function describe( ApiException $e ) {
		return $e->status > 0 ? $e->getMessage() . ' (HTTP ' . $e->status . ')' : $e->getMessage();
	}
}
