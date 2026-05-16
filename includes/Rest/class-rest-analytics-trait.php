<?php
/**
 * Analytics handlers extracted from Rest.
 *
 * @package LiteCal
 */

namespace LiteCal\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.

trait RestAnalyticsTrait {
	public static function analytics_permission() {
		return self::can_manage_bookings();
	}

	private static function analytics_paid_statuses() {
		return array( 'paid', 'approved', 'completed', 'confirmed' );
	}

	private static function analytics_can_view_email() {
		return current_user_can( 'manage_options' );
	}

	private static function analytics_status_label( $status ) {
		$status = strtolower( (string) $status );
		$map    = array(
			'pending'         => __( 'Pendiente', 'agenda-lite' ),
			'pending_payment' => __( 'Pendiente', 'agenda-lite' ),
			'confirmed'       => __( 'Confirmado', 'agenda-lite' ),
			'cancelled'       => __( 'Cancelado', 'agenda-lite' ),
			'canceled'        => __( 'Cancelado', 'agenda-lite' ),
			'expired'         => __( 'Cancelado', 'agenda-lite' ),
			'rescheduled'     => __( 'Reagendado', 'agenda-lite' ),
			'no_show'         => __( 'No asistió', 'agenda-lite' ),
		);
		return $map[ $status ] ?? ucfirst( $status );
	}

	private static function analytics_payment_status_label( $status ) {
		$status = strtolower( (string) $status );
		$map    = array(
			'paid'      => __( 'Aprobado', 'agenda-lite' ),
			'approved'  => __( 'Aprobado', 'agenda-lite' ),
			'pending'   => __( 'Pendiente', 'agenda-lite' ),
			'unpaid'    => __( 'Pendiente', 'agenda-lite' ),
			'cancelled' => __( 'Cancelado', 'agenda-lite' ),
			'canceled'  => __( 'Cancelado', 'agenda-lite' ),
			'expired'   => __( 'Cancelado', 'agenda-lite' ),
			'failed'    => __( 'Rechazado', 'agenda-lite' ),
			'rejected'  => __( 'Rechazado', 'agenda-lite' ),
		);
		return $map[ $status ] ?? ucfirst( $status );
	}

	private static function analytics_provider_label( $provider ) {
		$provider = strtolower( (string) $provider );
		$map      = array(
			'transfer'    => __( 'Transferencia', 'agenda-lite' ),
			'onsite'      => __( 'Pago presencial', 'agenda-lite' ),
		);
		return $map[ $provider ] ?? ucfirst( $provider );
	}

	private static function analytics_format_money( $amount, $currency ) {
		$amount   = (float) $amount;
		$currency = strtoupper( (string) $currency );
		if ( $currency === '' ) {
			$currency = 'CLP';
		}
		if ( in_array( $currency, array( 'CLP', 'ARS', 'COP', 'MXN', 'PEN' ), true ) ) {
			return '$' . number_format( $amount, 0, ',', '.' ) . ' ' . $currency;
		}
		return number_format( $amount, 2, '.', ',' ) . ' ' . $currency;
	}

	private static function analytics_format_date( $datetime ) {
		$datetime = (string) $datetime;
		if ( $datetime === '' || $datetime === '0000-00-00 00:00:00' ) {
			return '-';
		}
		$ts = strtotime( $datetime );
		if ( ! $ts ) {
			return $datetime;
		}
		return wp_date( 'd M Y', $ts, wp_timezone() );
	}

	private static function analytics_format_time( $datetime ) {
		$datetime = (string) $datetime;
		if ( $datetime === '' || $datetime === '0000-00-00 00:00:00' ) {
			return '-';
		}
		$ts = strtotime( $datetime );
		if ( ! $ts ) {
			return '-';
		}
		$format = self::internal_time_format() === '24h' ? 'H:i' : 'g:ia';
		return wp_date( $format, $ts, wp_timezone() );
	}

	private static function internal_time_format() {
		$settings    = get_option( 'litecal_settings', array() );
		$time_format = (string) ( $settings['time_format'] ?? '12h' );
		return $time_format === '24h' ? '24h' : '12h';
	}

