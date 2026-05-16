<?php
/**
 * Uninstall routine for Agenda Lite.
 *
 * The plugin keeps operational records in custom tables by default
 * (bookings, clients, payments and audit/history data). Those records may
 * be business or legal records, so uninstall removes runtime/configuration
 * data but does not drop user data tables.
 *
 * @package LiteCal
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$litecal_roles_obj = function_exists( 'wp_roles' ) ? wp_roles() : null;
$litecal_roles     = ( $litecal_roles_obj instanceof \WP_Roles ) ? array_keys( (array) $litecal_roles_obj->roles ) : array( 'administrator', 'editor', 'shop_manager' );

foreach ( $litecal_roles as $litecal_role_slug ) {
	$litecal_role = get_role( (string) $litecal_role_slug );
	if ( $litecal_role && $litecal_role->has_cap( 'manage_agendalite' ) ) {
		$litecal_role->remove_cap( 'manage_agendalite' );
	}
}

$litecal_booking_role = defined( 'LITECAL_BOOKING_MANAGER_ROLE' ) ? LITECAL_BOOKING_MANAGER_ROLE : 'litecal_booking_manager';
if ( get_role( $litecal_booking_role ) ) {
	remove_role( $litecal_booking_role );
}

wp_clear_scheduled_hook( 'litecal_cron_cleanup' );
wp_clear_scheduled_hook( 'litecal_bookings_expired' );

$litecal_options_to_delete = array(
	'litecal_settings',
	'litecal_integrations',
	'litecal_appearance',
	'litecal_email_templates',
	'litecal_email_template_status',
	'litecal_schedules',
	'litecal_default_schedule',
	'litecal_event_order',
	'litecal_employee_order',
	'litecal_schedule_order',
	'litecal_wp_salt_fingerprint',
	'litecal_cron_health_checked_at',
	'litecal_last_reminder_run_ts',
	'litecal_last_reminder_stats',
	'litecal_bookings_cache_v',
	'litecal_paid_notifications_seen_at',
	'litecal_hidden_customer_pending_reconciled_at',
);

foreach ( $litecal_options_to_delete as $litecal_option_name ) {
	delete_option( $litecal_option_name );
}

delete_transient( 'litecal_notice' );

if ( $wpdb instanceof wpdb ) {
	$litecal_option_table  = esc_sql( $wpdb->options );
	$litecal_like_patterns = array(
		'_transient_litecal_%',
		'_transient_timeout_litecal_%',
		'litecal_event_settings_draft_%',
		'litecal_bookings_columns_%',
		'litecal_lock_%',
		'litecal_booking_abuse_%',
	);

	foreach ( $litecal_like_patterns as $litecal_like_pattern ) {
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Cleanup during uninstall on trusted WordPress options table; placeholders cannot represent identifiers.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM `' . $litecal_option_table . '` WHERE option_name LIKE %s',
				$litecal_like_pattern
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
	}
}
