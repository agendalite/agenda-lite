<?php
/**
 * Main plugin bootstrap singleton.
 *
 * @package LiteCal
 */

namespace LiteCal\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable Squiz.Commenting,WordPress.NamingConventions.ValidVariableName -- Project style preference: keep concise docs and legacy variable names without functional impact.

// phpcs:disable WordPress.PHP.YodaConditions.NotYoda,Universal.Operators.DisallowShortTernary.Found -- Project style preference; no functional impact.

use LiteCal\Admin\Admin;
use LiteCal\Admin\CustomerService;
use LiteCal\Frontend\BuilderIntegration;
use LiteCal\Frontend\PublicSite;
use LiteCal\Rest\Rest;

class Plugin {

	private const CRON_HOOK_CLEANUP          = 'litecal_cleanup_payments';
	private const CRON_SCHEDULE_PRIMARY      = 'agenda_lite_every_minute';
	private const CRON_SCHEDULE_COMPAT_OLD   = 'every_minute';
	private const CRON_SCHEDULE_COMPAT_FIVE  = 'litecal_five_minutes';
	private const CRON_HEALTH_CHECK_OPTION   = 'litecal_cron_health_checked_at';
	private const CRON_HEALTH_CHECK_INTERVAL = 300;

	private static $instance;
	private static $late_runtime_ready = false;

	public static function get_instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->init_modules();
		Admin::init();
		PublicSite::init();
		BuilderIntegration::init();
		Rest::init();
		add_action( 'init', array( self::class, 'init_late_runtime' ), 20 );
	}

	public static function init_late_runtime() {
		if ( self::$late_runtime_ready ) {
			return;
		}
		self::$late_runtime_ready = true;
		DB::maybe_migrate();
		Clients::maybe_backfill_bookings( 25 );
		CustomerService::reconcile_hidden_customer_pending_bookings_once();
	}

	public static function register_cron_schedules( $schedules ) {
		if ( ! is_array( $schedules ) ) {
			$schedules = array();
		}
		if ( ! isset( $schedules[ self::CRON_SCHEDULE_PRIMARY ] ) ) {
			$schedules[ self::CRON_SCHEDULE_PRIMARY ] = array(
				'interval' => MINUTE_IN_SECONDS,
				'display'  => 'Cada 1 minuto (Agenda Lite)',
			);
		}
		if ( ! isset( $schedules[ self::CRON_SCHEDULE_COMPAT_OLD ] ) ) {
			$schedules[ self::CRON_SCHEDULE_COMPAT_OLD ] = array(
				'interval' => MINUTE_IN_SECONDS,
				'display'  => 'Cada 1 minuto (compatibilidad)',
			);
		}
		if ( ! isset( $schedules[ self::CRON_SCHEDULE_COMPAT_FIVE ] ) ) {
			$schedules[ self::CRON_SCHEDULE_COMPAT_FIVE ] = array(
				'interval' => 300,
				'display'  => 'Cada 5 minutos (compatibilidad)',
			);
		}
		return $schedules;
	}

	private static function cron_events_for_hook( $hook ) {
		$hook = (string) $hook;
		if ( $hook === '' || ! function_exists( '_get_cron_array' ) ) {
			return array();
		}
		$cron = _get_cron_array();
		if ( ! is_array( $cron ) ) {
			return array();
		}
		$events = array();
		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) || empty( $hooks[ $hook ] ) || ! is_array( $hooks[ $hook ] ) ) {
				continue;
			}
			foreach ( $hooks[ $hook ] as $event ) {
				if ( ! is_array( $event ) ) {
					continue;
				}
				$events[] = array(
					'timestamp' => (int) $timestamp,
					'schedule'  => sanitize_key( (string) ( $event['schedule'] ?? '' ) ),
				);
			}
		}
		return $events;
	}

	private static function schedule_cleanup_event() {
		if ( ! wp_next_scheduled( self::CRON_HOOK_CLEANUP ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_SCHEDULE_PRIMARY, self::CRON_HOOK_CLEANUP );
		}
	}

	public static function ensure_cron_health( $force = false ) {
		$force   = (bool) $force;
		$now_ts  = time();
		$checked = (int) get_option( self::CRON_HEALTH_CHECK_OPTION, 0 );
		if ( ! $force && $checked > 0 && ( $now_ts - $checked ) < self::CRON_HEALTH_CHECK_INTERVAL ) {
			return;
		}
		update_option( self::CRON_HEALTH_CHECK_OPTION, $now_ts, false );

		$events        = self::cron_events_for_hook( self::CRON_HOOK_CLEANUP );
		$primary_count = 0;
		$needs_rebuild = empty( $events );

		foreach ( $events as $event ) {
			$schedule = (string) ( $event['schedule'] ?? '' );
			if ( $schedule === self::CRON_SCHEDULE_PRIMARY ) {
				$primary_count++;
				continue;
			}
			// Legacy or unknown schedules are migrated to plugin-owned schedule.
			$needs_rebuild = true;
		}
		if ( $primary_count !== 1 ) {
			$needs_rebuild = true;
		}

		if ( $needs_rebuild ) {
			wp_clear_scheduled_hook( self::CRON_HOOK_CLEANUP );
			self::schedule_cleanup_event();
		}
	}

	public static function activate_cron() {
		if ( ! has_filter( 'cron_schedules', array( self::class, 'register_cron_schedules' ) ) ) {
			add_filter( 'cron_schedules', array( self::class, 'register_cron_schedules' ), 1 );
		}
		self::ensure_cron_health( true );
	}

	public static function deactivate_cron() {
		wp_clear_scheduled_hook( self::CRON_HOOK_CLEANUP );
		wp_clear_scheduled_hook( 'litecal_bookings_expired' );
		delete_option( self::CRON_HEALTH_CHECK_OPTION );
	}

	public static function cron_hook_cleanup() {
		\LiteCal\Core\Bookings::cleanup_stale_payments( 30 );
	}

	public static function cron_hook_bookings_expired( $ids ) {
		if ( ! is_array( $ids ) ) {
			return;
		}
		foreach ( $ids as $booking_id ) {
			$booking_id = (int) $booking_id;
			if ( $booking_id <= 0 ) {
				continue;
			}
			\LiteCal\Rest\Rest::notify_booking_status( $booking_id, 'payment_expired', true );
		}
	}

	private function init_modules() {
		if ( function_exists( 'litecal_pro_feature_enabled' ) && litecal_pro_feature_enabled( 'calendar_google' ) ) {
			\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::init();
		}
		if ( function_exists( 'litecal_pro_feature_enabled' ) && litecal_pro_feature_enabled( 'video_zoom' ) && class_exists( '\\LiteCal\\Modules\\Video\\Zoom\\ZoomModule' ) ) {
			\LiteCal\Modules\Video\Zoom\ZoomModule::init();
		}
		add_action( self::CRON_HOOK_CLEANUP, array( self::class, 'cron_hook_cleanup' ) );
		add_action( 'litecal_bookings_expired', array( self::class, 'cron_hook_bookings_expired' ) );
		self::ensure_cron_health();
		do_action( 'litecal_register_modules' );
	}
}
