<?php
/**
 * View: Add New / Edit Poll screen.
 * Expects: $poll_id, $poll, $options, $results (from MP_Admin::render_edit_page).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$is_edit = ! empty( $poll );

$title       = $is_edit ? $poll['title'] : '';
$description = $is_edit ? $poll['description'] : '';
$status      = $is_edit ? $poll['status'] : 'active';
$allow_multi = $is_edit ? (int) $poll['allow_multiple'] : 0;
$show_before = $is_edit ? (int) $poll['show_results_before_vote'] : 0;
$show_voters = $is_edit ? (int) $poll['show_voter_count'] : 1;
$expires_at  = ( $is_edit && ! empty( $poll['expires_at'] ) ) ? mysql2date( 'Y-m-d\TH:i', $poll['expires_at'] ) : '';

if ( empty( $options ) ) {
	$options = array(
		array( 'id' => 0, 'option_text' => '' ),
		array( 'id' => 0, 'option_text' => '' ),
	);
}
?>
<div class="wrap mp-admin-wrap">
	<h1><?php echo $is_edit ? esc_html__( 'Edit Poll', 'messenger-polls' ) : esc_html__( 'Add New Poll', 'messenger-polls' ); ?></h1>

	<div class="mp-admin-layout">
		<form method="post" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="mp-admin-form">
			<?php wp_nonce_field( 'mp_save_poll', 'mp_nonce' ); ?>
			<input type="hidden" name="mp_action" value="save_poll" />
			<input type="hidden" name="poll_id" value="<?php echo esc_attr( $poll_id ); ?>" />

			<div class="mp-card">
				<label class="mp-field-label" for="mp-title"><?php esc_html_e( 'Poll question', 'messenger-polls' ); ?></label>
				<input type="text" id="mp-title" name="title" value="<?php echo esc_attr( $title ); ?>" class="large-text" placeholder="<?php esc_attr_e( 'e.g. What should we build next?', 'messenger-polls' ); ?>" required maxlength="255" />

				<label class="mp-field-label" for="mp-description"><?php esc_html_e( 'Description (optional)', 'messenger-polls' ); ?></label>
				<textarea id="mp-description" name="description" class="large-text" rows="2" maxlength="500"><?php echo esc_textarea( $description ); ?></textarea>
			</div>

			<div class="mp-card">
				<label class="mp-field-label"><?php esc_html_e( 'Options', 'messenger-polls' ); ?></label>
				<div id="mp-options-repeater">
					<?php foreach ( $options as $i => $opt ) : ?>
						<div class="mp-option-row">
							<input type="hidden" name="options[<?php echo esc_attr( $i ); ?>][id]" value="<?php echo esc_attr( $opt['id'] ); ?>" />
							<input type="text" name="options[<?php echo esc_attr( $i ); ?>][text]" value="<?php echo esc_attr( $opt['option_text'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( sprintf( __( 'Option %d', 'messenger-polls' ), $i + 1 ) ); ?>" maxlength="255" />
							<button type="button" class="button mp-remove-option" aria-label="<?php esc_attr_e( 'Remove option', 'messenger-polls' ); ?>">&times;</button>
						</div>
					<?php endforeach; ?>
				</div>
				<button type="button" class="button" id="mp-add-option">+ <?php esc_html_e( 'Add option', 'messenger-polls' ); ?></button>
				<template id="mp-option-template">
					<div class="mp-option-row">
						<input type="hidden" name="options[__INDEX__][id]" value="0" />
						<input type="text" name="options[__INDEX__][text]" value="" class="regular-text" placeholder="<?php esc_attr_e( 'New option', 'messenger-polls' ); ?>" maxlength="255" />
						<button type="button" class="button mp-remove-option" aria-label="<?php esc_attr_e( 'Remove option', 'messenger-polls' ); ?>">&times;</button>
					</div>
				</template>
			</div>

			<div class="mp-card">
				<label class="mp-field-label"><?php esc_html_e( 'Settings', 'messenger-polls' ); ?></label>

				<p>
					<label>
						<input type="checkbox" name="allow_multiple" value="1" <?php checked( $allow_multi, 1 ); ?> />
						<?php esc_html_e( 'Allow selecting multiple options', 'messenger-polls' ); ?>
					</label>
				</p>
				<p>
					<label>
						<input type="checkbox" name="show_results_before_vote" value="1" <?php checked( $show_before, 1 ); ?> />
						<?php esc_html_e( 'Let people view results before voting', 'messenger-polls' ); ?>
					</label>
				</p>
				<p>
					<label>
						<input type="checkbox" name="show_voter_count" value="1" <?php checked( $show_voters, 1 ); ?> />
						<?php esc_html_e( 'Show total voter count under results', 'messenger-polls' ); ?>
					</label>
				</p>

				<label class="mp-field-label" for="mp-status"><?php esc_html_e( 'Status', 'messenger-polls' ); ?></label>
				<select id="mp-status" name="status">
					<option value="active" <?php selected( $status, 'active' ); ?>><?php esc_html_e( 'Active', 'messenger-polls' ); ?></option>
					<option value="closed" <?php selected( $status, 'closed' ); ?>><?php esc_html_e( 'Closed', 'messenger-polls' ); ?></option>
				</select>

				<label class="mp-field-label" for="mp-expires"><?php esc_html_e( 'Auto-close at (optional)', 'messenger-polls' ); ?></label>
				<input type="datetime-local" id="mp-expires" name="expires_at" value="<?php echo esc_attr( $expires_at ); ?>" />
			</div>

			<p class="submit">
				<button type="submit" class="button button-primary button-hero">
					<?php echo $is_edit ? esc_html__( 'Update Poll', 'messenger-polls' ) : esc_html__( 'Create Poll', 'messenger-polls' ); ?>
				</button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=messenger-polls' ) ); ?>" class="button">
					<?php esc_html_e( 'Cancel', 'messenger-polls' ); ?>
				</a>
			</p>
		</form>

		<div class="mp-admin-sidebar">
			<?php if ( $is_edit ) : ?>
				<div class="mp-card">
					<h3><?php esc_html_e( 'Shortcode', 'messenger-polls' ); ?></h3>
					<p><?php esc_html_e( 'Paste this into any post, page, or widget:', 'messenger-polls' ); ?></p>
					<input type="text" readonly class="widefat" value="[messenger_poll id=&quot;<?php echo esc_attr( $poll_id ); ?>&quot;]" onclick="this.select();" />
				</div>

				<?php if ( $results && $results['total'] > 0 ) : ?>
					<div class="mp-card">
						<h3><?php esc_html_e( 'Current Results', 'messenger-polls' ); ?></h3>
						<?php echo MP_Shortcode::instance()->render_results_markup( $results, array(), true ); ?>
					</div>
				<?php endif; ?>
			<?php else : ?>
				<div class="mp-card">
					<h3><?php esc_html_e( 'Tip', 'messenger-polls' ); ?></h3>
					<p><?php esc_html_e( 'After saving, you\'ll get a shortcode to paste anywhere on your site.', 'messenger-polls' ); ?></p>
				</div>
			<?php endif; ?>
		</div>
	</div>
</div>
