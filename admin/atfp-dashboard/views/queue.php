<?php
/**
 * The Translation Queue tab: a skeleton of the table that admin/atfp-dashboard/js/atfp-queue.js fills from the REST routes of the
 * queue. The skeleton is printed by the server, so the card has its shape from the first paint.
 *
 * @package ATFPP
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The Restart buttons point to AutoPoly Pro.
$atfp_queue_pro_url = 'https://coolplugins.net/product/autopoly-ai-translation-for-polylang/?' . ( class_exists( 'ATFP_Helper' ) ? sanitize_text_field( ATFP_Helper::utm_source_text() ) : 'utm_source=atfp_plugin' ) . '&utm_medium=inside&utm_campaign=get_pro&utm_content=';

// Header cells: the key of the sort (empty = not sortable), the class of the column and the label.
$atfp_queue_columns = array(
	array( 'job_id', 'is-id', __( 'ID', 'automatic-translations-for-polylang' ) ),
	array( 'title', 'is-post', __( 'Content', 'automatic-translations-for-polylang' ) ),
	array( 'language', 'is-language', __( 'Target Language', 'automatic-translations-for-polylang' ) ),
	array( 'provider', 'is-provider', __( 'Translation Provider', 'automatic-translations-for-polylang' ) ),
	array( 'state', 'is-status', __( 'Status', 'automatic-translations-for-polylang' ) ),
	array( '', 'is-progress', __( 'Progress', 'automatic-translations-for-polylang' ) ),
	array( '', 'is-message', __( 'Last message', 'automatic-translations-for-polylang' ) ),
	array( 'queued', 'is-started', __( 'Started', 'automatic-translations-for-polylang' ) ),
	array( '', 'is-actions', __( 'Actions', 'automatic-translations-for-polylang' ) ),
);

// One placeholder bar for each cell of a skeleton row: the width class of the bar.
$atfp_queue_skeleton = array( 'is-xs', 'is-lg', 'is-md', 'is-md', 'is-pill', 'is-lg', 'is-lg', 'is-md', 'is-btn' );

?>
<div class="atfp-queue-wrap">
	<div id="atfp-queue" class="atfp-queue is-loading" aria-busy="true">
		<header class="atfp-queue__header">
			<div class="atfp-queue__heading">
				<h1><?php esc_html_e( 'Translation Queue', 'automatic-translations-for-polylang' ); ?></h1>
				<p>
					<?php esc_html_e( 'Track the progress and status of your translations. View completed translations and cancel pending or ongoing translations. Restarting failed or cancelled translations is available in AutoPoly Pro.', 'automatic-translations-for-polylang' ); ?>
					<br />
					<strong class="atfp-note-label"><?php esc_html_e( 'Note:', 'automatic-translations-for-polylang' ); ?></strong>
					<?php esc_html_e( 'If you’re using Google Translate, Yandex Translate, Chrome Built-in AI, or Edge Built-in AI, keep the page of the translation open until it is complete.', 'automatic-translations-for-polylang' ); ?>
				</p>
			</div>
			<span class="atfp-queue__live" data-live hidden><span class="atfp-queue__live-dot" aria-hidden="true"></span><span data-live-text></span></span>
		</header>

		<div class="atfp-queue__message" role="status" aria-live="polite" data-message hidden></div>

		<div class="atfp-queue__toolbar">
			<ul class="atfp-queue__views" data-views aria-label="<?php esc_attr_e( 'Filter by status', 'automatic-translations-for-polylang' ); ?>">
				<?php for ( $atfp_queue_i = 0; $atfp_queue_i < 5; $atfp_queue_i++ ) : ?>
					<li><span class="atfp-sk is-view"></span></li>
				<?php endfor; ?>
			</ul>
			<div class="atfp-queue__buttons">
				<label class="atfp-queue__sortbox">
					<span><?php esc_html_e( 'Sort', 'automatic-translations-for-polylang' ); ?></span>
					<select data-sort-select></select>
				</label>
				<a class="button button-primary atfp-queue__pro" data-restart-all hidden href="<?php echo esc_url( $atfp_queue_pro_url . 'queue_restart_all' ); ?>" target="_blank" rel="noopener noreferrer" title="<?php esc_attr_e( 'Restarting translations is a Pro feature. Get AutoPoly Pro.', 'automatic-translations-for-polylang' ); ?>"><?php esc_html_e( 'Restart All', 'automatic-translations-for-polylang' ); ?></a>
				<button type="button" class="button atfp-queue-cancel-all" data-cancel-all title="<?php esc_attr_e( 'Cancel all pending and ongoing translations.', 'automatic-translations-for-polylang' ); ?>" disabled><?php esc_html_e( 'Cancel All', 'automatic-translations-for-polylang' ); ?></button>
				<button type="button" class="button" data-clear-finished title="<?php esc_attr_e( 'Remove completed, failed, cancelled, and skipped entries from the queue.', 'automatic-translations-for-polylang' ); ?>" disabled><?php esc_html_e( 'Clear Finished Entries', 'automatic-translations-for-polylang' ); ?></button>
			</div>
		</div>

		<div class="atfp-queue__tablewrap">
			<table class="atfp-queue__table">
				<caption class="screen-reader-text"><?php esc_html_e( 'Translations in the queue', 'automatic-translations-for-polylang' ); ?></caption>
				<thead>
					<tr>
						<?php foreach ( $atfp_queue_columns as $atfp_queue_column ) : ?>
							<th scope="col" class="<?php echo esc_attr( $atfp_queue_column[1] . ( '' !== $atfp_queue_column[0] ? ' is-sortable' : '' ) ); ?>"<?php echo '' !== $atfp_queue_column[0] ? ' data-sort-key="' . esc_attr( $atfp_queue_column[0] ) . '" aria-sort="none"' : ''; ?>>
								<?php if ( '' !== $atfp_queue_column[0] ) : ?>
									<button type="button" class="atfp-queue__sort" data-sort="<?php echo esc_attr( $atfp_queue_column[0] ); ?>">
										<span><?php echo esc_html( $atfp_queue_column[2] ); ?></span>
										<span class="atfp-queue__arrows" aria-hidden="true"></span>
									</button>
								<?php else : ?>
									<?php echo esc_html( $atfp_queue_column[2] ); ?>
								<?php endif; ?>
							</th>
						<?php endforeach; ?>
					</tr>
				</thead>
				<tbody data-rows>
					<?php for ( $atfp_queue_row = 0; $atfp_queue_row < 6; $atfp_queue_row++ ) : ?>
						<tr class="atfp-queue__skeleton-row" aria-hidden="true">
							<?php foreach ( $atfp_queue_skeleton as $atfp_queue_index => $atfp_queue_width ) : ?>
								<td data-label="<?php echo esc_attr( $atfp_queue_columns[ $atfp_queue_index ][2] ); ?>"><span class="atfp-sk <?php echo esc_attr( $atfp_queue_width ); ?>"></span></td>
							<?php endforeach; ?>
						</tr>
					<?php endfor; ?>
				</tbody>
			</table>
		</div>

		<div class="atfp-queue__footer">
			<p class="atfp-queue__info" data-info><span class="atfp-sk is-sm"></span></p>
			<div class="atfp-queue__pager">
				<label class="atfp-queue__perpage">
					<span><?php esc_html_e( 'Rows per page', 'automatic-translations-for-polylang' ); ?></span>
					<select data-per-page></select>
				</label>
				<span class="atfp-queue__page" data-page></span>
				<button type="button" class="button" data-prev disabled><?php esc_html_e( 'Previous', 'automatic-translations-for-polylang' ); ?></button>
				<button type="button" class="button" data-next disabled><?php esc_html_e( 'Next', 'automatic-translations-for-polylang' ); ?></button>
			</div>
		</div>

		<noscript><p><?php esc_html_e( 'This page needs JavaScript to show the queue.', 'automatic-translations-for-polylang' ); ?></p></noscript>
	</div>
</div>
