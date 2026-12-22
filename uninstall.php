<?php
/**
 * Removes the plugin's tables and options.
 *
 * @package AIWithMe
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

foreach ( array( 'tokens', 'grants', 'clients', 'records', 'record_fields', 'publishes', 'setting_changes', 'writes' ) as $aiwm_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'aiwm_' . $aiwm_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
delete_option( 'aiwm_schema_version' );
delete_option( 'aiwm_features' ); // The feature switches.
delete_option( 'aiwm_stores' ); // Each feature's chosen store.
delete_option( 'aiwm_update_floor' ); // aiwm-self-update
delete_option( 'aiwm_expiry' ); // Each connection's end and the expiry email sent for it.
delete_option( 'aiwm_expiry_emails' ); // The Settings switch for those emails.
delete_metadata( 'user', 0, 'aiwm_revoked_at', '', true ); // When each user's connections were revoked for a password change.
delete_metadata( 'user', 0, 'aiwm_allow_default', '', true ); // The ceiling each user last chose on the Allow screen.
// Rate-limit counters, pending consent requests and authorization codes, add-ons' update floors, and cached client
// metadata documents and update manifests (transients and their timeouts).
foreach ( array( 'aiwm_rl_', 'aiwm_consent_', 'aiwm_code_', 'aiwm_update_floor_', '_transient_aiwm_', '_transient_timeout_aiwm_' ) as $aiwm_prefix ) {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( $aiwm_prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
}
