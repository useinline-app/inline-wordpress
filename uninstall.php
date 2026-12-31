<?php
/**
 * Takes everything we saved with us.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'inline_waiting_rooms' );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- There can be many, and they all begin the same.
$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like( 'inline_wr_used_' ) . '%' ) );
