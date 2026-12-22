<?php
/**
 * AI visits: numbers per period, and a line chart drawn by admin/js/siteinel-activity.js.
 *
 * @package Siteinel
 *
 * @var array<string, array{labels: list<string>, series: array<string, list<int>>, totals: array<string, int>, all: array{checked: int, passed: int, stopped: int}}> $data
 * @var array<string, string> $kinds
 * @var array<string, string> $names
 * @var array<string, string> $all   Empty when passed visits cannot be counted here.
 * @var int|null $since
 * @var array<string, array{total: int, rows: array<string, int>}> $outcomes
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}
?>
<div class="siteinel-activity" data-activity="<?php echo esc_attr( (string) wp_json_encode( $data ) ); ?>" data-names="<?php echo esc_attr( (string) wp_json_encode( $kinds ) ); ?>">
	<div class="siteinel-card-head">
		<h2><?php esc_html_e( 'AI visits', 'siteinel' ); ?></h2>
		<div class="siteinel-activity-periods" role="group" aria-label="<?php esc_attr_e( 'Period', 'siteinel' ); ?>" hidden>
			<?php foreach ( $names as $siteinel_period => $siteinel_name ) : ?>
				<button type="button" class="button" data-period="<?php echo esc_attr( $siteinel_period ); ?>" aria-pressed="<?php echo 'day' === $siteinel_period ? 'true' : 'false'; ?>"><?php echo esc_html( $siteinel_name ); ?></button>
			<?php endforeach; ?>
		</div>
	</div>
	<?php // The script shows one period at a time; without it, all three stay visible with their names. ?>
	<?php foreach ( $names as $siteinel_period => $siteinel_name ) : ?>
		<div data-numbers="<?php echo esc_attr( $siteinel_period ); ?>">
			<h3 class="siteinel-period-name"><?php echo esc_html( $siteinel_name ); ?></h3>
			<dl class="siteinel-numbers">
				<?php foreach ( $all as $siteinel_kind => $siteinel_label ) : ?>
					<div><dt><?php echo esc_html( $siteinel_label ); ?></dt><dd><?php echo esc_html( number_format_i18n( $data[ $siteinel_period ]['all'][ $siteinel_kind ] ) ); ?></dd></div>
				<?php endforeach; ?>
				<?php foreach ( $kinds as $siteinel_kind => $siteinel_label ) : ?>
					<div><dt><span class="siteinel-key siteinel-key-<?php echo esc_attr( $siteinel_kind ); ?>" aria-hidden="true"></span><?php echo esc_html( $siteinel_label ); ?></dt><dd><?php echo esc_html( number_format_i18n( $data[ $siteinel_period ]['totals'][ $siteinel_kind ] ) ); ?></dd></div>
				<?php endforeach; ?>
			</dl>
			<?php if ( $outcomes[ $siteinel_period ]['total'] > 0 ) : ?>
				<details class="siteinel-activity-more">
					<summary><?php esc_html_e( 'What became of every request', 'siteinel' ); ?></summary>
					<table class="siteinel-table">
						<tbody>
							<?php foreach ( $outcomes[ $siteinel_period ]['rows'] as $siteinel_label => $siteinel_count ) : ?>
								<tr><th scope="row"><?php echo esc_html( $siteinel_label ); ?></th><td><?php echo esc_html( number_format_i18n( $siteinel_count ) ); ?></td></tr>
							<?php endforeach; ?>
						</tbody>
						<tfoot><tr><th scope="row"><?php esc_html_e( 'All requests', 'siteinel' ); ?></th><td><?php echo esc_html( number_format_i18n( $outcomes[ $siteinel_period ]['total'] ) ); ?></td></tr></tfoot>
					</table>
				</details>
			<?php endif; ?>
		</div>
	<?php endforeach; ?>
	<?php if ( 0 === $data['month']['totals']['suspected'] ) : ?>
		<p><?php esc_html_e( 'No suspected AI visits in the last 30 days.', 'siteinel' ); ?></p>
	<?php else : ?>
		<div class="siteinel-activity-chart" hidden></div>
	<?php endif; ?>
	<details class="siteinel-activity-more">
		<summary><?php esc_html_e( 'What the numbers mean', 'siteinel' ); ?></summary>
		<?php if ( array() !== $all ) : ?>
			<p><?php esc_html_e( 'Checked: every request Siteinel looked at. Passed: the ones it let through, also when they were suspected. Pages that a CDN answers itself are not counted.', 'siteinel' ); ?></p>
			<?php if ( null !== $since ) : ?>
				<p>
					<?php
					/* translators: %s: date */
					echo esc_html( sprintf( __( 'Checked and passed visits are counted since %s.', 'siteinel' ), (string) wp_date( (string) get_option( 'date_format' ), $since ) ) );
					?>
				</p>
			<?php endif; ?>
		<?php endif; ?>
		<p><?php esc_html_e( 'Suspected: every request that looked like AI or a bot. Challenged and blocked are part of it: the ones that got a captcha, or 403 Forbidden.', 'siteinel' ); ?></p>
	</details>
	<?php if ( 0 !== $data['month']['totals']['suspected'] ) : ?>
		<details class="siteinel-activity-more siteinel-activity-table" hidden><summary><?php esc_html_e( 'Show the graph as a table', 'siteinel' ); ?></summary><div class="siteinel-scroll"><table class="siteinel-table"></table></div></details>
	<?php endif; ?>
</div>
