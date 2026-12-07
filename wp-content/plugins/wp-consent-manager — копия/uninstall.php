<?php
/**
 * Удаление плагина. Данные удаляются только при включённой опции.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$wcm_settings = get_option( 'wcm_settings', array() );

if ( empty( $wcm_settings['delete_data_on_uninstall'] ) ) {
	return;
}

global $wpdb;

$wcm_tables = array(
	$wpdb->prefix . 'cm_cookie_consents',
	$wpdb->prefix . 'cm_form_consents',
	$wpdb->prefix . 'cm_analytics_data',
	$wpdb->prefix . 'cm_deletion_acts',
	$wpdb->prefix . 'cm_audit_log',
	$wpdb->prefix . 'cm_inventory',
);

foreach ( $wcm_tables as $wcm_table ) {
	$wpdb->query( "DROP TABLE IF EXISTS `{$wcm_table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
}

delete_option( 'wcm_settings' );
delete_option( 'wcm_inventory' );
delete_option( 'wcm_db_version' );

wp_clear_scheduled_hook( 'wcm_daily_purge' );
