<?php
/**
 * Uninstall cleanup. Removes only assets this plugin owns, by exact name
 * (security-rules Rule 03 / quality-gate 2.3 — no wildcard deletes).
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Audit log table on the network base prefix; identifier bound via %i.
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->base_prefix . 'beardo_mac_audit_log' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- dropping the plugin's own table on uninstall.