	private static function internal_format_date( $datetime, $human = true ) {
		$datetime = (string) $datetime;
		if ( $datetime === '' || $datetime === '0000-00-00 00:00:00' ) {
			return $datetime;
		}
		$ts = self::wp_datetime_to_ts( $datetime );
		if ( ! $ts ) {
			return $datetime;
		}
		$format = $human ? 'd M Y' : 'Y-m-d';
		return wp_date( $format, $ts, wp_timezone() );
	}

	private static function internal_format_time( $datetime ) {
		$datetime = (string) $datetime;
		if ( $datetime === '' || $datetime === '0000-00-00 00:00:00' ) {
			return '';
		}
		$ts = self::wp_datetime_to_ts( $datetime );
		if ( ! $ts ) {
			return '';
		}
		$format = self::internal_time_format() === '24h' ? 'H:i' : 'g:ia';
		return wp_date( $format, $ts, wp_timezone() );
	}

	private static function internal_format_time_range( $start_datetime, $end_datetime = '' ) {
		$start_label = self::internal_format_time( $start_datetime );
		$end_label   = self::internal_format_time( $end_datetime );
		if ( $start_label === '' ) {
			return '';
		}
		if ( $end_label === '' ) {
			return $start_label;
		}
		return $start_label . ' - ' . $end_label;
	}

	public static function analytics_filters_from_request( $source ) {
		$source    = is_array( $source ) ? $source : array();
		$today     = current_time( 'Y-m-d' );
		$date_from = sanitize_text_field( (string) ( $source['date_from'] ?? $today ) );
		$date_to   = sanitize_text_field( (string) ( $source['date_to'] ?? $today ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_from ) ) {
			$date_from = $today;
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_to ) ) {
			$date_to = $today;
		}
		if ( $date_from > $date_to ) {
			$tmp       = $date_from;
			$date_from = $date_to;
			$date_to   = $tmp;
		}
		$from_dt = \DateTimeImmutable::createFromFormat( 'Y-m-d', $date_from, wp_timezone() );
		$to_dt   = \DateTimeImmutable::createFromFormat( 'Y-m-d', $date_to, wp_timezone() );
		if ( $from_dt instanceof \DateTimeImmutable && $to_dt instanceof \DateTimeImmutable ) {
			$days = (int) $from_dt->diff( $to_dt )->days;
			if ( $days > 366 ) {
				$date_to = $from_dt->modify( '+366 days' )->format( 'Y-m-d' );
			}
		}

		$group_by = sanitize_key( (string) ( $source['group_by'] ?? 'day' ) );
		if ( ! in_array( $group_by, array( 'day', 'week', 'month', 'year' ), true ) ) {
			$group_by = 'day';
		}

