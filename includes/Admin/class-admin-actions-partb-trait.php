<?php
/**
 * Booking/client export/grid actions (part B) extracted from Admin.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	\texit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads request vars for admin UI state and list filters.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.

use LiteCal\Core\Events;
use LiteCal\Core\Employees;
use LiteCal\Core\Bookings;
use LiteCal\Core\Clients;
use LiteCal\Core\Helpers;
use LiteCal\Rest\Rest;

trait AdminActionsPartBTrait {
	public static function export_bookings() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_export_bookings' );
		$scope_employee_id = self::current_user_employee_id();
		$include_deleted   = ! empty( $_POST['include_deleted'] );
		$status_filter     = $include_deleted ? 'deleted' : '';
		[$bookings]        = Bookings::search( '', 1, 50000, false, $status_filter, 'status', $include_deleted, 'created_at', 'desc', $scope_employee_id );
		ExportService::export_bookings(
			(array) $bookings,
			static function ( $event_id ) {
				return Events::get( $event_id );
			},
			static function ( $provider ) {
				return self::payment_provider_meta( $provider );
			},
			static function ( $status, $type ) {
				return self::status_label( $status, $type );
			},
			static function ( $value ) {
				return self::csv_safe( $value );
			}
		);
	}

	public static function export_clients() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_export_clients' );
		$scope_employee_id = self::current_user_employee_id();
		$view              = sanitize_key( (string) ( $_POST['view'] ?? 'active' ) );
		$view              = $view === 'trash' ? 'trash' : 'active';
		$status_filter     = sanitize_key( (string) ( $_POST['status'] ?? '' ) );
		if ( ! in_array( $status_filter, array( '', 'blocked_any', 'blocked_preventive', 'blocked_manual' ), true ) ) {
			$status_filter = '';
		}
		$whitelist = array();
		if ( $view !== 'trash' && $status_filter !== '' ) {
			$whitelist = self::customer_email_keys_by_abuse_filter( $status_filter, $scope_employee_id );
		}
		if ( $view !== 'trash' && $status_filter !== '' && empty( $whitelist ) ) {
			$customers = array();
		} else {
			[$customers] = Bookings::customer_search( '', 1, 50000, $view, 'last_booking_at', 'desc', $scope_employee_id, $whitelist );
		}
		ExportService::export_clients(
			(array) $customers,
			static function ( $customer ) {
				return self::customer_name_parts_from_booking( $customer );
			},
			static function ( $email_key, $include_history ) {
				return self::customer_abuse_status_meta( $email_key, $include_history );
			},
			static function ( $value ) {
				return self::csv_safe( $value );
			}
		);
	}

	public static function export_payments() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_export_payments' );
		[$bookings] = Bookings::search( '', 1, 50000, true, '', 'payment_status', false );
		ExportService::export_payments(
			(array) $bookings,
			static function ( $event_id ) {
				return Events::get( $event_id );
			},
			static function ( $provider ) {
				return self::payment_provider_meta( $provider );
			},
			static function ( $status, $type ) {
				return self::status_label( $status, $type );
			},
			static function ( $value ) {
				return self::csv_safe( $value );
			}
		);
	}

	public static function export_analytics() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_export_analytics' );
		$filter_keys   = array( 'date_from', 'date_to', 'group_by', 'event_id', 'employee_id', 'booking_status', 'payment_status', 'payment_provider' );
		$filter_source = array();
		foreach ( $filter_keys as $filter_key ) {
			if ( array_key_exists( $filter_key, $_POST ) ) {
				$filter_source[ $filter_key ] = wp_unslash( $_POST[ $filter_key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Rest::analytics_filters_from_request() sanitizes and validates per field.
			}
		}
		$filters        = Rest::analytics_filters_from_request( $filter_source );
		$search         = sanitize_text_field( (string) wp_unslash( $_POST['search'] ?? '' ) );
		$sort_by        = sanitize_key( (string) ( $_POST['sortBy'] ?? 'start_datetime' ) );
		$sort_dir       = strtolower( sanitize_text_field( (string) wp_unslash( $_POST['sortDir'] ?? 'desc' ) ) );
		$can_view_email = current_user_can( 'manage_options' );
		[$rows]         = Rest::analytics_fetch_rows( $filters, 1, 100, $sort_by, $sort_dir, $search, true );
		ExportService::export_analytics(
			(array) $rows,
			$can_view_email,
			static function ( $datetime ) {
				return self::format_time_short( $datetime );
			},
			static function ( $provider ) {
				return self::payment_provider_meta( $provider );
			},
			static function ( $value ) {
				return self::csv_safe( $value );
			}
		);
	}

	public static function delete_bookings() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'No tienes permisos para eliminar reservas.', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_delete_bookings' );
		$ids = wp_unslash( $_POST['ids'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized below with intval.
		if ( is_string( $ids ) ) {
			$ids = array_filter( explode( ',', $ids ) );
		} elseif ( ! is_array( $ids ) ) {
			$ids = array( $ids );
		}
		$ids = self::filter_owned_booking_ids( (array) $ids );
		if ( ! $ids ) {
			self::flash_notice( esc_html__( 'No tienes permisos para eliminar esas reservas.', 'agenda-lite' ), 'error' );
			$redirect      = sanitize_text_field( wp_unslash( $_POST['redirect'] ?? 'bookings' ) );
			$redirect_view = sanitize_key( (string) ( $_POST['redirect_view'] ?? '' ) );
			$url           = Helpers::admin_url( $redirect );
			if ( $redirect === 'bookings' && $redirect_view === 'trash' ) {
				$url = add_query_arg( array( 'view' => 'trash' ), $url );
			}
			wp_safe_redirect( $url );
			exit;
		}
		foreach ( $ids as $id ) {
			$booking = Bookings::get( (int) $id );
			if ( ! $booking || (string) ( $booking->status ?? '' ) === 'deleted' ) {
				continue;
			}
			$snapshot                      = Bookings::decode_snapshot( $booking );
			$snapshot['booking']['status'] = 'deleted';
			Bookings::update_snapshot(
				(int) $id,
				$snapshot,
				array(
					'at'      => current_time( 'mysql' ),
					'by'      => get_current_user_id(),
					'changes' => array(
						'status' => array(
							'from' => (string) ( $booking->status ?? '' ),
							'to'   => 'deleted',
						),
					),
				)
			);
		}
		Bookings::delete_ids( $ids );
		$ids = array_filter( array_map( 'intval', (array) $ids ) );
		foreach ( $ids as $id ) {
			\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking( $id, 'deleted' );
		}
		$redirect      = sanitize_text_field( wp_unslash( $_POST['redirect'] ?? 'bookings' ) );
		$redirect_view = sanitize_key( (string) ( $_POST['redirect_view'] ?? '' ) );
		$url           = Helpers::admin_url( $redirect );
		if ( $redirect === 'bookings' && $redirect_view === 'trash' ) {
			$url = add_query_arg( array( 'view' => 'trash' ), $url );
		}
		self::flash_notice( esc_html__( 'Reserva movida a papelera.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( $url );
		exit;
	}

	public static function delete_payments() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_delete_payments' );
		$ids = wp_unslash( $_POST['ids'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized below with intval.
		if ( is_string( $ids ) ) {
			$ids = array_filter( explode( ',', $ids ) );
		} elseif ( ! is_array( $ids ) ) {
			$ids = array( $ids );
		}
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( $ids ) {
			self::void_payments( $ids );
		}
		$redirect = sanitize_text_field( wp_unslash( $_POST['redirect'] ?? 'payments' ) );
		wp_safe_redirect( Helpers::admin_url( $redirect ) );
		exit;
	}

	private static function void_payments( array $ids ) {
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return;
		}
		foreach ( $ids as $id ) {
			Bookings::update_payment(
				$id,
				array(
					'payment_status'    => 'unpaid',
					'payment_provider'  => null,
					'payment_reference' => null,
					'payment_amount'    => 0,
					'payment_currency'  => 'CLP',
					'payment_error'     => null,
					'payment_voided'    => 1,
				)
			);
		}
	}

	private static function restore_status_for_booking( $booking ) {
		$history = array();
		if ( is_object( $booking ) && ! empty( $booking->snapshot_history ) ) {
			$decoded = Bookings::decode_snapshot_history( $booking );
			if ( is_array( $decoded ) ) {
				$history = array_reverse( $decoded );
			}
		}
		foreach ( $history as $entry ) {
			$changes       = is_array( $entry['changes'] ?? null ) ? $entry['changes'] : array();
			$status_change = is_array( $changes['status'] ?? null ) ? $changes['status'] : array();
			$from          = sanitize_key( (string) ( $status_change['from'] ?? '' ) );
			$to            = sanitize_key( (string) ( $status_change['to'] ?? '' ) );
			if ( $to === 'deleted' && $from !== '' && $from !== 'deleted' ) {
				return $from;
			}
		}

		$payment_status = sanitize_key( (string) ( $booking->payment_status ?? '' ) );
		if ( in_array( $payment_status, array( 'paid', 'approved', 'completed', 'confirmed' ), true ) ) {
			return 'confirmed';
		}
		return 'pending';
	}

	private static function booking_has_restore_conflict( $booking ) {
		if ( ! is_object( $booking ) ) {
			return false;
		}
		$booking_id  = (int) ( $booking->id ?? 0 );
		$event_id    = (int) ( $booking->event_id ?? 0 );
		$employee_id = (int) ( $booking->employee_id ?? 0 );
		$start       = sanitize_text_field( (string) ( $booking->start_datetime ?? '' ) );
		$end         = sanitize_text_field( (string) ( $booking->end_datetime ?? '' ) );
		if ( $booking_id <= 0 || $event_id <= 0 || $start === '' || $end === '' ) {
			return false;
		}
		return Bookings::has_reschedule_overlap( $employee_id, $event_id, $start, $end, $booking_id );
	}

	private static function calendar_booking_payload( $booking, $allow_payment_details = true ) {
		$status_label         = self::status_label( $booking->status, 'booking' );
		$has_payment_context  = ! empty( $allow_payment_details ) && self::booking_has_payment_context( $booking );
		$payment_status_raw   = $has_payment_context ? ( $booking->payment_status ?: 'unpaid' ) : '';
		$payment_status_label = $has_payment_context ? self::status_label( $payment_status_raw, 'payment' ) : '';
		$snapshot             = Bookings::decode_snapshot( $booking );
		$event_title          = $snapshot['event']['title'] ?? ( $booking->event_title ?: '-' );
		$customer_deleted     = self::is_customer_removed_email_key( $booking->email ?? '' );
		return array(
			'id'                     => (int) $booking->id,
			'event_id'               => (int) $booking->event_id,
			'event'                  => $event_title,
			'name'                   => $booking->name,
			'email'                  => $booking->email,
			'phone'                  => $booking->phone,
			'company'                => $booking->company,
			'message'                => $booking->message,
			'employee_id'            => $booking->employee_id,
			'start'                  => $booking->start_datetime,
			'end'                    => $booking->end_datetime,
			'status'                 => $booking->status,
			'status_label'           => $status_label,
			'attendance_status'      => sanitize_key( (string) ( $booking->attendance_status ?? 'unrecorded' ) ),
			'payment_status'         => $payment_status_raw,
			'payment_status_label'   => $payment_status_label,
			'payment_provider'       => $has_payment_context ? (string) ( $booking->payment_provider ?? '' ) : '',
			'payment_amount'         => $has_payment_context ? (float) ( $booking->payment_amount ?? 0 ) : 0,
			'payment_currency'       => $has_payment_context ? (string) ( $booking->payment_currency ?? '' ) : '',
			'payment_error'          => $has_payment_context ? (string) ( $booking->payment_error ?? '' ) : '',
			'calendar_meet_link'     => $booking->calendar_meet_link ?? '',
			'modality'               => sanitize_key( (string) ( $snapshot['booking']['modality'] ?? '' ) ),
			'payment_reference'      => $has_payment_context ? (string) ( $booking->payment_reference ?? '' ) : '',
			'can_view_payment'       => $allow_payment_details ? 1 : 0,
			'custom_fields'          => $booking->custom_fields ? json_decode( $booking->custom_fields, true ) : array(),
			'customer_deleted'       => $customer_deleted ? 1 : 0,
			'customer_deleted_label' => $customer_deleted ? __( 'Cliente eliminado', 'agenda-lite' ) : '',
			'snapshot'               => $snapshot,
		);
	}

	public static function ajax_calendar_bookings() {
		if ( ! self::can_access_staff_panel() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		check_ajax_referer( 'litecal_calendar_bookings', 'nonce' );
		$start_date        = sanitize_text_field( (string) self::request_param( 'start', '', 'any' ) );
		$end_date          = sanitize_text_field( (string) self::request_param( 'end', '', 'any' ) );
		$scope_employee_id = self::current_user_employee_id();
		if ( ! self::can_manage() && self::is_booking_manager_user() && $scope_employee_id <= 0 ) {
			wp_send_json_success( array( 'bookings' => array() ) );
		}
		$employee_id = $scope_employee_id > 0 ? $scope_employee_id : absint( self::request_param( 'employee_id', 0, 'any' ) );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start_date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $end_date ) ) {
			wp_send_json_error( array( 'message' => __( 'Rango inválido.', 'agenda-lite' ) ), 400 );
		}
		$rows                  = Bookings::in_range( $start_date . ' 00:00:00', $end_date . ' 00:00:00', false, $employee_id );
		$payload               = array();
		$allow_payment_details = ! ( ! self::can_manage() && self::is_booking_manager_user() );
		foreach ( $rows as $booking ) {
			if ( $employee_id > 0 && (int) ( $booking->employee_id ?? 0 ) !== $employee_id ) {
				continue;
			}
			$payload[] = self::calendar_booking_payload( $booking, $allow_payment_details );
		}
		wp_send_json_success( array( 'bookings' => $payload ) );
	}

	private static function verify_ajax_nonce_request( $action ) {
		$nonce = sanitize_text_field( (string) self::request_param( 'nonce', '', 'any' ) );
		if ( $nonce === '' ) {
			$nonce = sanitize_text_field( (string) self::request_param( '_wpnonce', '', 'any' ) );
		}
		return $nonce !== '' && wp_verify_nonce( $nonce, $action );
	}

	public static function ajax_admin_action_nonce() {
		if ( ! self::can_access_staff_panel() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}

		$nonce_action = sanitize_key( (string) self::request_param( 'nonce_action', '', 'post' ) );
		$allowed      = array(
			'litecal_create_booking_full',
			'litecal_update_booking_full',
			'litecal_update_booking',
		);
		if ( ! in_array( $nonce_action, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Acción inválida.', 'agenda-lite' ) ), 400 );
		}

		wp_send_json_success(
			array(
				'nonce' => wp_create_nonce( $nonce_action ),
			)
		);
	}

	private static function request_param( $key, $default = '', $method = 'any' ) {
		$key    = (string) $key;
		$method = strtolower( sanitize_key( (string) $method ) );
		if ( $key === '' ) {
			return $default;
		}

		if ( $method === 'post' ) {
			if ( array_key_exists( $key, $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller validates nonce/capability per endpoint before invoking request parsing.
				return wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller validates nonce upstream and sanitizes per field.
			}
			return $default;
		}
		if ( $method === 'get' ) {
			if ( array_key_exists( $key, $_GET ) ) {
				return wp_unslash( $_GET[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller sanitizes per field.
			}
			return $default;
		}

		if ( array_key_exists( $key, $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller validates nonce/capability per endpoint before invoking request parsing.
			return wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller validates nonce upstream and sanitizes per field.
		}
		if ( array_key_exists( $key, $_GET ) ) {
			return wp_unslash( $_GET[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller sanitizes per field.
		}
		return $default;
	}

	private static function grid_request_args() {
		$page  = max( 1, absint( self::request_param( 'page', 1, 'any' ) ) );
		$limit = absint( self::request_param( 'limit', self::request_param( 'per_page', 10, 'any' ), 'any' ) );
		if ( ! in_array( $limit, array( 10, 25, 50, 100 ), true ) ) {
			$limit = 10;
		}
		$search = sanitize_text_field( (string) self::request_param( 'search', self::request_param( 'q', '', 'any' ), 'any' ) );
		$status = sanitize_text_field( (string) self::request_param( 'status', '', 'any' ) );
		$view   = sanitize_key( (string) self::request_param( 'view', '', 'any' ) );
		if ( ! in_array( $view, array( 'active', 'trash' ), true ) ) {
			$view = 'active';
		}
		if ( $view === 'trash' && $status === '' ) {
			$status = 'deleted';
		}
		$sort_by  = sanitize_key( (string) self::request_param( 'sortBy', 'id', 'any' ) );
		$sort_dir = strtolower( sanitize_text_field( (string) self::request_param( 'sortDir', 'desc', 'any' ) ) );
		$sort_dir = $sort_dir === 'asc' ? 'asc' : 'desc';
		if ( $status === 'expired' ) {
			$status = 'cancelled';
		}
		return array(
			'page'     => $page,
			'limit'    => $limit,
			'search'   => $search,
			'status'   => $status,
			'view'     => $view,
			'sort_by'  => $sort_by,
			'sort_dir' => $sort_dir,
		);
	}

	private static function grid_booking_row( $booking, array $employee_map, $trash_view = false ) {
		$snapshot            = Bookings::decode_snapshot( $booking );
		$status_label        = self::status_label( $booking->status, 'booking' );
		$status_class        = self::status_class( $booking->status, 'booking' );
		$has_payment_context = self::booking_has_payment_context( $booking );
		$payment_label       = $has_payment_context ? self::status_label( $booking->payment_status ?: 'unpaid', 'payment' ) : __( 'Sin pago', 'agenda-lite' );
		$payment_class       = $has_payment_context ? self::status_class( $booking->payment_status ?: 'unpaid', 'payment' ) : 'is-muted';
		$amount_label        = $booking->payment_amount ? self::format_money_label( $booking->payment_amount, $booking->payment_currency ?: 'CLP' ) : __( 'Sin pago', 'agenda-lite' );
		$payment_datetime    = $booking->payment_received_at ?? '';
		if ( empty( $payment_datetime ) || $payment_datetime === '0000-00-00 00:00:00' ) {
			$payment_datetime = ! empty( $booking->updated_at ) ? $booking->updated_at : '';
		}
		$payment_date_label = $payment_datetime ? self::format_date_short( $payment_datetime ) : '-';
		$payment_time_label = $payment_datetime ? self::format_time_short( $payment_datetime ) : '-';
		$staff_limited      = ! self::can_manage() && self::is_booking_manager_user();
		$attendee           = $snapshot['employee']['name'] ?? '';
		if ( ! $attendee && ! empty( $booking->employee_id ) ) {
			$attendee = $employee_map[ (int) $booking->employee_id ] ?? '';
		}
		$attendee              = $attendee ?: '-';
		$customer_deleted      = self::is_customer_removed_email_key( $booking->email ?? '' );
		$calendar_url          = add_query_arg(
			array(
				'page'          => 'litecal-dashboard',
				'booking_id'    => (int) $booking->id,
				'calendar_date' => substr( (string) $booking->start_datetime, 0, 10 ),
			),
			admin_url( 'admin.php' )
		);
		$receipt_url           = add_query_arg(
			array(
				'agendalite_receipt'       => 1,
				'agendalite_receipt_admin' => 1,
				'booking_id'               => $booking->id,
				'_wpnonce'                 => wp_create_nonce( 'litecal_admin_receipt_' . (int) $booking->id ),
			),
			home_url( '/' )
		);
		$event_title           = $snapshot['event']['title'] ?? ( $booking->event_title ?: '-' );
		$event_short           = self::truncate_text( $event_title, 15 );
		$start_datetime        = (string) ( $booking->start_datetime ?? '' );
		$start_date_label      = $start_datetime ? self::format_date_short( $start_datetime ) : '-';
		$start_time_label      = $start_datetime ? self::format_time_short( $start_datetime ) : '-';
		$start_order           = $start_datetime ? substr( $start_datetime, 0, 19 ) : '';
		$start_cell            = '<span class="lc-date-cell" data-order="' . esc_attr( $start_order ) . '">' .
			esc_html( $start_date_label ) .
			'<small class="lc-subtime-cell">' . esc_html( $start_time_label ) . '</small>' .
			'</span>';
		$payment_order         = $payment_datetime ? substr( (string) $payment_datetime, 0, 19 ) : '';
		$payment_datetime_cell = $has_payment_context
			? '<span class="lc-date-cell" data-order="' . esc_attr( $payment_order ) . '">' .
				esc_html( $payment_date_label ) .
				'<small class="lc-subtime-cell">' . esc_html( $payment_time_label ) . '</small>' .
				'</span>'
			: '<span class="lc-ellipsis">' . esc_html__( 'Sin pago', 'agenda-lite' ) . '</span>';
		$delete_cell           = '';
		if ( $staff_limited ) {
			$delete_cell = '';
		} elseif ( $trash_view ) {
			$restore_nonce = wp_create_nonce( 'litecal_bulk_update_bookings' );
			$delete_nonce  = wp_create_nonce( 'litecal_bulk_update_bookings' );
			$restore_form  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lc-inline-form">'
				. '<input type="hidden" name="_wpnonce" value="' . esc_attr( $restore_nonce ) . '">'
				. '<input type="hidden" name="action" value="litecal_bulk_update_bookings">'
				. '<input type="hidden" name="redirect" value="bookings">'
				. '<input type="hidden" name="redirect_view" value="trash">'
				. '<input type="hidden" name="ids" value="' . esc_attr( (string) $booking->id ) . '">'
				. '<input type="hidden" name="bulk_status" value="restore">'
				. '<button class="button lc-icon-btn lc-icon-btn-restore" type="submit" aria-label="' . esc_attr__( 'Restaurar reserva', 'agenda-lite' ) . '" title="' . esc_attr__( 'Restaurar reserva', 'agenda-lite' ) . '"><i class="ri-restart-line"></i></button>'
				. '</form>';
			$delete_form   = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lc-inline-form" data-lc-confirm-delete data-lc-confirm-title="' . esc_attr__( '¿Eliminar permanentemente esta reserva?', 'agenda-lite' ) . '" data-lc-confirm-text="' . esc_attr__( 'Esta acción no se puede deshacer ni recuperar.', 'agenda-lite' ) . '" data-lc-confirm-yes="' . esc_attr__( 'Eliminar permanentemente', 'agenda-lite' ) . '" data-lc-confirm-class="button button-link-delete">'
				. '<input type="hidden" name="_wpnonce" value="' . esc_attr( $delete_nonce ) . '">'
				. '<input type="hidden" name="action" value="litecal_bulk_update_bookings">'
				. '<input type="hidden" name="redirect" value="bookings">'
				. '<input type="hidden" name="redirect_view" value="trash">'
				. '<input type="hidden" name="ids" value="' . esc_attr( (string) $booking->id ) . '">'
				. '<input type="hidden" name="bulk_status" value="delete_permanent">'
				. '<button class="button lc-icon-btn lc-icon-btn-delete" type="submit" aria-label="' . esc_attr__( 'Eliminar permanentemente', 'agenda-lite' ) . '" title="' . esc_attr__( 'Eliminar permanentemente', 'agenda-lite' ) . '"><i class="ri-delete-bin-line"></i></button>'
				. '</form>';
			$delete_cell   = '<div class="lc-inline-actions">' . $restore_form . $delete_form . '</div>';
		} else {
			$delete_cell = '<button class="button button-link-delete lc-icon-btn lc-icon-btn-delete" type="button" data-lc-delete-id="' . esc_attr( $booking->id ) . '" aria-label="' . esc_attr__( 'Mover a papelera', 'agenda-lite' ) . '"><i class="ri-delete-bin-line"></i></button>';
		}
		$attendance_status = sanitize_key( (string) ( $booking->attendance_status ?? 'unrecorded' ) );
		$status_badge_label = $status_label;
		$status_badge_class = $status_class;
		$status_badge_title = $status_label;
		if ( $attendance_status !== 'unrecorded' ) {
			$attendance_short = array(
				'confirmed' => __( 'Paciente confirmó', 'agenda-lite' ),
				'attended'  => __( 'Asistió', 'agenda-lite' ),
				'no_show'   => __( 'No asistió', 'agenda-lite' ),
			);
			$status_badge_label = $status_label . ' · ' . ( $attendance_short[ $attendance_status ] ?? self::attendance_status_label( $attendance_status ) );
			$status_badge_class = self::attendance_status_class( $attendance_status );
			$status_badge_title = $status_label . ' · ' . self::attendance_status_label( $attendance_status );
		}

		return array(
			'id_raw'            => (int) $booking->id,
			'id'                => '#' . esc_html( $booking->id ),
			'client'            => '<span class="lc-ellipsis">' . esc_html( $booking->name ) . '</span>' . ( $customer_deleted ? '<small class="lc-subtime-cell">' . esc_html__( 'Cliente eliminado', 'agenda-lite' ) . '</small>' : '' ),
			'event'             => '<span class="lc-booking-event" title="' . esc_attr( $event_title ) . '">' . esc_html( $event_short ) . '</span>',
			'attendee'          => '<span class="lc-ellipsis">' . esc_html( $attendee ) . '</span>',
			'date_time'         => $start_cell,
			'status'            => '<span class="lc-badge lc-badge-combo ' . esc_attr( $status_badge_class ) . '" title="' . esc_attr( $status_badge_title ) . '">' . esc_html( $status_badge_label ) . '</span>',
			'payment'           => $has_payment_context
				? '<span class="lc-badge ' . esc_attr( $payment_class ) . '">' . esc_html( $payment_label ) . '</span>'
				: '<span class="lc-ellipsis">' . esc_html( $payment_label ) . '</span>',
			'amount'            => '<span class="lc-ellipsis">' . esc_html( $amount_label ) . '</span>',
			'payment_date_time' => $payment_datetime_cell,
			'calendar'          => $trash_view ? '' : '<div class="lc-cell-center"><a class="button lc-icon-btn lc-icon-btn-calendar" href="' . esc_url( $calendar_url ) . '" aria-label="' . esc_attr__( 'Ver calendario', 'agenda-lite' ) . '"><i class="ri-calendar-line"></i></a></div>',
			'receipt'           => $staff_limited ? '' : '<div class="lc-cell-center"><a class="button lc-icon-btn lc-icon-btn-receipt" href="' . esc_url( $receipt_url ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr__( 'Ver recibo', 'agenda-lite' ) . '"><i class="ri-receipt-line"></i></a></div>',
			'delete'            => $delete_cell !== '' ? '<div class="lc-cell-center">' . $delete_cell . '</div>' : '',
		);
	}

	private static function grid_payment_row( $booking ) {
		$snapshot         = Bookings::decode_snapshot( $booking );
		$amount           = $booking->payment_amount ? self::format_money_label( $booking->payment_amount, $booking->payment_currency ?: 'CLP' ) : '-';
		$payment_status   = self::status_label( $booking->payment_status ?: 'unpaid', 'payment' );
		$payment_class    = self::status_class( $booking->payment_status ?: 'unpaid', 'payment' );
		$provider_meta    = self::payment_provider_meta( $booking->payment_provider ?: '' );
		$provider_label   = ! empty( $booking->payment_provider ) ? $provider_meta['label'] : '-';
		$event_title      = $snapshot['event']['title'] ?? ( $booking->event_title ?: '-' );
		$event_short      = self::truncate_text( $event_title, 15 );
		$receipt_url      = add_query_arg(
			array(
				'agendalite_receipt'       => 1,
				'agendalite_receipt_admin' => 1,
				'booking_id'               => $booking->id,
				'_wpnonce'                 => wp_create_nonce( 'litecal_admin_receipt_' . (int) $booking->id ),
			),
			home_url( '/' )
		);
		$payment_datetime = $booking->payment_received_at ?? '';
		if ( empty( $payment_datetime ) || $payment_datetime === '0000-00-00 00:00:00' ) {
			$payment_datetime = ! empty( $booking->updated_at ) ? $booking->updated_at : ( $snapshot['booking']['start'] ?? $booking->start_datetime );
		}
		$ref = $booking->payment_reference ?: '-';

		return array(
			'id_raw'    => (int) $booking->id,
			'id'        => '#' . esc_html( $booking->id ),
			'client'    => '<span class="lc-ellipsis">' . esc_html( $booking->name ) . '</span>',
			'event'     => '<span class="lc-booking-event" title="' . esc_attr( $event_title ) . '">' . esc_html( $event_short ) . '</span>',
			'date'      => '<span class="lc-date-cell" data-order="' . esc_attr( substr( (string) $payment_datetime, 0, 10 ) ) . '">' . esc_html( self::format_date_short( $payment_datetime ) ) . '</span>',
			'time'      => '<span class="lc-time-cell" data-order="' . esc_attr( substr( (string) $payment_datetime, 11, 8 ) ) . '">' . esc_html( self::format_time_short( $payment_datetime ) ) . '</span>',
			'provider'  => '<span class="lc-ellipsis">' . esc_html( $provider_label ) . '</span>',
			'amount'    => '<span class="lc-ellipsis">' . esc_html( $amount ) . '</span>',
			'status'    => '<span class="lc-badge ' . esc_attr( $payment_class ) . '">' . esc_html( $payment_status ) . '</span>',
			'reference' => '<span class="lc-ellipsis">' . esc_html( $ref ) . '</span>',
			'receipt'   => '<a class="button lc-icon-btn lc-icon-btn-receipt" href="' . esc_url( $receipt_url ) . '" target="_blank" rel="noopener" aria-label="' . esc_attr__( 'Ver recibo', 'agenda-lite' ) . '"><i class="ri-receipt-line"></i></a>',
			'delete'    => '<button class="button button-link-delete lc-icon-btn lc-icon-btn-delete" type="button" data-lc-delete-id="' . esc_attr( $booking->id ) . '" aria-label="' . esc_attr__( 'Eliminar', 'agenda-lite' ) . '"><i class="ri-delete-bin-line"></i></button>',
		);
	}

	public static function ajax_grid_bookings() {
		if ( ! self::can_access_staff_panel() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_grid_bookings' ) ) {
			wp_send_json_error( array( 'message' => __( 'Solicitud inválida.', 'agenda-lite' ) ), 403 );
		}
		$args              = self::grid_request_args();
		$scope_employee_id = self::current_user_employee_id();
		if ( ! self::can_manage() && self::is_booking_manager_user() && $scope_employee_id <= 0 ) {
			wp_send_json_success(
				array(
					'page'  => (int) $args['page'],
					'limit' => (int) $args['limit'],
					'rows'  => array(),
					'total' => 0,
				)
			);
		}
		$include_deleted = ( $args['view'] === 'trash' ) || ( $args['status'] === 'deleted' );
		[$rows, $total]  = Bookings::search(
			$args['search'],
			$args['page'],
			$args['limit'],
			false,
			$args['status'],
			'status',
			$include_deleted,
			$args['sort_by'],
			$args['sort_dir'],
			$scope_employee_id
		);
		$employee_map    = array();
		foreach ( Employees::all_booking_managers( false ) as $emp ) {
			$employee_map[ (int) $emp->id ] = $emp->name;
		}
		$data = array();
		foreach ( $rows as $booking ) {
			$data[] = self::grid_booking_row( $booking, $employee_map, $args['view'] === 'trash' );
		}
		wp_send_json_success(
			array(
				'page'  => (int) $args['page'],
				'limit' => (int) $args['limit'],
				'rows'  => $data,
				'total' => (int) $total,
			)
		);
	}

	public static function ajax_grid_clients() {
		if ( ! self::can_access_staff_panel() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_grid_clients' ) ) {
			wp_send_json_error( array( 'message' => __( 'Solicitud inválida.', 'agenda-lite' ) ), 403 );
		}
		$args              = self::grid_request_args();
		$scope_employee_id = self::current_user_employee_id();
		$status_filter     = sanitize_key( (string) ( $args['status'] ?? '' ) );
		if ( ! in_array( $status_filter, array( '', 'blocked_any', 'blocked_preventive', 'blocked_manual' ), true ) ) {
			$status_filter = '';
		}
		if ( ! self::can_manage() && self::is_booking_manager_user() && $scope_employee_id <= 0 ) {
			wp_send_json_success(
				array(
					'page'  => (int) $args['page'],
					'limit' => (int) $args['limit'],
					'rows'  => array(),
					'total' => 0,
				)
			);
		}
		$blocked_whitelist = array();
		if ( $args['view'] !== 'trash' && $status_filter !== '' ) {
			$blocked_whitelist = self::customer_email_keys_by_abuse_filter( $status_filter, $scope_employee_id );
			if ( empty( $blocked_whitelist ) ) {
				wp_send_json_success(
					array(
						'page'  => (int) $args['page'],
						'limit' => (int) $args['limit'],
						'rows'  => array(),
						'total' => 0,
					)
				);
			}
		}
		Clients::repair_missing_booking_client_ids();
		Clients::reconcile_exact_duplicates();
		[$rows, $total] = Bookings::customer_search(
			$args['search'],
			$args['page'],
			$args['limit'],
			$args['view'] === 'trash' ? 'trash' : 'active',
			$args['sort_by'],
			$args['sort_dir'],
			$scope_employee_id,
			$blocked_whitelist
		);
		$data           = array();
		foreach ( (array) $rows as $customer ) {
			$data[] = self::grid_customer_row( $customer, $args['view'] === 'trash' );
		}
		wp_send_json_success(
			array(
				'page'  => (int) $args['page'],
				'limit' => (int) $args['limit'],
				'rows'  => $data,
				'total' => (int) $total,
			)
		);
	}

	public static function ajax_customer_history() {
		if ( ! self::can_access_staff_panel() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_customer_history' ) ) {
			wp_send_json_error( array( 'message' => __( 'Solicitud inválida.', 'agenda-lite' ) ), 403 );
		}
		$email_key         = Bookings::normalize_email_key( sanitize_email( (string) self::request_param( 'email', '', 'get' ) ) );
		$client_id         = absint( (int) self::request_param( 'client_id', 0, 'get' ) );
		$scope_employee_id = self::current_user_employee_id();
		if ( $email_key === '' && $client_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Cliente inválido.', 'agenda-lite' ) ), 400 );
		}
		$owned = $email_key !== '' ? self::filter_owned_customer_email_keys( array( $email_key ) ) : array();
		if ( empty( $owned ) && $client_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Cliente no encontrado.', 'agenda-lite' ) ), 404 );
		}
		Clients::repair_missing_booking_client_ids();
		Clients::reconcile_exact_duplicates();
		$payload = self::customer_history_html( $email_key, $scope_employee_id, $client_id );
		wp_send_json_success( $payload );
	}

	public static function ajax_customer_unlock_abuse() {
		if ( ! self::can_access_staff_panel() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_customer_unlock_abuse' ) ) {
			wp_send_json_error( array( 'message' => __( 'Solicitud inválida.', 'agenda-lite' ) ), 403 );
		}
		$email_key         = Bookings::normalize_email_key( sanitize_email( (string) self::request_param( 'email', '', 'any' ) ) );
		$client_id         = max( 0, absint( self::request_param( 'client_id', 0, 'any' ) ) );
		$scope_employee_id = self::current_user_employee_id();
		if ( $email_key === '' && $client_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Cliente inválido.', 'agenda-lite' ) ), 400 );
		}
		$emails_to_unlock = array();
		if ( $email_key !== '' ) {
			$emails_to_unlock[] = $email_key;
		} elseif ( $client_id > 0 ) {
			$client_rows = Bookings::customer_history_by_client_id( $client_id, $scope_employee_id, true );
			if ( empty( $client_rows ) ) {
				wp_send_json_error( array( 'message' => __( 'Cliente no encontrado.', 'agenda-lite' ) ), 404 );
			}
			foreach ( (array) $client_rows as $client_row ) {
				$row_email = Bookings::normalize_email_key( (string) ( $client_row->email ?? '' ) );
				if ( $row_email !== '' ) {
					$emails_to_unlock[] = $row_email;
				}
			}
		}
		$emails_to_unlock = array_values( array_unique( array_filter( $emails_to_unlock ) ) );
		$owned            = self::filter_owned_customer_email_keys( $emails_to_unlock );
		if ( empty( $owned ) ) {
			wp_send_json_error( array( 'message' => __( 'Cliente no encontrado.', 'agenda-lite' ) ), 404 );
		}
		foreach ( $owned as $owned_email_key ) {
			Rest::reset_booking_abuse_for_email( $owned_email_key );
		}
		$payload            = self::customer_history_html( $email_key, $scope_employee_id, $client_id );
		$payload['message'] = __( 'Cliente desbloqueado correctamente.', 'agenda-lite' );
		wp_send_json_success( $payload );
	}

	public static function ajax_customer_block_abuse() {
		if ( ! self::can_access_staff_panel() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_customer_block_abuse' ) ) {
			wp_send_json_error( array( 'message' => __( 'Solicitud inválida.', 'agenda-lite' ) ), 403 );
		}
		$email_key         = Bookings::normalize_email_key( sanitize_email( (string) self::request_param( 'email', '', 'any' ) ) );
		$client_id         = max( 0, absint( self::request_param( 'client_id', 0, 'any' ) ) );
		$scope_employee_id = self::current_user_employee_id();
		if ( $email_key === '' && $client_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Cliente inválido.', 'agenda-lite' ) ), 400 );
		}
		$emails_to_block = array();
		if ( $email_key !== '' ) {
			$emails_to_block[] = $email_key;
		} elseif ( $client_id > 0 ) {
			$client_rows = Bookings::customer_history_by_client_id( $client_id, $scope_employee_id, true );
			if ( empty( $client_rows ) ) {
				wp_send_json_error( array( 'message' => __( 'Cliente no encontrado.', 'agenda-lite' ) ), 404 );
			}
			foreach ( (array) $client_rows as $client_row ) {
				$row_email = Bookings::normalize_email_key( (string) ( $client_row->email ?? '' ) );
				if ( $row_email !== '' ) {
					$emails_to_block[] = $row_email;
				}
			}
		}
		$emails_to_block = array_values( array_unique( array_filter( $emails_to_block ) ) );
		$owned           = self::filter_owned_customer_email_keys( $emails_to_block );
		if ( empty( $owned ) ) {
			wp_send_json_error( array( 'message' => __( 'Cliente no encontrado.', 'agenda-lite' ) ), 404 );
		}
		$block = absint( self::request_param( 'block', 1, 'any' ) ) === 1;
		foreach ( $owned as $owned_email_key ) {
			Rest::booking_abuse_set_manual_block_for_email( $owned_email_key, $block );
		}
		$payload            = self::customer_history_html( $email_key, $scope_employee_id, $client_id );
		$payload['message'] = $block
			? __( 'Cliente bloqueado manualmente.', 'agenda-lite' )
			: __( 'Bloqueo manual eliminado correctamente.', 'agenda-lite' );
		wp_send_json_success( $payload );
	}

	public static function ajax_customer_set_primary_contact() {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_customer_set_primary_contact' ) ) {
			wp_send_json_error( array( 'message' => __( 'Solicitud inválida.', 'agenda-lite' ) ), 403 );
		}

		$client_id         = max( 0, absint( self::request_param( 'client_id', 0, 'any' ) ) );
		$type              = sanitize_key( (string) self::request_param( 'type', '', 'any' ) );
		$value_raw         = sanitize_text_field( (string) self::request_param( 'value', '', 'any' ) );
		$email_key         = Bookings::normalize_email_key( sanitize_email( (string) self::request_param( 'email', '', 'any' ) ) );
		$scope_employee_id = self::current_user_employee_id();
		if ( $client_id <= 0 || ! in_array( $type, array( 'email', 'phone' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Cliente inválido.', 'agenda-lite' ) ), 400 );
		}

		$client_rows = Bookings::customer_history_by_client_id( $client_id, $scope_employee_id, true );
		if ( empty( $client_rows ) ) {
			wp_send_json_error( array( 'message' => __( 'Cliente no encontrado.', 'agenda-lite' ) ), 404 );
		}

		$value       = $type === 'email' ? Bookings::normalize_email_key( $value_raw ) : Clients::normalize_phone( $value_raw );
		$valid_value = false;
		foreach ( (array) $client_rows as $client_row ) {
			$row_value = $type === 'email'
				? Bookings::normalize_email_key( (string) ( $client_row->email ?? '' ) )
				: Clients::normalize_phone( (string) ( $client_row->phone ?? '' ) );
			if ( $row_value !== '' && $row_value === $value ) {
				$valid_value = true;
				break;
			}
		}
		if ( ! $valid_value ) {
			wp_send_json_error( array( 'message' => __( 'Ese dato no pertenece al historial de este cliente.', 'agenda-lite' ) ), 400 );
		}

		$result = Clients::set_primary_contact( $client_id, $type, $value );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		if ( $type === 'email' ) {
			$email_key = $value;
		}
		$payload            = self::customer_history_html( $email_key, $scope_employee_id, $client_id );
		$payload['message'] = $type === 'email'
			? __( 'Correo principal actualizado.', 'agenda-lite' )
			: __( 'Teléfono principal actualizado.', 'agenda-lite' );
		wp_send_json_success( $payload );
	}

	public static function handle_customer_set_primary_contact() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'No autorizado.', 'agenda-lite' ) );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_customer_set_primary_contact' ) ) {
			wp_die( esc_html__( 'Solicitud inválida.', 'agenda-lite' ) );
		}

		$client_id         = max( 0, absint( self::request_param( 'client_id', 0, 'any' ) ) );
		$type              = sanitize_key( (string) self::request_param( 'type', '', 'any' ) );
		$value_raw         = sanitize_text_field( (string) self::request_param( 'value', '', 'any' ) );
		$scope_employee_id = self::current_user_employee_id();
		$redirect_url      = admin_url( 'admin.php?page=litecal-clients' );
		if ( $client_id <= 0 || ! in_array( $type, array( 'email', 'phone' ), true ) ) {
			self::flash_notice( esc_html__( 'Cliente inválido.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$client_rows = Bookings::customer_history_by_client_id( $client_id, $scope_employee_id, true );
		$value       = $type === 'email' ? Bookings::normalize_email_key( $value_raw ) : Clients::normalize_phone( $value_raw );
		$valid_value = false;
		foreach ( (array) $client_rows as $client_row ) {
			$row_value = $type === 'email'
				? Bookings::normalize_email_key( (string) ( $client_row->email ?? '' ) )
				: Clients::normalize_phone( (string) ( $client_row->phone ?? '' ) );
			if ( $row_value !== '' && $row_value === $value ) {
				$valid_value = true;
				break;
			}
		}
		if ( ! $valid_value ) {
			self::flash_notice( esc_html__( 'Ese dato no pertenece al historial de este cliente.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$result = Clients::set_primary_contact( $client_id, $type, $value );
		if ( is_wp_error( $result ) ) {
			self::flash_notice( esc_html( $result->get_error_message() ), 'error' );
		} else {
			self::flash_notice(
				$type === 'email'
					? esc_html__( 'Correo principal actualizado.', 'agenda-lite' )
					: esc_html__( 'Teléfono principal actualizado.', 'agenda-lite' ),
				'success'
			);
		}
		wp_safe_redirect( $redirect_url );
		exit;
	}

	public static function ajax_customer_unlink_contact() {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_customer_unlink_contact' ) ) {
			wp_send_json_error( array( 'message' => __( 'Solicitud inválida.', 'agenda-lite' ) ), 403 );
		}

		$client_id         = max( 0, absint( self::request_param( 'client_id', 0, 'any' ) ) );
		$type              = sanitize_key( (string) self::request_param( 'type', '', 'any' ) );
		$value_raw         = sanitize_text_field( (string) self::request_param( 'value', '', 'any' ) );
		$email_key         = Bookings::normalize_email_key( sanitize_email( (string) self::request_param( 'email', '', 'any' ) ) );
		$scope_employee_id = self::current_user_employee_id();
		if ( $client_id <= 0 || ! in_array( $type, array( 'email', 'phone' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Cliente inválido.', 'agenda-lite' ) ), 400 );
		}

		$client_rows = Bookings::customer_history_by_client_id( $client_id, $scope_employee_id, true );
		if ( empty( $client_rows ) ) {
			wp_send_json_error( array( 'message' => __( 'Cliente no encontrado.', 'agenda-lite' ) ), 404 );
		}

		$value       = $type === 'email' ? Bookings::normalize_email_key( $value_raw ) : Clients::normalize_phone( $value_raw );
		$valid_value = false;
		foreach ( (array) $client_rows as $client_row ) {
			$row_value = $type === 'email'
				? Bookings::normalize_email_key( (string) ( $client_row->email ?? '' ) )
				: Clients::normalize_phone( (string) ( $client_row->phone ?? '' ) );
			if ( $row_value !== '' && $row_value === $value ) {
				$valid_value = true;
				break;
			}
		}
		if ( ! $valid_value ) {
			wp_send_json_error( array( 'message' => __( 'Ese dato no pertenece al historial de este cliente.', 'agenda-lite' ) ), 400 );
		}

		$result = Clients::unlink_contact( $client_id, $type, $value, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		$payload            = self::customer_history_html( $email_key, $scope_employee_id, $client_id );
		$payload['message'] = sprintf(
			/* translators: %d: number of bookings moved to another customer profile. */
			__( 'Dato desvinculado. Se separaron %d reserva(s) en otro cliente.', 'agenda-lite' ),
			(int) ( $result['moved_count'] ?? 0 )
		);
		wp_send_json_success( $payload );
	}

	public static function handle_customer_unlink_contact() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'No autorizado.', 'agenda-lite' ) );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_customer_unlink_contact' ) ) {
			wp_die( esc_html__( 'Solicitud inválida.', 'agenda-lite' ) );
		}

		$client_id    = max( 0, absint( self::request_param( 'client_id', 0, 'any' ) ) );
		$type         = sanitize_key( (string) self::request_param( 'type', '', 'any' ) );
		$value_raw    = sanitize_text_field( (string) self::request_param( 'value', '', 'any' ) );
		$redirect_url = admin_url( 'admin.php?page=litecal-clients' );
		if ( $client_id <= 0 || ! in_array( $type, array( 'email', 'phone' ), true ) ) {
			self::flash_notice( esc_html__( 'Cliente inválido.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$value  = $type === 'email' ? Bookings::normalize_email_key( $value_raw ) : Clients::normalize_phone( $value_raw );
		$result = Clients::unlink_contact( $client_id, $type, $value, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			self::flash_notice( esc_html( $result->get_error_message() ), 'error' );
		} else {
			self::flash_notice(
				sprintf(
					/* translators: %d: number of bookings moved to another customer profile. */
					esc_html__( 'Dato desvinculado. Se separaron %d reserva(s) en otro cliente.', 'agenda-lite' ),
					(int) ( $result['moved_count'] ?? 0 )
				),
				'success'
			);
		}
		wp_safe_redirect( $redirect_url );
		exit;
	}

	public static function ajax_customer_clear_deleted_history() {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_customer_clear_deleted_history' ) ) {
			wp_send_json_error( array( 'message' => __( 'Solicitud inválida.', 'agenda-lite' ) ), 403 );
		}
		$email_key         = Bookings::normalize_email_key( sanitize_email( (string) self::request_param( 'email', '', 'any' ) ) );
		$scope_employee_id = self::current_user_employee_id();
		if ( $email_key === '' ) {
			wp_send_json_error( array( 'message' => __( 'Cliente inválido.', 'agenda-lite' ) ), 400 );
		}
		$removed_count = Bookings::clear_deleted_history_for_email( $email_key );
		$payload       = self::customer_history_html( $email_key, $scope_employee_id );
		if ( $removed_count > 0 ) {
			/* translators: %d: number of deleted history items removed. */
			$payload['message'] = sprintf( __( 'Historial eliminado limpiado: %d registro(s).', 'agenda-lite' ), (int) $removed_count );
		} else {
			$payload['message'] = __( 'No había historial eliminado para limpiar.', 'agenda-lite' );
		}
		wp_send_json_success( $payload );
	}

	public static function ajax_customer_duplicates() {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_customer_duplicates' ) ) {
			wp_send_json_error( array( 'message' => __( 'Solicitud inválida.', 'agenda-lite' ) ), 403 );
		}
		$payload = CustomerService::possible_duplicates_html( self::current_user_employee_id() );
		wp_send_json_success( $payload );
	}

	public static function merge_clients() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		$source_client_id = isset( $_POST['source_client_id'] ) ? absint( (int) wp_unslash( $_POST['source_client_id'] ) ) : 0;
		$target_client_id = isset( $_POST['target_client_id'] ) ? absint( (int) wp_unslash( $_POST['target_client_id'] ) ) : 0;
		if ( $source_client_id <= 0 || $target_client_id <= 0 || $source_client_id === $target_client_id ) {
			self::flash_notice( esc_html__( 'No se pudo fusionar: clientes inválidos.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( Helpers::admin_url( 'clients' ) );
			exit;
		}
		check_admin_referer( 'litecal_merge_clients_' . $source_client_id . '_' . $target_client_id );
		$result = Clients::merge_clients( $source_client_id, $target_client_id );
		if ( empty( $result['ok'] ) ) {
			self::flash_notice( esc_html( (string) ( $result['message'] ?? __( 'No se pudo fusionar el cliente.', 'agenda-lite' ) ) ), 'error' );
			wp_safe_redirect( Helpers::admin_url( 'clients' ) );
			exit;
		}
		self::flash_notice( esc_html__( 'Clientes fusionados. Las reservas e identificadores quedaron centralizados.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( Helpers::admin_url( 'clients' ) );
		exit;
	}

	public static function ajax_grid_payments() {
		if ( ! self::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}
		if ( ! self::verify_ajax_nonce_request( 'litecal_grid_payments' ) ) {
			wp_send_json_error( array( 'message' => __( 'Solicitud inválida.', 'agenda-lite' ) ), 403 );
		}
		$args           = self::grid_request_args();
		[$rows, $total] = Bookings::search(
			$args['search'],
			$args['page'],
			$args['limit'],
			true,
			$args['status'],
			'payment_status',
			true,
			$args['sort_by'],
			$args['sort_dir']
		);
		$data           = array();
		foreach ( $rows as $booking ) {
			$data[] = self::grid_payment_row( $booking );
		}
		wp_send_json_success(
			array(
				'page'  => (int) $args['page'],
				'limit' => (int) $args['limit'],
				'rows'  => $data,
				'total' => (int) $total,
			)
		);
	}
}
