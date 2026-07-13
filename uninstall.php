<?php
/**
 * Fires only when the plugin is deleted from wp-admin (not on simple deactivation).
 * Removes custom tables and options — irreversible, by design, matching user intent.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

/**
 * Only drop data if the site owner has opted in via this filter/constant.
 * By default we PRESERVE poll data on uninstall to avoid accidental data loss —
 * flip this to true (e.g. define('MP_REMOVE_DATA_ON_UNINSTALL', true) in wp-config.php)
 * if you want a truly clean removal.
 */
$remove_data = defined( 'MP_REMOVE_DATA_ON_UNINSTALL' ) && MP_REMOVE_DATA_ON_UNINSTALL;
$remove_data = apply_filters( 'mp_remove_data_on_uninstall', $remove_data );

if ( $remove_data ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mp_poll_votes" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mp_poll_options" );
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}mp_polls" );

	delete_option( 'mp_db_version' );
	delete_option( 'mp_voter_salt' );
}
