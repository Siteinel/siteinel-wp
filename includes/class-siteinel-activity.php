<?php
/**
 * Checked, passed, suspected, challenged and blocked visits: the box on the settings screen and the dashboard widget.
 *
 * @package    Siteinel
 * @subpackage Siteinel/includes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Siteinel\WP\Gate\ActivityLog;
use Siteinel\WP\Gate\Storage;

/**
 * Reads the gate's hourly counts and shows them for 24 hours, 7 days and 30 days.
 */
class Siteinel_Activity {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'add_widget' ) );
	}

	/**
	 * @return void
	 */
	public static function add_widget() {
		if ( Siteinel_Settings::dashboard_widget() && current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'siteinel_activity', __( 'Siteinel: AI visits', 'siteinel' ), array( __CLASS__, 'render_widget' ), null, null, 'normal', 'high' );
		}
	}

	/**
	 * @return void
	 */
	public static function render_widget() {
		echo '<div class="siteinel-admin">';
		self::render();
		echo '<p><a href="' . esc_url( admin_url( 'options-general.php?page=siteinel' ) ) . '">' . esc_html__( 'Siteinel settings', 'siteinel' ) . '</a></p></div>';
	}

	/**
	 * @return void
	 */
	public static function render() {
		$log   = Storage::activity();
		$hours = $log->hours( time() );
		$data  = self::data( $hours, time(), wp_timezone() );
		$since = $log->countsPassed() ? self::passed_since( $hours ) : null;
		$kinds = array(
			'suspected'  => __( 'Suspected', 'siteinel' ),
			'challenged' => __( 'Challenged', 'siteinel' ),
			'blocked'    => __( 'Blocked', 'siteinel' ),
		);
		$all   = $log->countsPassed() ? array(
			'checked' => __( 'Checked', 'siteinel' ),
			'passed'  => _x( 'Passed', 'visits', 'siteinel' ),
		) : array();
		$names = array(
			'day'   => __( '24 hours', 'siteinel' ),
			'week'  => __( '7 days', 'siteinel' ),
			'month' => __( '30 days', 'siteinel' ),
		);
		$outcomes = self::outcomes( $log->visits( time() ), time(), wp_timezone() );
		require plugin_dir_path( __DIR__ ) . 'admin/partials/siteinel-activity.php';
	}

	/**
	 * What became of every request, per period. The numbers of a period add up to its total.
	 *
	 * @param array<int, array<string, int>> $hours Counts per hour and Outcome, from ActivityLog.
	 * @param int                            $now   Unix time.
	 * @param DateTimeZone                   $zone  Site time zone.
	 * @return array<string, array{total: int, rows: array<string, int>}> Label => count.
	 */
	public static function outcomes( array $hours, $now, DateTimeZone $zone ) {
		$labels = array(
			'passed'           => __( 'Passed at once', 'siteinel' ),
			'passed_captcha'   => __( 'Passed after a captcha', 'siteinel' ),
			'challenged'       => __( 'Got a captcha', 'siteinel' ),
			'blocked_ai'       => __( 'Blocked: AI bot by name', 'siteinel' ),
			'blocked_bot'      => __( 'Blocked: confirmed bot', 'siteinel' ),
			'blocked_country'  => __( 'Blocked: country', 'siteinel' ),
			'blocked_captchas' => __( 'Blocked: five wrong captchas', 'siteinel' ),
			'blocked_search'   => __( 'Blocked: search engine', 'siteinel' ),
		);
		$today  = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( 0, 0 );
		$first  = array(
			'day'   => intdiv( $now, 3600 ) - 23,
			'week'  => intdiv( $today->modify( '-6 days' )->getTimestamp(), 3600 ),
			'month' => intdiv( $today->modify( '-29 days' )->getTimestamp(), 3600 ),
		);
		$data   = array();
		foreach ( $first as $period => $since ) {
			$rows = array();
			foreach ( $labels as $outcome => $label ) {
				$rows[ $label ] = 0;
				foreach ( $hours as $hour => $counts ) {
					$rows[ $label ] += $hour >= $since ? $counts[ $outcome ] ?? 0 : 0;
				}
			}
			$data[ $period ] = array(
				'total' => array_sum( $rows ),
				'rows'  => $rows,
			);
		}

		return $data;
	}

	/**
	 * When passed visits were first counted, if suspected ones had been before: the plugin was updated then.
	 *
	 * @param array<int, array<string, int>> $hours Counts per hour, oldest first.
	 * @return int|null Unix time.
	 */
	public static function passed_since( array $hours ) {
		foreach ( $hours as $hour => $counts ) {
			if ( isset( $counts['passed'] ) ) {
				return array_key_first( $hours ) === $hour ? null : $hour * 3600;
			}
		}

		return null;
	}

	/**
	 * Counts per period: hourly for 24 hours, daily (in the site's time zone) for 7 and 30 days.
	 *
	 * @param array<int, array<string, int>> $hours Counts per hour, from ActivityLog.
	 * @param int                            $now   Unix time.
	 * @param DateTimeZone                   $zone  Site time zone.
	 * @return array<string, array{labels: list<string>, series: array<string, list<int>>, totals: array<string, int>, all: array{checked: int, passed: int, stopped: int}}>
	 */
	public static function data( array $hours, $now, DateTimeZone $zone ) {
		$buckets = array(
			'day'   => array(),
			'week'  => array(),
			'month' => array(),
		);
		$hour    = intdiv( $now, 3600 );
		for ( $h = $hour - 23; $h <= $hour; $h++ ) {
			$buckets['day'][ $h ] = (string) wp_date( (string) get_option( 'time_format', 'H:i' ), $h * 3600, $zone );
		}
		$today = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( 12, 0 );
		for ( $d = 29; $d >= 0; $d-- ) {
			$day                                    = $today->modify( "-{$d} days" );
			$buckets['month'][ $day->format( 'Y-m-d' ) ] = (string) wp_date( 'M j', $day->getTimestamp(), $zone );
		}
		$buckets['week'] = array_slice( $buckets['month'], -7, null, true );

		$data = array();
		foreach ( $buckets as $period => $labels ) {
			$series = array();
			foreach ( ActivityLog::KINDS as $kind ) {
				$series[ $kind ] = array_fill_keys( array_keys( $labels ), 0 );
				foreach ( $hours as $h => $counts ) {
					$key = self::bucket( $period, $h, $zone );
					if ( isset( $series[ $kind ][ $key ] ) ) {
						$series[ $kind ][ $key ] += $counts[ $kind ] ?? 0;
					}
				}
			}
			$passed = 0;
			foreach ( $hours as $h => $counts ) {
				$passed += isset( $labels[ self::bucket( $period, $h, $zone ) ] ) ? $counts['passed'] ?? 0 : 0;
			}
			$totals  = array_map( 'array_sum', $series );
			$stopped = $totals['challenged'] + $totals['blocked'];
			$data[ $period ] = array(
				'labels' => array_values( $labels ),
				'series' => array_map( 'array_values', $series ),
				'totals' => $totals,
				'all'    => array(
					'checked' => $passed + $stopped,
					'passed'  => $passed,
					'stopped' => $stopped,
				),
			);
		}

		return $data;
	}

	/**
	 * @param string       $period Day, week or month.
	 * @param int          $hour   Unix time / 3600.
	 * @param DateTimeZone $zone   Site time zone.
	 * @return int|string
	 */
	private static function bucket( $period, $hour, DateTimeZone $zone ) {
		return 'day' === $period ? $hour : ( new DateTimeImmutable( '@' . ( $hour * 3600 ) ) )->setTimezone( $zone )->format( 'Y-m-d' );
	}
}