		return array(
			'date_from'        => $date_from,
			'date_to'          => $date_to,
			'group_by'         => $group_by,
			'event_id'         => max( 0, (int) ( $source['event_id'] ?? 0 ) ),
			'employee_id'      => max( 0, (int) ( $source['employee_id'] ?? 0 ) ),
			'booking_status'   => sanitize_key( (string) ( $source['booking_status'] ?? '' ) ),
			'payment_status'   => sanitize_key( (string) ( $source['payment_status'] ?? '' ) ),
			'payment_provider' => sanitize_key( (string) ( $source['payment_provider'] ?? '' ) ),
		);
	}

	private static function analytics_payment_datetime_expr() {
		return "NULLIF(b.payment_received_at, '0000-00-00 00:00:00')";
	}

	private static function analytics_bucket_expression( $group_by, $datetime_expr ) {
		$group_by      = (string) $group_by;
		$datetime_expr = (string) $datetime_expr;
		if ( $group_by === 'week' ) {
			return "DATE_SUB(DATE({$datetime_expr}), INTERVAL WEEKDAY({$datetime_expr}) DAY)";
		}
		if ( $group_by === 'month' ) {
			return "DATE_FORMAT({$datetime_expr}, '%Y-%m-01')";
		}
		if ( $group_by === 'year' ) {
			return "YEAR({$datetime_expr})";
		}
		return "DATE({$datetime_expr})";
	}

	private static function analytics_build_where( array $filters, array &$params, $scope = 'all', $datetime_expr = 'b.start_datetime' ) {
		$where   = array();
		$where[] = "b.status <> 'deleted'";
		if ( $scope === 'payments' ) {
			$where[] = "{$datetime_expr} IS NOT NULL";
		}
		$where[]  = "{$datetime_expr} >= %s";
		$params[] = $filters['date_from'] . ' 00:00:00';
		$where[]  = "{$datetime_expr} <= %s";
		$params[] = $filters['date_to'] . ' 23:59:59';
		if ( ! empty( $filters['event_id'] ) ) {
			$where[]  = 'b.event_id = %d';
			$params[] = (int) $filters['event_id'];
		}
		if ( ! empty( $filters['employee_id'] ) ) {
			$where[]  = 'b.employee_id = %d';
			$params[] = (int) $filters['employee_id'];
		}
		if ( $scope !== 'payments' && ! empty( $filters['booking_status'] ) ) {
			if ( $filters['booking_status'] === 'cancelled' ) {
				$where[] = "(b.status = 'cancelled' OR b.status = 'canceled' OR b.status = 'expired')";
			} else {
				$where[]  = 'b.status = %s';
				$params[] = $filters['booking_status'];
			}
		}
		if ( $scope !== 'bookings' && ! empty( $filters['payment_status'] ) ) {
			if ( $filters['payment_status'] === 'cancelled' ) {
				$where[] = "(b.payment_status = 'cancelled' OR b.payment_status = 'canceled' OR b.payment_status = 'expired')";
			} else {
				$where[]  = 'b.payment_status = %s';
				$params[] = $filters['payment_status'];
			}
		}
		if ( $scope !== 'bookings' && ! empty( $filters['payment_provider'] ) ) {
			$where[]  = 'b.payment_provider = %s';
			$params[] = $filters['payment_provider'];
		}
		return implode( ' AND ', $where );
	}

	private static function analytics_site_currency() {
		$settings = get_option( 'litecal_settings', array() );
		$currency = strtoupper( (string) ( $settings['currency'] ?? 'CLP' ) );
		return $currency !== '' ? $currency : 'CLP';
	}

	private static function analytics_currency_decimals( $currency ) {
		$currency = strtoupper( (string) $currency );
		return in_array( $currency, array( 'CLP', 'ARS', 'COP', 'MXN', 'PEN' ), true ) ? 0 : 2;
	}

	private static function analytics_amount_to_site_currency( $amount, $payment_currency, $payment_provider, $settings = null ) {
		$amount = (float) $amount;
		if ( $amount <= 0 ) {
			return 0.0;
		}
		if ( ! is_array( $settings ) ) {
			$settings = get_option( 'litecal_settings', array() );
		}

		$site_currency = strtoupper( (string) ( $settings['currency'] ?? 'CLP' ) );
		if ( $site_currency === '' ) {
			$site_currency = 'CLP';
		}
		$provider         = sanitize_key( (string) $payment_provider );
		$payment_currency = strtoupper( (string) $payment_currency );
		if ( $payment_currency === '' ) {
			return round( $amount, self::analytics_currency_decimals( $site_currency ) );
		}

		if ( $payment_currency === $site_currency ) {
			return round( $amount, self::analytics_currency_decimals( $site_currency ) );
		}

		if ( $provider !== '' ) {
			$provider_currency  = \LiteCal\Admin\Admin::provider_base_currency( $provider );
				$provider_rates = \LiteCal\Admin\Admin::secondary_currency_provider_rates( $settings );
			$provider_rate      = (float) ( $provider_rates[ $provider ] ?? 0 );

			if ( $provider_rate > 0 && $provider_currency === $payment_currency && $provider_currency !== $site_currency ) {
				if ( $site_currency === 'CLP' && $provider_currency === 'USD' ) {
					return round( $amount * $provider_rate, self::analytics_currency_decimals( $site_currency ) );
				}
				if ( $site_currency === 'USD' && $provider_currency === 'CLP' ) {
					return round( $amount / $provider_rate, self::analytics_currency_decimals( $site_currency ) );
				}
			}
		}

		$rates = \LiteCal\Admin\Admin::secondary_currency_rates( $settings );
		$rate  = (float) ( $rates[ $payment_currency ] ?? 0 );
		if ( $rate > 0 ) {
			return round( $amount * $rate, self::analytics_currency_decimals( $site_currency ) );
		}

		return round( $amount, self::analytics_currency_decimals( $site_currency ) );
	}

	public static function analytics_fetch_rows( array $filters, $page = 1, $limit = 25, $sort_by = 'start_datetime', $sort_dir = 'desc', $search = '', $for_export = false ) {
		global $wpdb;
		$table           = $wpdb->prefix . 'litecal_bookings';
		$events_table    = $wpdb->prefix . 'litecal_events';
		$employees_table = $wpdb->prefix . 'litecal_employees';

		$page     = max( 1, (int) $page );
		$limit    = max( 1, min( 100, (int) $limit ) );
		$offset   = ( $page - 1 ) * $limit;
		$search   = sanitize_text_field( (string) $search );
		$sort_dir = strtolower( (string) $sort_dir ) === 'asc' ? 'ASC' : 'DESC';
		$sort_map = array(
			'id'               => 'b.id',
			'start_datetime'   => 'b.start_datetime',
			'event_title'      => 'e.title',
			'employee_name'    => 'em.name',
			'status'           => 'b.status',
			'payment_status'   => 'b.payment_status',
			'payment_provider' => 'b.payment_provider',
			'amount'           => 'b.payment_amount',
			'client_name'      => 'b.name',
		);
		$order_by = $sort_map[ $sort_by ] ?? 'b.start_datetime';

		$params = array();
		$where  = self::analytics_build_where( $filters, $params, 'all', 'b.start_datetime' );
		if ( $search !== '' ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where   .= ' AND (b.name LIKE %s OR b.email LIKE %s OR e.title LIKE %s OR b.payment_reference LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are built from $wpdb->prefix and WHERE/ORDER parts are whitelisted in this method.
		$count_sql = "SELECT COUNT(*)
	            FROM {$table} b
	            LEFT JOIN {$events_table} e ON e.id = b.event_id
	            LEFT JOIN {$employees_table} em ON em.id = b.employee_id
	            WHERE {$where}";
		$total     = $params ? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : (int) $wpdb->get_var( $count_sql );

		$select_sql = "SELECT
                b.id,
                b.start_datetime,
                b.status,
                b.payment_status,
                b.payment_provider,
                b.payment_amount,
                b.payment_currency,
                b.name as client_name,
                b.email as client_email,
                b.payment_reference,
                e.title as event_title,
                em.name as employee_name
            FROM {$table} b
            LEFT JOIN {$events_table} e ON e.id = b.event_id
            LEFT JOIN {$employees_table} em ON em.id = b.employee_id
            WHERE {$where}
            ORDER BY {$order_by} {$sort_dir}, b.id DESC";
		if ( ! $for_export ) {
			$select_sql  .= ' LIMIT %d OFFSET %d';
			$query_params = array_merge( $params, array( $limit, $offset ) );
			$rows         = $wpdb->get_results( $wpdb->prepare( $select_sql, $query_params ), ARRAY_A );
		} else {
			$rows = $params ? $wpdb->get_results( $wpdb->prepare( $select_sql, $params ), ARRAY_A ) : $wpdb->get_results( $select_sql, ARRAY_A );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array( $rows, $total );
	}

	public static function analytics_summary( $request ) {
		global $wpdb;
		$filters       = self::analytics_filters_from_request( $request->get_params() );
		$force_refresh = (int) $request->get_param( 'no_cache' ) === 1;
		$cache_key     = 'litecal_analytics_summary_' . md5( wp_json_encode( $filters ) );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return self::rest_response( 'analytics_summary', 'Resumen obtenido.', 'ok', $cached );
			}
		}

		$table = $wpdb->prefix . 'litecal_bookings';

		$booking_params = array();
		$bookings_where = self::analytics_build_where( $filters, $booking_params, 'bookings', 'b.start_datetime' );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are built from $wpdb->prefix and SQL fragments are controlled.
		$bookings_sql = "SELECT
	            COUNT(*) as total_bookings,
	            SUM(CASE WHEN b.status = 'confirmed' THEN 1 ELSE 0 END) as confirmed_bookings,
	            SUM(CASE WHEN b.status IN ('pending','pending_payment') THEN 1 ELSE 0 END) as pending_bookings,
            SUM(CASE WHEN b.status IN ('cancelled','canceled','expired') THEN 1 ELSE 0 END) as cancelled_bookings,
            SUM(CASE WHEN b.status = 'rescheduled' THEN 1 ELSE 0 END) as rescheduled_bookings
            FROM {$table} b
            WHERE {$bookings_where}";
		$booking_row  = $booking_params ? $wpdb->get_row( $wpdb->prepare( $bookings_sql, $booking_params ), ARRAY_A ) : $wpdb->get_row( $bookings_sql, ARRAY_A );

		$trash_where  = array( "b.status = 'deleted'" );
		$trash_params = array();
		if ( ! empty( $filters['event_id'] ) ) {
			$trash_where[]  = 'b.event_id = %d';
			$trash_params[] = (int) $filters['event_id'];
		}
		if ( ! empty( $filters['employee_id'] ) ) {
			$trash_where[]  = 'b.employee_id = %d';
			$trash_params[] = (int) $filters['employee_id'];
		}
		$trash_sql = "SELECT COUNT(*) FROM {$table} b WHERE " . implode( ' AND ', $trash_where );
		$trashed   = $trash_params ? (int) $wpdb->get_var( $wpdb->prepare( $trash_sql, $trash_params ) ) : (int) $wpdb->get_var( $trash_sql );

		$payment_dt_expr = self::analytics_payment_datetime_expr();
		$payment_params  = array();
		$payments_where  = self::analytics_build_where( $filters, $payment_params, 'payments', $payment_dt_expr );
		$paid_in         = "'" . implode( "','", array_map( 'esc_sql', self::analytics_paid_statuses() ) ) . "'";
		$paid_expr       = "(COALESCE(b.payment_voided, 0) = 0 AND b.payment_status IN ({$paid_in}))";
		$payments_sql    = "SELECT
            b.payment_amount,
            b.payment_currency,
	            b.payment_provider
	            FROM {$table} b
	            WHERE {$payments_where}
	              AND {$paid_expr}";
		$payment_rows    = $payment_params ? $wpdb->get_results( $wpdb->prepare( $payments_sql, $payment_params ), ARRAY_A ) : $wpdb->get_results( $payments_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$total         = (int) ( $booking_row['total_bookings'] ?? 0 );
		$paid_count    = 0;
		$revenue       = 0.0;
		$settings      = get_option( 'litecal_settings', array() );
		$site_currency = self::analytics_site_currency();
		$site_decimals = self::analytics_currency_decimals( $site_currency );
		foreach ( (array) $payment_rows as $payment_row ) {
			$amount = (float) ( $payment_row['payment_amount'] ?? 0 );
			if ( $amount <= 0 ) {
				continue;
			}
			++$paid_count;
			$revenue += self::analytics_amount_to_site_currency(
				$amount,
				(string) ( $payment_row['payment_currency'] ?? '' ),
				(string) ( $payment_row['payment_provider'] ?? '' ),
				$settings
			);
		}
		$revenue    = round( $revenue, $site_decimals );
		$ticket_avg = $paid_count > 0 ? $revenue / $paid_count : 0;
		$ticket_avg = round( $ticket_avg, $site_decimals );
		$data       = array(
			'filters' => $filters,
			'kpis'    => array(
				'total'            => $total,
				'confirmed'        => (int) ( $booking_row['confirmed_bookings'] ?? 0 ),
				'pending'          => (int) ( $booking_row['pending_bookings'] ?? 0 ),
				'cancelled'        => (int) ( $booking_row['cancelled_bookings'] ?? 0 ),
				'rescheduled'      => (int) ( $booking_row['rescheduled_bookings'] ?? 0 ),
				'trashed'          => $trashed,
				'revenue'          => $revenue,
				'ticket_avg'       => $ticket_avg,
				'revenue_currency' => $site_currency,
			),
		);
		set_transient( $cache_key, $data, 30 );
		return self::rest_response( 'analytics_summary', 'Resumen obtenido.', 'ok', $data );
	}

	public static function analytics_timeseries( $request ) {
		global $wpdb;
		$filters       = self::analytics_filters_from_request( $request->get_params() );
		$force_refresh = (int) $request->get_param( 'no_cache' ) === 1;
		$cache_key     = 'litecal_analytics_timeseries_' . md5( wp_json_encode( $filters ) );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return self::rest_response( 'analytics_timeseries', 'Series obtenidas.', 'ok', $cached );
			}
		}

		$table                = $wpdb->prefix . 'litecal_bookings';
		$group_by             = $filters['group_by'];
		$bucket_expr_bookings = self::analytics_bucket_expression( $group_by, 'b.start_datetime' );
		$payment_dt_expr      = self::analytics_payment_datetime_expr();
		$bucket_expr_revenue  = self::analytics_bucket_expression( $group_by, $payment_dt_expr );
		$paid_in              = "'" . implode( "','", array_map( 'esc_sql', self::analytics_paid_statuses() ) ) . "'";
		$paid_expr            = "(COALESCE(b.payment_voided, 0) = 0 AND b.payment_status IN ({$paid_in}))";

		$bookings_params = array();
		$bookings_where  = self::analytics_build_where( $filters, $bookings_params, 'bookings', 'b.start_datetime' );
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names are built from $wpdb->prefix and SQL fragments are controlled.
		$bookings_sql = "SELECT
	            {$bucket_expr_bookings} as bucket,
	            COUNT(*) as bookings_count,
	            SUM(CASE WHEN b.status = 'confirmed' THEN 1 ELSE 0 END) as confirmed_count,
            SUM(CASE WHEN b.status IN ('pending','pending_payment') THEN 1 ELSE 0 END) as pending_count,
            SUM(CASE WHEN b.status IN ('cancelled','canceled','expired') THEN 1 ELSE 0 END) as cancelled_count,
            SUM(CASE WHEN b.status = 'rescheduled' THEN 1 ELSE 0 END) as rescheduled_count
            FROM {$table} b
            WHERE {$bookings_where}
            GROUP BY bucket
            ORDER BY bucket ASC";
		$booking_rows = $bookings_params ? $wpdb->get_results( $wpdb->prepare( $bookings_sql, $bookings_params ), ARRAY_A ) : $wpdb->get_results( $bookings_sql, ARRAY_A );

		$payments_params = array();
		$payments_where  = self::analytics_build_where( $filters, $payments_params, 'payments', $payment_dt_expr );
		$payments_sql    = "SELECT
            {$bucket_expr_revenue} as bucket,
            b.payment_currency,
            b.payment_provider,
            SUM(b.payment_amount) as revenue
            FROM {$table} b
	            WHERE {$payments_where}
	              AND {$paid_expr}
	            GROUP BY bucket, b.payment_currency, b.payment_provider
	            ORDER BY bucket ASC";
		$payment_rows    = $payments_params ? $wpdb->get_results( $wpdb->prepare( $payments_sql, $payments_params ), ARRAY_A ) : $wpdb->get_results( $payments_sql, ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$tz                 = wp_timezone();
		$labels             = array();
		$labels_revenue     = array();
		$bookings_series    = array();
		$confirmed_series   = array();
		$pending_series     = array();
		$cancelled_series   = array();
		$rescheduled_series = array();
		$revenue_series     = array();
		$bookings_points    = array();
		$revenue_points     = array();
		foreach ( (array) $booking_rows as $row ) {
			$bucket = (string) ( $row['bucket'] ?? '' );
			if ( $bucket === '' ) {
				continue;
			}
			$label = '';
			if ( $group_by === 'year' ) {
				$label = preg_replace( '/[^0-9]/', '', $bucket );
				if ( $label === '' ) {
					continue;
				}
			} else {
				$bucket_dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( $bucket, 0, 10 ), $tz );
				if ( ! $bucket_dt instanceof \DateTimeImmutable ) {
					continue;
				}
				$bucket_ts = $bucket_dt->getTimestamp();
				$label     = wp_date( 'd M', $bucket_ts, $tz );
				if ( $group_by === 'week' ) {
					/* translators: %s: week label date. */
					$label = sprintf( __( 'Sem %s', 'agenda-lite' ), wp_date( 'd M', $bucket_ts, $tz ) );
				} elseif ( $group_by === 'month' ) {
					$label = wp_date( 'M Y', $bucket_ts, $tz );
				}
			}
			$labels[]             = $label;
			$bookings_series[]    = (int) ( $row['bookings_count'] ?? 0 );
			$confirmed_series[]   = (int) ( $row['confirmed_count'] ?? 0 );
			$pending_series[]     = (int) ( $row['pending_count'] ?? 0 );
			$cancelled_series[]   = (int) ( $row['cancelled_count'] ?? 0 );
			$rescheduled_series[] = (int) ( $row['rescheduled_count'] ?? 0 );
			$bookings_points[]    = array(
				'bucket' => $bucket,
				'label'  => $label,
				'value'  => (int) ( $row['bookings_count'] ?? 0 ),
			);
		}

		$settings      = get_option( 'litecal_settings', array() );
		$site_currency = self::analytics_site_currency();
		$site_decimals = self::analytics_currency_decimals( $site_currency );
		$revenue_map   = array();
		foreach ( (array) $payment_rows as $row ) {
			$bucket = (string) ( $row['bucket'] ?? '' );
			if ( $bucket === '' ) {
				continue;
			}
			$amount = self::analytics_amount_to_site_currency(
				(float) ( $row['revenue'] ?? 0 ),
				(string) ( $row['payment_currency'] ?? '' ),
				(string) ( $row['payment_provider'] ?? '' ),
				$settings
			);
			if ( ! isset( $revenue_map[ $bucket ] ) ) {
				$revenue_map[ $bucket ] = 0.0;
			}
			$revenue_map[ $bucket ] += $amount;
		}
		if ( ! empty( $revenue_map ) ) {
			ksort( $revenue_map );
			foreach ( $revenue_map as $bucket => $amount ) {
				$label = '';
				if ( $group_by === 'year' ) {
					$label = preg_replace( '/[^0-9]/', '', (string) $bucket );
					if ( $label === '' ) {
						continue;
					}
				} else {
					$bucket_dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', substr( (string) $bucket, 0, 10 ), $tz );
					if ( ! $bucket_dt instanceof \DateTimeImmutable ) {
						continue;
					}
					$bucket_ts = $bucket_dt->getTimestamp();
					$label     = wp_date( 'd M', $bucket_ts, $tz );
					if ( $group_by === 'week' ) {
						/* translators: %s: week label date. */
						$label = sprintf( __( 'Sem %s', 'agenda-lite' ), wp_date( 'd M', $bucket_ts, $tz ) );
					} elseif ( $group_by === 'month' ) {
						$label = wp_date( 'M Y', $bucket_ts, $tz );
					}
				}
				$labels_revenue[] = $label;
				$amount_rounded   = round( (float) $amount, $site_decimals );
				$revenue_series[] = $amount_rounded;
				$revenue_points[] = array(
					'bucket' => (string) $bucket,
					'label'  => $label,
					'value'  => $amount_rounded,
				);
			}
		}
		$data = array(
			'filters'        => $filters,
			'labels'         => $labels,
			'labels_revenue' => $labels_revenue,
			'series'         => array(
				'bookings'    => $bookings_series,
				'confirmed'   => $confirmed_series,
				'pending'     => $pending_series,
				'cancelled'   => $cancelled_series,
				'rescheduled' => $rescheduled_series,
				'revenue'     => $revenue_series,
			),
			'points'         => array(
				'bookings' => $bookings_points,
				'revenue'  => $revenue_points,
			),
			'meta'           => array(
				'group_by' => $group_by,
				'currency' => $site_currency,
			),
		);
		set_transient( $cache_key, $data, 30 );
		return self::rest_response( 'analytics_timeseries', 'Series obtenidas.', 'ok', $data );
	}

	public static function analytics_bookings( $request ) {
		$params  = $request->get_params();
		$filters = self::analytics_filters_from_request( $params );
		$page    = max( 1, (int) ( $params['page'] ?? 1 ) );
		$limit   = (int) ( $params['limit'] ?? 25 );
		if ( ! in_array( $limit, array( 10, 25, 50, 100 ), true ) ) {
			$limit = 25;
		}
		$sort_by   = sanitize_key( (string) ( $params['sortBy'] ?? 'start_datetime' ) );
		$sort_dir  = strtolower( sanitize_text_field( (string) ( $params['sortDir'] ?? 'desc' ) ) );
		$search    = sanitize_text_field( (string) ( $params['search'] ?? '' ) );
		$cache_key = 'litecal_analytics_bookings_' . md5(
			wp_json_encode(
				array(
					'filters'  => $filters,
					'page'     => $page,
					'limit'    => $limit,
					'sort_by'  => $sort_by,
					'sort_dir' => $sort_dir,
					'search'   => $search,
					'email'    => self::analytics_can_view_email() ? 1 : 0,
				)
			)
		);
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return self::rest_response( 'analytics_bookings', 'Detalle obtenido.', 'ok', $cached );
		}

		[$rows, $total] = self::analytics_fetch_rows( $filters, $page, $limit, $sort_by, $sort_dir, $search, false );
		$can_view_email = self::analytics_can_view_email();
		$data_rows      = array();
		foreach ( (array) $rows as $row ) {
			$status_label   = self::analytics_status_label( $row['status'] ?? '' );
			$payment_label  = self::analytics_payment_status_label( $row['payment_status'] ?? '' );
			$provider_label = '';
			if ( ! empty( $row['payment_provider'] ) ) {
				$provider_label = self::analytics_provider_label( $row['payment_provider'] );
			} else {
				$provider_label = __( 'Sin pago', 'agenda-lite' );
			}
			$client = (string) ( $row['client_name'] ?? '' );
			if ( $can_view_email && ! empty( $row['client_email'] ) ) {
				$client .= ' · ' . (string) $row['client_email'];
			}
			$data_rows[] = array(
				'id'       => (int) ( $row['id'] ?? 0 ),
				'date'     => self::analytics_format_date( $row['start_datetime'] ?? '' ),
				'time'     => self::analytics_format_time( $row['start_datetime'] ?? '' ),
				'event'    => (string) ( $row['event_title'] ?? '-' ),
				'employee' => (string) ( $row['employee_name'] ?? '-' ),
				'status'   => $status_label,
				'payment'  => $payment_label,
				'provider' => $provider_label,
				'amount'   => self::analytics_format_money( (float) ( $row['payment_amount'] ?? 0 ), (string) ( $row['payment_currency'] ?? 'CLP' ) ),
				'client'   => $client,
				'view_url' => add_query_arg(
					array(
						'page'          => 'litecal-dashboard',
						'booking_id'    => (int) ( $row['id'] ?? 0 ),
						'calendar_date' => substr( (string) ( $row['start_datetime'] ?? '' ), 0, 10 ),
					),
					admin_url( 'admin.php' )
				),
			);
		}
		$payload = array(
			'rows'           => $data_rows,
			'total'          => (int) $total,
			'page'           => (int) $page,
			'limit'          => (int) $limit,
			'can_view_email' => $can_view_email ? 1 : 0,
		);
		set_transient( $cache_key, $payload, 60 );
		return self::rest_response( 'analytics_bookings', 'Detalle obtenido.', 'ok', $payload );
	}
}
