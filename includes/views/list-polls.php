<?php
/**
 * View: All Polls list screen.
 * Expects: $polls, $total, $pages, $paged (from MP_Admin::render_list_page).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap mp-admin-wrap">
	<div class="mp-admin-header">
		<h1><?php esc_html_e( 'Messenger Polls', 'messenger-polls' ); ?></h1>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=messenger-polls-new' ) ); ?>" class="page-title-action">
			<?php esc_html_e( 'Add New Poll', 'messenger-polls' ); ?>
		</a>
	</div>

	<?php if ( empty( $polls ) ) : ?>

		<div class="mp-empty-state">
			<span class="dashicons dashicons-chart-bar"></span>
			<h2><?php esc_html_e( 'No polls yet', 'messenger-polls' ); ?></h2>
			<p><?php esc_html_e( 'Create your first poll to get started.', 'messenger-polls' ); ?></p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=messenger-polls-new' ) ); ?>" class="button button-primary button-hero">
				<?php esc_html_e( 'Add New Poll', 'messenger-polls' ); ?>
			</a>
		</div>

	<?php else : ?>

		<table class="wp-list-table widefat fixed striped mp-polls-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Title', 'messenger-polls' ); ?></th>
					<th><?php esc_html_e( 'Shortcode', 'messenger-polls' ); ?></th>
					<th><?php esc_html_e( 'Status', 'messenger-polls' ); ?></th>
					<th><?php esc_html_e( 'Votes', 'messenger-polls' ); ?></th>
					<th><?php esc_html_e( 'Created', 'messenger-polls' ); ?></th>
					<th><?php esc_html_e( 'Actions', 'messenger-polls' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $polls as $poll ) :
					$poll_id      = (int) $poll['id'];
					$results      = MP_DB::get_results( $poll_id );
					$edit_url     = admin_url( 'admin.php?page=messenger-polls-new&poll_id=' . $poll_id );
					$delete_url   = wp_nonce_url( admin_url( 'admin.php?mp_action=delete_poll&poll_id=' . $poll_id ), 'mp_delete_poll_' . $poll_id );
					$toggle_url   = wp_nonce_url( admin_url( 'admin.php?mp_action=toggle_status&poll_id=' . $poll_id ), 'mp_toggle_status_' . $poll_id );
					$toggle_label = ( 'active' === $poll['status'] ) ? __( 'Close', 'messenger-polls' ) : __( 'Reopen', 'messenger-polls' );
					?>
					<tr>
						<td>
							<strong><a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $poll['title'] ); ?></a></strong>
						</td>
						<td>
							<code>[messenger_poll id="<?php echo esc_html( $poll_id ); ?>"]</code>
						</td>
						<td>
							<span class="mp-status-pill mp-status-pill--<?php echo esc_attr( $poll['status'] ); ?>">
								<?php echo esc_html( ucfirst( $poll['status'] ) ); ?>
							</span>
						</td>
						<td><?php echo esc_html( number_format_i18n( $results['total'] ) ); ?></td>
						<td><?php echo esc_html( mysql2date( get_option( 'date_format' ), $poll['created_at'] ) ); ?></td>
						<td>
							<a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'messenger-polls' ); ?></a>
							|
							<a href="<?php echo esc_url( $toggle_url ); ?>"><?php echo esc_html( $toggle_label ); ?></a>
							|
							<a href="<?php echo esc_url( $delete_url ); ?>" class="mp-delete-link" onclick="return confirm('<?php echo esc_js( __( 'Delete this poll permanently? This cannot be undone.', 'messenger-polls' ) ); ?>');">
								<?php esc_html_e( 'Delete', 'messenger-polls' ); ?>
							</a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $pages > 1 ) : ?>
			<div class="tablenav">
				<div class="tablenav-pages">
					<?php
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => add_query_arg( 'paged', '%#%' ),
								'format'    => '',
								'prev_text' => __( '&laquo;', 'messenger-polls' ),
								'next_text' => __( '&raquo;', 'messenger-polls' ),
								'total'     => $pages,
								'current'   => $paged,
							)
						)
					);
					?>
				</div>
			</div>
		<?php endif; ?>

	<?php endif; ?>
</div>
