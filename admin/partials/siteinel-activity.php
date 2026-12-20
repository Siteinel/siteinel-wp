<?php
/**
 * AI visits: totals per period, and a line chart drawn by admin/js/siteinel-activity.js.
 *
 * @package Siteinel
 *
 * @var array<string, array{labels: list<string>, series: array<string, list<int>>, totals: array<string, int>, all: array{checked: int, passed: int, stopped: int}}> $data
 * @var array<string, string> $kinds
 * @var array<string, string> $names
 * @var array<string, string> $all   Empty when passed visits cannot be counted here.
 * @var int|null $since
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}
?>
<div class="siteinel-activity" data-activity="<?php echo esc_attr( (string) wp_json_encode( $data ) ); ?>" data-names="<?php echo esc_attr( (string) wp_json_encode( $kinds ) ); ?>">
	<?php if ( array() !== $all ) : ?>
		<p class="siteinel-activity-summary">
			<?php
			/* translators: 1: requests checked, 2: let through, 3: stopped by a captcha or 403 */
			echo esc_html( sprintf( __( 'Last 24 hours: %1$s checked, %2$s passed, %3$s stopped.', 'siteinel' ), number_format_i18n( $data['day']['all']['checked'] ), number_format_i18n( $data['day']['all']['passed'] ), number_format_i18n( $data['day']['all']['stopped'] ) ) );
			?>
		</p>
	<?php endif; ?>
	<table class="siteinel-activity-totals">
		<thead>
			<tr>
				<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Visits', 'siteinel' ); ?></span></th>
				<?php foreach ( $names as $siteinel_name ) : ?>
					<th scope="col"><?php echo esc_html( $siteinel_name ); ?></th>
				<?php endforeach; ?>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $all as $siteinel_kind => $siteinel_label ) : ?>
				<tr>
					<th scope="row"><?php echo esc_html( $siteinel_label ); ?></th>
					<?php foreach ( array_keys( $names ) as $siteinel_period ) : ?>
						<td><?php echo esc_html( number_format_i18n( $data[ $siteinel_period ]['all'][ $siteinel_kind ] ) ); ?></td>
					<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
			<?php foreach ( $kinds as $siteinel_kind => $siteinel_label ) : ?>
				<tr>
					<th scope="row"><span class="siteinel-key siteinel-key-<?php echo esc_attr( $siteinel_kind ); ?>" aria-hidden="true"></span><?php echo esc_html( $siteinel_label ); ?></th>
					<?php foreach ( array_keys( $names ) as $siteinel_period ) : ?>
						<td><?php echo esc_html( number_format_i18n( $data[ $siteinel_period ]['totals'][ $siteinel_kind ] ) ); ?></td>
					<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php if ( 0 === $data['month']['totals']['suspected'] ) : ?>
		<p><?php esc_html_e( 'No suspected AI visits in the last 30 days.', 'siteinel' ); ?></p>
	<?php else : ?>
		<div class="siteinel-activity-periods" role="group" aria-label="<?php esc_attr_e( 'Period shown in the graph', 'siteinel' ); ?>" hidden>
			<?php foreach ( $names as $siteinel_period => $siteinel_name ) : ?>
				<button type="button" class="button" data-period="<?php echo esc_attr( $siteinel_period ); ?>" aria-pressed="<?php echo 'day' === $siteinel_period ? 'true' : 'false'; ?>"><?php echo esc_html( $siteinel_name ); ?></button>
			<?php endforeach; ?>
		</div>
		<div class="siteinel-activity-chart" hidden></div>
		<details class="siteinel-activity-table" hidden><summary><?php esc_html_e( 'Show the graph as a table', 'siteinel' ); ?></summary><table class="widefat striped"></table></details>
	<?php endif; ?>
	<?php if ( array() !== $all ) : ?>
		<p class="description"><?php esc_html_e( 'Checked: every request Siteinel looked at. Passed: the ones it let through, also when they were suspected. Pages that a CDN answers itself are not counted.', 'siteinel' ); ?></p>
		<?php if ( null !== $since ) : ?>
			<p class="description">
				<?php
				/* translators: %s: date */
				echo esc_html( sprintf( __( 'Checked and passed visits are counted since %s.', 'siteinel' ), (string) wp_date( (string) get_option( 'date_format' ), $since ) ) );
				?>
			</p>
		<?php endif; ?>
	<?php endif; ?>
	<p class="description"><?php esc_html_e( 'Suspected: every request that looked like AI or a bot. Challenged and blocked are part of it: the ones that got a captcha, or 403 Forbidden.', 'siteinel' ); ?></p>
</div>
