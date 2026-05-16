<?php
/**
 * Booking/event/staff actions (part A) extracted from Admin.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	\texit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads request vars for admin UI state and list filters.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.

use LiteCal\Core\Events;
use LiteCal\Core\Employees;
use LiteCal\Core\Bookings;
use LiteCal\Core\Availability;
use LiteCal\Core\Helpers;
use LiteCal\Rest\Rest;

trait AdminActionsPartATrait {
	public static function save_event() {
		if ( ! self::can_manage_events() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_event' );

		$id    = ! empty( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		$title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$slug  = sanitize_title( wp_unslash( $_POST['slug'] ?? '' ) );
		if ( empty( $slug ) && ! empty( $title ) ) {
			$slug = sanitize_title( $title );
		}
		$allowed_desc     = array(
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'strong' => array(),
			'b'      => array(),
			'em'     => array(),
			'i'      => array(),
		);
		$location         = sanitize_text_field( wp_unslash( $_POST['location'] ?? 'custom' ) );
		$location_details = sanitize_text_field( wp_unslash( $_POST['location_details'] ?? '' ) );
		$price_mode       = sanitize_text_field( wp_unslash( $_POST['price_mode'] ?? 'free' ) );
		if ( $price_mode === 'onsite' ) {
			$location = 'presencial';
		}
		$virtual_location = self::is_virtual_location( $location );
		if ( $virtual_location ) {
			if ( preg_match( '/\bpresencial\b/ui', $title ) ) {
				self::flash_notice( esc_html__( 'El título no puede incluir "Presencial" cuando la ubicación es virtual.', 'agenda-lite' ), 'error' );
				wp_safe_redirect( Helpers::admin_url( 'events' ) );
				exit;
			}
			$location_details = '';
		} elseif ( $location === 'presencial' && trim( $location_details ) === '' ) {
			self::flash_notice( esc_html__( 'Debes ingresar la dirección cuando la ubicación es Presencial.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( Helpers::admin_url( 'events' ) );
			exit;
		}

		$data = array(
			'title'            => $title,
			'slug'             => $slug,
			'description'      => wp_kses( wp_unslash( $_POST['description'] ?? '' ), $allowed_desc ),
			'duration'         => absint( wp_unslash( $_POST['duration'] ?? 30 ) ),
			'buffer_before'    => 0,
			'buffer_after'     => 0,
			'location'         => $location,
			'location_details' => $location_details,
			'capacity'         => absint( wp_unslash( $_POST['capacity'] ?? 1 ) ),
			'status'           => sanitize_text_field( wp_unslash( $_POST['status'] ?? 'active' ) ),
			'require_payment'  => ! empty( $_POST['require_payment'] ) ? 1 : 0,
			'price'            => floatval( wp_unslash( $_POST['price'] ?? 0 ) ),
			'currency'         => sanitize_text_field( wp_unslash( $_POST['currency'] ?? 'USD' ) ),
		);

		$fields = array();
		if ( ! empty( $_POST['field_phone'] ) ) {
			$fields[] = array(
				'key'      => 'phone',
				'label'    => __( 'Teléfono', 'agenda-lite' ),
				'required' => false,
			);
		}
		if ( ! empty( $_POST['field_company'] ) ) {
			$fields[] = array(
				'key'      => 'company',
				'label'    => 'Empresa',
				'required' => false,
			);
		}
		if ( ! empty( $_POST['field_message'] ) ) {
			$fields[] = array(
				'key'      => 'message',
				'label'    => 'Mensaje',
				'required' => false,
			);
		}
		$data['custom_fields'] = wp_json_encode( $fields );

		if ( ! empty( $data['slug'] ) ) {
			$existing = Events::get_by_slug( $data['slug'] );
			if ( $existing && (int) $existing->id !== $id ) {
				self::flash_notice( esc_html__( 'El slug ya existe. Usa otro.', 'agenda-lite' ), 'error' );
				wp_safe_redirect( Helpers::admin_url( 'events' ) );
				exit;
			}
		}

		if ( $id ) {
			Events::update( $id, $data );
		} else {
			$id = Events::create( $data );
		}

		$employees = array_values( array_filter( array_map( 'intval', (array) ( $_POST['employees'] ?? array() ) ) ) );
		if ( empty( $employees ) ) {
			$available_employees = Employees::all_booking_managers( true );
			if ( ! empty( $available_employees[0]->id ) ) {
				$employees = array( (int) $available_employees[0]->id );
			}
		}
		if ( empty( $employees ) ) {
			self::flash_notice( esc_html__( 'Debes tener al menos un profesional activo para guardar el servicio.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( Helpers::admin_url( 'events' ) );
			exit;
		}
		Events::set_employees( $id, $employees );

		self::flash_notice( esc_html__( 'Servicio guardado.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( Helpers::admin_url( 'events' ) );
		exit;
	}

	public static function delete_event() {
		if ( ! self::can_manage_events() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_delete_event' );
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		if ( $id ) {
			Events::delete( $id );
		}
		wp_safe_redirect( Helpers::admin_url( 'events' ) );
		exit;
	}

	public static function duplicate_event() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_duplicate_event' );
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		if ( ! $id ) {
			wp_safe_redirect( Helpers::admin_url( 'events' ) );
			exit;
		}
		$event = Events::get( $id );
		if ( ! $event ) {
			wp_safe_redirect( Helpers::admin_url( 'events' ) );
			exit;
		}
		$data = (array) $event;
		unset( $data['id'] );
		$data['title']  = $event->title . ' (Copia)';
		$data['slug']   = $event->slug . '-copia-' . wp_rand( 100, 999 );
		$data['status'] = 'draft';
		$new_id         = Events::create( $data );
		$employees      = array_map( 'intval', wp_list_pluck( Events::employees( $id ), 'id' ) );
		Events::set_employees( $new_id, $employees );
		wp_safe_redirect( Helpers::admin_url( 'events' ) . '&edit=' . $new_id );
		exit;
	}

	public static function save_employee() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_employee' );
		$id = ! empty( $_POST['id'] ) ? (int) $_POST['id'] : 0;
		if ( $id <= 0 ) {
			self::flash_notice( esc_html__( 'Profesional inválido.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( Helpers::admin_url( 'employees' ) );
			exit;
		}
		$employee = Employees::get( $id );
		if ( ! $employee || (int) ( $employee->wp_user_id ?? 0 ) <= 0 ) {
			self::flash_notice( esc_html__( 'Solo puedes editar profesionales sincronizados desde WordPress.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( Helpers::admin_url( 'employees' ) );
			exit;
		}
		$scope_employee_id = self::current_user_employee_id();
		if ( $scope_employee_id > 0 && ! self::can_manage() && $scope_employee_id !== (int) $employee->id ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		self::flash_notice( esc_html__( 'La foto y el cargo se editan desde el perfil de usuario de WordPress.', 'agenda-lite' ), 'success' );
		$target = (int) ( $employee->wp_user_id ?? 0 ) > 0
			? add_query_arg( array( 'user_id' => (int) $employee->wp_user_id ), admin_url( 'user-edit.php' ) )
			: Helpers::admin_url( 'employees' );
		wp_safe_redirect( $target );
		exit;
	}

	private static function ensure_employee_schema() {
		global $wpdb;
		$table = $wpdb->prefix . 'litecal_employees';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Table name comes from trusted $wpdb->prefix; schema migration required for backward compatibility.
		$has_title = $wpdb->get_var(
			$wpdb->prepare(
				"SHOW COLUMNS FROM {$table} LIKE %s",
				'title'
			)
		);
		if ( ! $has_title ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN title VARCHAR(190) NULL AFTER name" );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	public static function toggle_employee_status() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_toggle_employee_status' );
		self::flash_notice(
			esc_html__( 'El estado del profesional se controla con el rol Gestor de reservas en Usuarios de WordPress.', 'agenda-lite' ),
			'error'
		);
		wp_safe_redirect( Helpers::admin_url( 'employees' ) );
		exit;
	}

	public static function delete_employee() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_delete_employee' );
		self::flash_notice(
			esc_html__( 'Para quitar un profesional, edita su rol de usuario en WordPress.', 'agenda-lite' ),
			'error'
		);
		wp_safe_redirect( Helpers::admin_url( 'employees' ) );
		exit;
	}

	public static function refresh_all_event_statuses() {
		global $wpdb;
		$events_table = $wpdb->prefix . 'litecal_events';
		$rel          = $wpdb->prefix . 'litecal_event_employees';
		$employees    = $wpdb->prefix . 'litecal_employees';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from trusted $wpdb->prefix.
		$all_event_ids = $wpdb->get_col( "SELECT id FROM {$events_table}" );
		if ( ! $all_event_ids ) {
			return;
		}
		$active_event_ids = $wpdb->get_col(
			"SELECT DISTINCT r.event_id
	             FROM {$rel} r
	             INNER JOIN {$employees} e ON e.id = r.employee_id
	             WHERE e.status = 'active' AND COALESCE(e.wp_user_id, 0) > 0"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$active_map = array_fill_keys( array_map( 'intval', $active_event_ids ?: array() ), true );
		foreach ( $all_event_ids as $event_id ) {
			$event_id = (int) $event_id;
			if ( ! isset( $active_map[ $event_id ] ) ) {
				Events::update( $event_id, array( 'status' => 'draft' ) );
			}
		}
	}

	private static function event_has_active_employee( $event_id ) {
		global $wpdb;
		$rel       = $wpdb->prefix . 'litecal_event_employees';
		$employees = $wpdb->prefix . 'litecal_employees';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from trusted $wpdb->prefix.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
	             FROM {$employees} e
             INNER JOIN {$rel} r ON e.id = r.employee_id
             WHERE r.event_id = %d
               AND e.status = 'active'
               AND COALESCE(e.wp_user_id, 0) > 0",
				$event_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $count > 0;
	}

	private static function can_access_booking( $booking ) {
		if ( self::can_manage() ) {
			return true;
		}
		$scope_employee_id = self::current_user_employee_id();
		if ( $scope_employee_id <= 0 ) {
			return false;
		}
		if ( ! $booking ) {
			return false;
		}
		return (int) ( $booking->employee_id ?? 0 ) === $scope_employee_id;
	}

	private static function filter_owned_booking_ids( array $ids ) {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		if ( self::can_manage() ) {
			return $ids;
		}
		$scope_employee_id = self::current_user_employee_id();
		if ( $scope_employee_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$table        = $wpdb->prefix . 'litecal_bookings';
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$params       = array_merge( array( $scope_employee_id ), $ids );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from trusted $wpdb->prefix; dynamic IN placeholders are generated safely.
		$owned_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE employee_id = %d AND id IN ({$placeholders})",
				$params
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return array_values( array_filter( array_map( 'intval', (array) $owned_ids ) ) );
	}

	public static function update_booking() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_update_booking' );
		$id     = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$status = sanitize_text_field( wp_unslash( $_POST['status'] ?? 'pending' ) );
		if ( $status === 'expired' ) {
			$status = 'cancelled';
		}
		if ( $id ) {
			$booking = Bookings::get( $id );
			if ( ! self::can_access_booking( $booking ) ) {
				wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
			}
			Bookings::update_status( $id, $status );
			Rest::notify_booking_status( $id, $status, true );
			\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking( $id, $status );
		}
		wp_safe_redirect( Helpers::admin_url( 'bookings' ) );
		exit;
	}

	public static function create_booking_full() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_create_booking_full' );

		$event_id     = absint( wp_unslash( $_POST['event_id'] ?? 0 ) );
		$employee_id  = absint( wp_unslash( $_POST['employee_id'] ?? 0 ) );
		$booking_date = sanitize_text_field( wp_unslash( $_POST['booking_date'] ?? '' ) );
		$booking_time = sanitize_text_field( wp_unslash( $_POST['booking_time'] ?? '' ) );
		$first_name   = sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) );
		$last_name    = sanitize_text_field( wp_unslash( $_POST['last_name'] ?? '' ) );
		$name         = trim( $first_name . ' ' . $last_name );
		if ( $name === '' ) {
			$name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
		}
		$email        = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
		$phone        = sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) );
		$message      = sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) );
		$modality     = sanitize_key( (string) wp_unslash( $_POST['modality'] ?? '' ) );
		$slot_modality = sanitize_key( (string) wp_unslash( $_POST['slot_modality'] ?? '' ) );
		$status       = sanitize_key( (string) wp_unslash( $_POST['status'] ?? 'confirmed' ) );
		if ( ! in_array( $status, array( 'confirmed', 'pending' ), true ) ) {
			$status = 'confirmed';
		}

		$redirect_url = Helpers::admin_url( 'dashboard' );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $booking_date ) ) {
			$redirect_url = add_query_arg( array( 'calendar_date' => $booking_date ), $redirect_url );
		}

		$event = Events::get( $event_id );
		if ( ! $event ) {
			self::flash_notice( esc_html__( 'Servicio inválido.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$event_employee_ids = array_values(
			array_filter(
				array_map(
					static function ( $item ) {
						return (int) ( $item->id ?? 0 );
					},
					(array) Events::employees( $event_id )
				)
			)
		);
		if ( ! self::can_manage() ) {
			$scope_employee_id = self::current_user_employee_id();
			if ( $scope_employee_id <= 0 ) {
				wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
			}
			if ( ! empty( $event_employee_ids ) && ! in_array( $scope_employee_id, $event_employee_ids, true ) ) {
				wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
			}
			$employee_id = $scope_employee_id;
		} elseif ( ! empty( $event_employee_ids ) ) {
			if ( $employee_id <= 0 && count( $event_employee_ids ) === 1 ) {
				$employee_id = (int) $event_employee_ids[0];
			}
			if ( $employee_id > 0 && ! in_array( $employee_id, $event_employee_ids, true ) ) {
				self::flash_notice( esc_html__( 'Profesional inválido para este servicio.', 'agenda-lite' ), 'error' );
				wp_safe_redirect( $redirect_url );
				exit;
			}
		}

		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $booking_date ) || ! preg_match( '/^\d{2}:\d{2}$/', $booking_time ) ) {
			self::flash_notice( esc_html__( 'Fecha u hora inválida.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		if ( $first_name === '' && $last_name === '' ) {
			$parts      = preg_split( '/\s+/', trim( $name ) );
			$first_name = is_array( $parts ) && ! empty( $parts ) ? (string) array_shift( $parts ) : '';
			$last_name  = is_array( $parts ) ? trim( implode( ' ', $parts ) ) : '';
		}
		$start              = $booking_date . ' ' . $booking_time . ':00';
		$custom_fields      = array();
		$custom_fields_input = filter_input( INPUT_POST, 'custom_fields', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY );
		if ( is_array( $custom_fields_input ) ) {
			$custom_fields = map_deep(
				$custom_fields_input,
				static function ( $value ) {
					return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : $value;
				}
			);
		}
		$result     = Rest::create_booking_from_admin(
			array(
				'event_id'    => $event_id,
				'employee_id' => $employee_id,
				'start'       => $start,
				'end'         => $start,
				'first_name'  => $first_name,
				'last_name'   => $last_name,
				'name'        => $name,
				'email'       => $email,
				'phone'       => $phone,
				'message'     => $message,
				'modality'    => $modality,
				'slot_modality' => $slot_modality,
				'status'      => $status,
				'custom_fields' => $custom_fields,
			)
		);

		if ( is_wp_error( $result ) ) {
			self::flash_notice( $result->get_error_message(), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$booking_id = (int) ( $result['booking_id'] ?? 0 );
		if ( $booking_id > 0 ) {
			$redirect_url = add_query_arg(
				array(
					'calendar_date' => $booking_date,
					'booking_id'    => $booking_id,
				),
				Helpers::admin_url( 'dashboard' )
			);
		}
		self::flash_notice( esc_html__( 'Reserva creada correctamente.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	public static function update_booking_full() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_update_booking_full' );
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		if ( ! $id ) {
			wp_safe_redirect( Helpers::admin_url( 'dashboard' ) );
			exit;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'litecal_bookings';
		$data  = array(
			'employee_id'    => ! empty( $_POST['employee_id'] ) ? absint( wp_unslash( $_POST['employee_id'] ) ) : null,
			'start_datetime' => sanitize_text_field( wp_unslash( $_POST['start_datetime'] ?? '' ) ),
			'end_datetime'   => sanitize_text_field( wp_unslash( $_POST['end_datetime'] ?? '' ) ),
			'name'           => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
			'email'          => sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ),
			'phone'          => sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ),
			'message'        => sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) ),
			'status'         => sanitize_text_field( wp_unslash( $_POST['status'] ?? 'pending' ) ),
			'updated_at'     => current_time( 'mysql' ),
		);
		$attendance_status = \LiteCal\Core\Bookings::normalize_attendance_status( sanitize_key( wp_unslash( $_POST['attendance_status'] ?? 'unrecorded' ) ) );
			if ( $data['status'] === 'expired' ) {
				$data['status'] = 'cancelled';
			}
			if ( in_array( (string) $data['status'], array( 'cancelled', 'canceled', 'deleted', 'expired' ), true ) ) {
				if ( Bookings::has_token_hash_column() ) {
					$data['booking_token_hash'] = null;
				}
				if ( Bookings::has_token_created_column() ) {
					$data['booking_token_created_at'] = null;
				}
				if ( Bookings::has_pending_at_column() ) {
					$data['payment_pending_at'] = null;
				}
			}
			$booking = Bookings::get( $id );
		if ( ! self::can_access_booking( $booking ) ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		if ( $booking && in_array( $attendance_status, array( 'attended', 'no_show' ), true ) ) {
			$booking_start_ts = strtotime( (string) ( $booking->start_datetime ?? $data['start_datetime'] ) );
			if ( $booking_start_ts && $booking_start_ts > current_time( 'timestamp' ) ) {
				self::flash_notice( esc_html__( 'Solo puedes cerrar la asistencia como Asistió o No asistió cuando la atención ya comenzó.', 'agenda-lite' ), 'error' );
				wp_safe_redirect(
					add_query_arg(
						array(
							'calendar_date' => substr( (string) ( $booking->start_datetime ?? $data['start_datetime'] ), 0, 10 ),
							'booking_id'    => $id,
						),
						Helpers::admin_url( 'dashboard' )
					)
				);
				exit;
			}
		}
		if ( ! self::can_manage() ) {
			$data['employee_id'] = (int) ( $booking->employee_id ?? 0 );
		}
		$plain_message   = $data['message'];
		$data['message'] = Bookings::prepare_secret_field_for_storage(
			'message',
			$plain_message,
			array(
				'operation'  => 'admin_update_booking',
				'booking_id' => $id,
			)
		);
		$wpdb->update( $table, $data, array( 'id' => $id ) );
		$data['message'] = $plain_message;
		if ( \LiteCal\Core\Bookings::has_attendance_columns() && $booking ) {
			$current_attendance_status = sanitize_key( (string) ( $booking->attendance_status ?? 'unrecorded' ) );
			if ( $current_attendance_status !== $attendance_status ) {
				\LiteCal\Core\Bookings::update_attendance_status( $id, $attendance_status, get_current_user_id() );
			}
		}
		$notify_status = $data['status'];
		if ( $booking ) {
			$snapshot        = Bookings::decode_snapshot( $booking );
			$changes         = array();
			$relevant_update = false;
			if ( (int) $booking->employee_id !== (int) $data['employee_id'] ) {
				$changes['employee_id'] = array(
					'from' => (int) $booking->employee_id,
					'to'   => (int) $data['employee_id'],
				);
				$relevant_update        = true;
				if ( ! empty( $data['employee_id'] ) ) {
					$employee = Employees::get( (int) $data['employee_id'] );
					if ( $employee ) {
						$snapshot['employee'] = array(
							'id'         => (int) $employee->id,
							'name'       => $employee->name,
							'email'      => $employee->email,
							'title'      => $employee->title ?? '',
							'avatar_url' => $employee->avatar_url ?? '',
						);
					}
				} else {
					$snapshot['employee'] = null;
				}
			}
			if ( $booking->start_datetime !== $data['start_datetime'] ) {
				$changes['start_datetime']    = array(
					'from' => $booking->start_datetime,
					'to'   => $data['start_datetime'],
				);
				$snapshot['booking']['start'] = $data['start_datetime'];
				$relevant_update              = true;
			}
			if ( $booking->end_datetime !== $data['end_datetime'] ) {
				$changes['end_datetime']    = array(
					'from' => $booking->end_datetime,
					'to'   => $data['end_datetime'],
				);
				$snapshot['booking']['end'] = $data['end_datetime'];
				$relevant_update            = true;
			}
			if ( $booking->name !== $data['name'] ) {
				$changes['name']             = array(
					'from' => $booking->name,
					'to'   => $data['name'],
				);
				$snapshot['booking']['name'] = $data['name'];
				$parts                       = preg_split( '/\s+/', trim( (string) $data['name'] ) );
				if ( is_array( $parts ) && ! empty( $parts ) ) {
					$first_name                        = array_shift( $parts );
					$last_name                         = trim( implode( ' ', $parts ) );
					$snapshot['booking']['first_name'] = (string) $first_name;
					$snapshot['booking']['last_name']  = (string) $last_name;
				}
				$relevant_update = true;
			}
			if ( $booking->email !== $data['email'] ) {
				$changes['email']             = array(
					'from' => $booking->email,
					'to'   => $data['email'],
				);
				$snapshot['booking']['email'] = $data['email'];
				$relevant_update              = true;
			}
			if ( $booking->phone !== $data['phone'] ) {
				$changes['phone']             = array(
					'from' => $booking->phone,
					'to'   => $data['phone'],
				);
				$snapshot['booking']['phone'] = $data['phone'];
				$relevant_update              = true;
			}
			if ( $booking->message !== $data['message'] ) {
				$changes['message']             = array(
					'from' => $booking->message,
					'to'   => $data['message'],
				);
				$snapshot['booking']['message'] = $data['message'];
				$relevant_update                = true;
			}
			if ( $booking->status !== $data['status'] ) {
				$changes['status'] = array(
					'from' => $booking->status,
					'to'   => $data['status'],
				);
				$relevant_update   = true;
			}
			$current_attendance_status = sanitize_key( (string) ( $booking->attendance_status ?? 'unrecorded' ) );
			if ( $current_attendance_status !== $attendance_status ) {
				$changes['attendance_status'] = array(
					'from' => $current_attendance_status,
					'to'   => $attendance_status,
				);
				$snapshot['booking']['attendance_status'] = $attendance_status;
			}
			if ( $changes ) {
				Bookings::update_snapshot(
					$id,
					$snapshot,
					array(
						'at'      => current_time( 'mysql' ),
						'by'      => get_current_user_id(),
						'changes' => $changes,
					)
				);
			}
			if ( $booking->status === $data['status'] && $relevant_update ) {
				$notify_status = 'updated';
			}
		}
		Rest::notify_booking_status( $id, $notify_status, true );
		\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking( $id, $data['status'] );
		self::flash_notice( esc_html__( 'Cambios guardados.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( Helpers::admin_url( 'dashboard' ) );
		exit;
	}

	public static function bulk_update_bookings() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_bulk_update_bookings' );
		$redirect      = sanitize_text_field( wp_unslash( $_POST['redirect'] ?? 'bookings' ) );
		$redirect_page = $redirect === 'payments' ? 'payments' : 'bookings';
		$redirect_view = sanitize_key( (string) ( $_POST['redirect_view'] ?? '' ) );
		$redirect_url  = Helpers::admin_url( $redirect_page );
		if ( $redirect_page === 'bookings' && $redirect_view === 'trash' ) {
			$redirect_url = add_query_arg( array( 'view' => 'trash' ), $redirect_url );
		}
		$status_field = sanitize_text_field( wp_unslash( $_POST['status_field'] ?? 'status' ) );
		$status_field = $status_field === 'payment_status' ? 'payment_status' : 'status';
		$ids          = wp_unslash( $_POST['ids'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized below with intval.
		if ( is_string( $ids ) ) {
			$ids = array_filter( explode( ',', $ids ) );
		} elseif ( ! is_array( $ids ) ) {
			$ids = array( $ids );
		}
		$ids    = array_filter( array_map( 'intval', $ids ) );
		$status = sanitize_text_field( wp_unslash( $_POST['bulk_status'] ?? '' ) );
		if ( strpos( $status, 'payment_' ) === 0 ) {
			$status_field = 'payment_status';
			$status       = substr( $status, 8 );
		}
		if ( $status === 'expired' ) {
			$status = 'cancelled';
		}
		if ( $status === 'approved' ) {
			$status = 'paid';
		}
		if ( ! self::can_manage() && $status_field === 'payment_status' ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		if ( ! $ids || $status === '' ) {
			wp_safe_redirect( $redirect_url );
			exit;
		}
		if ( ! self::can_manage() && $status === 'delete' ) {
			self::flash_notice( esc_html__( 'No tienes permisos para eliminar reservas.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}
		$ids = self::filter_owned_booking_ids( $ids );
		if ( ! $ids ) {
			self::flash_notice( esc_html__( 'No tienes permisos para modificar esas reservas.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}
		if ( $status === 'restore' ) {
			if ( ! self::can_manage() ) {
				self::flash_notice( esc_html__( 'No tienes permisos para restaurar reservas.', 'agenda-lite' ), 'error' );
				wp_safe_redirect( $redirect_url );
				exit;
			}
			$restored_count         = 0;
			$skipped_conflict_count = 0;
			foreach ( $ids as $id ) {
				$booking = Bookings::get( $id );
				if ( ! $booking || (string) ( $booking->status ?? '' ) !== 'deleted' ) {
					continue;
				}
				if ( self::booking_has_restore_conflict( $booking ) ) {
					++$skipped_conflict_count;
					continue;
				}
				$restore_status = self::restore_status_for_booking( $booking );
				Bookings::update_status( $id, $restore_status );
				\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking( $id, $restore_status );
				++$restored_count;
			}
			if ( $restored_count > 0 && $skipped_conflict_count > 0 ) {
				/* translators: 1: restored bookings count. 2: skipped bookings due to conflicts. */
				self::flash_notice( sprintf( esc_html__( 'Se restauraron %1$d reservas. %2$d no se restauraron porque el horario ya está ocupado.', 'agenda-lite' ), $restored_count, $skipped_conflict_count ), 'warning' );
			} elseif ( $restored_count > 0 ) {
				self::flash_notice( esc_html__( 'Reservas restauradas.', 'agenda-lite' ), 'success' );
			} elseif ( $skipped_conflict_count > 0 ) {
				self::flash_notice( esc_html__( 'No se pudo restaurar porque el horario original ya está ocupado.', 'agenda-lite' ), 'error' );
			} else {
				self::flash_notice( esc_html__( 'No hubo reservas para restaurar.', 'agenda-lite' ), 'success' );
			}
			wp_safe_redirect( $redirect_url );
			exit;
		}
		if ( $status === 'delete_permanent' ) {
			if ( ! self::can_manage() ) {
				self::flash_notice( esc_html__( 'No tienes permisos para eliminar reservas.', 'agenda-lite' ), 'error' );
				wp_safe_redirect( $redirect_url );
				exit;
			}
			$deleted_count = self::delete_bookings_permanently( $ids );
			if ( $deleted_count > 0 ) {
				self::flash_notice( esc_html__( 'Reservas eliminadas permanentemente.', 'agenda-lite' ), 'success' );
			} else {
				self::flash_notice( esc_html__( 'No hubo reservas para eliminar.', 'agenda-lite' ), 'success' );
			}
			wp_safe_redirect( $redirect_url );
			exit;
		}
		if ( $status === 'delete' ) {
			if ( $status_field === 'payment_status' || $redirect_page === 'payments' ) {
				self::void_payments( $ids );
				self::flash_notice( esc_html__( 'Pagos eliminados.', 'agenda-lite' ), 'success' );
				wp_safe_redirect( $redirect_url );
				exit;
			}
			foreach ( $ids as $id ) {
				$booking = Bookings::get( $id );
				if ( ! $booking || (string) ( $booking->status ?? '' ) === 'deleted' ) {
					continue;
				}
				$snapshot                      = Bookings::decode_snapshot( $booking );
				$snapshot['booking']['status'] = 'deleted';
				Bookings::update_snapshot(
					$id,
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
			foreach ( $ids as $id ) {
				\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking( $id, 'deleted' );
			}
			self::flash_notice(
				esc_html( $redirect_page === 'payments' ? __( 'Pagos eliminados.', 'agenda-lite' ) : __( 'Reservas movidas a papelera.', 'agenda-lite' ) ),
				'success'
			);
			wp_safe_redirect( $redirect_url );
			exit;
		}
		if ( $status_field === 'payment_status' ) {
			foreach ( $ids as $id ) {
				Bookings::update_payment( $id, array( 'payment_status' => $status ) );
				if ( $status === 'paid' ) {
					$booking = Bookings::get( $id );
					if ( $booking && (string) $booking->status !== 'confirmed' ) {
						Bookings::update_status( $id, 'confirmed' );
					}
					\LiteCal\Rest\Rest::notify_booking_status( $id, 'confirmed', true );
				} elseif ( in_array( $status, array( 'rejected', 'failed', 'cancelled' ), true ) ) {
					$booking = Bookings::get( $id );
					if ( $booking && (string) $booking->status !== 'cancelled' ) {
						Bookings::update_status( $id, 'cancelled' );
					}
					\LiteCal\Rest\Rest::notify_booking_status( $id, 'payment_failed', true );
				}
			}
			self::flash_notice( esc_html__( 'Estados de pago actualizados.', 'agenda-lite' ), 'success' );
			wp_safe_redirect( $redirect_url );
			exit;
		}
		foreach ( $ids as $id ) {
			Bookings::update_status( $id, $status );
			\LiteCal\Rest\Rest::notify_booking_status( $id, $status, true );
			\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking( $id, $status );
		}
		self::flash_notice( esc_html__( 'Estados actualizados.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	public static function empty_bookings_trash() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_empty_bookings_trash' );

		$deleted = 0;
		do {
			[$rows] = Bookings::search( '', 1, 200, false, 'deleted', 'status', true, 'id', 'asc' );
			if ( ! $rows ) {
				break;
			}
			$round_ids = array();
			foreach ( (array) $rows as $row ) {
				$round_ids[] = (int) ( $row->id ?? 0 );
			}
			$round_deleted = self::delete_bookings_permanently( $round_ids );
			$deleted      += $round_deleted;
			// Avoid infinite loop on unexpected delete failure.
			if ( $round_deleted <= 0 ) {
				break;
			}
		} while ( ! empty( $rows ) );

		if ( $deleted > 0 ) {
			self::flash_notice( esc_html__( 'Papelera vaciada.', 'agenda-lite' ), 'success' );
		} else {
			self::flash_notice( esc_html__( 'No había reservas en papelera.', 'agenda-lite' ), 'success' );
		}
		wp_safe_redirect( add_query_arg( array( 'view' => 'trash' ), Helpers::admin_url( 'bookings' ) ) );
		exit;
	}

	private static function delete_bookings_permanently( array $ids ) {
		$ids     = array_values( array_filter( array_map( 'intval', $ids ) ) );
		$deleted = 0;
		if ( empty( $ids ) ) {
			return 0;
		}

		foreach ( $ids as $id ) {
			$booking = Bookings::get( $id );
			if ( ! $booking ) {
				continue;
			}

			Bookings::remember_customer_from_booking( $booking );
			Bookings::remember_deleted_booking_history( $booking );
			\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking( $id, 'deleted' );
			if ( Bookings::delete_permanent( $id ) !== false ) {
				++$deleted;
			}
		}

		return $deleted;
	}

	public static function bulk_update_clients() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_bulk_update_clients' );
		$status        = sanitize_key( (string) ( $_POST['bulk_status'] ?? '' ) );
		$redirect_page = sanitize_key( (string) ( $_POST['redirect'] ?? 'clients' ) );
		$redirect_view = sanitize_key( (string) ( $_POST['redirect_view'] ?? '' ) );
		$redirect_url  = Helpers::admin_url( $redirect_page );
		if ( $redirect_page === 'clients' && $redirect_view === 'trash' ) {
			$redirect_url = add_query_arg( array( 'view' => 'trash' ), $redirect_url );
		}
		$emails = self::normalize_customer_email_keys( wp_unslash( $_POST['ids'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized below.
		if ( ! $emails || $status === '' ) {
			wp_safe_redirect( $redirect_url );
			exit;
		}
		$emails = self::filter_owned_customer_email_keys( $emails );
		if ( ! $emails ) {
			self::flash_notice( esc_html__( 'No tienes permisos para modificar esos clientes.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}
		$scope_employee_id = self::current_user_employee_id();
		if ( $status === 'restore' ) {
			if ( ! self::can_manage() ) {
				self::flash_notice( esc_html__( 'No tienes permisos para restaurar clientes.', 'agenda-lite' ), 'error' );
				wp_safe_redirect( $redirect_url );
				exit;
			}
			$restored_ids = self::restore_customer_email_keys( $emails, $scope_employee_id );
			self::flash_notice(
				! empty( $restored_ids ) ? esc_html__( 'Clientes restaurados.', 'agenda-lite' ) : esc_html__( 'No hubo clientes para restaurar.', 'agenda-lite' ),
				'success'
			);
			wp_safe_redirect( $redirect_url );
			exit;
		}
		if ( $status === 'delete_permanent' ) {
			if ( ! self::can_manage() ) {
				self::flash_notice( esc_html__( 'No tienes permisos para eliminar clientes.', 'agenda-lite' ), 'error' );
				wp_safe_redirect( $redirect_url );
				exit;
			}
			$deleted_ids = self::delete_customer_email_keys_permanently( $emails, $scope_employee_id );
			self::flash_notice(
				! empty( $deleted_ids ) ? esc_html__( 'Clientes eliminados permanentemente.', 'agenda-lite' ) : esc_html__( 'No hubo clientes para eliminar.', 'agenda-lite' ),
				'success'
			);
			wp_safe_redirect( $redirect_url );
			exit;
		}
		if ( $status === 'delete' ) {
			if ( ! self::can_manage() ) {
				self::flash_notice( esc_html__( 'No tienes permisos para eliminar clientes.', 'agenda-lite' ), 'error' );
				wp_safe_redirect( $redirect_url );
				exit;
			}
			$affected_ids = self::trash_customer_email_keys( $emails, $scope_employee_id );
			self::flash_notice(
				! empty( $affected_ids ) ? esc_html__( 'Clientes movidos a papelera.', 'agenda-lite' ) : esc_html__( 'No hubo clientes para mover a papelera.', 'agenda-lite' ),
				'success'
			);
			wp_safe_redirect( $redirect_url );
			exit;
		}
		wp_safe_redirect( $redirect_url );
		exit;
	}

	public static function empty_clients_trash() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_empty_clients_trash' );
		$scope_employee_id = self::current_user_employee_id();
		$emails            = Bookings::customer_email_keys( 'trash', $scope_employee_id );
		$deleted_ids       = self::delete_customer_email_keys_permanently( $emails, $scope_employee_id );
		if ( ! empty( $deleted_ids ) ) {
			self::flash_notice( esc_html__( 'Papelera de clientes vaciada.', 'agenda-lite' ), 'success' );
		} else {
			self::flash_notice( esc_html__( 'No había clientes en papelera.', 'agenda-lite' ), 'success' );
		}
		wp_safe_redirect( add_query_arg( array( 'view' => 'trash' ), Helpers::admin_url( 'clients' ) ) );
		exit;
	}

	public static function ajax_update_booking_time() {
		if ( ! self::can_access_staff_panel() ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Unauthorized', 'agenda-lite' ) ), 403 );
		}
		check_ajax_referer( 'litecal_update_booking', 'nonce' );
		$id               = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$start            = sanitize_text_field( wp_unslash( $_POST['start'] ?? '' ) );
		$end              = sanitize_text_field( wp_unslash( $_POST['end'] ?? '' ) );
		$mark_rescheduled = ! empty( $_POST['mark_rescheduled'] );
		if ( ! $id || empty( $start ) || empty( $end ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Invalid', 'agenda-lite' ) ), 400 );
		}
		$booking = Bookings::get( $id );
		if ( ! $booking ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Reserva no encontrada.', 'agenda-lite' ) ), 404 );
		}
		if ( ! self::can_access_booking( $booking ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'No autorizado.', 'agenda-lite' ) ), 403 );
		}

		$event = Events::get( (int) ( $booking->event_id ?? 0 ) );
		if ( ! $event ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Servicio no encontrado.', 'agenda-lite' ) ), 404 );
		}

		$tz       = Availability::resolve_timezone( $event, (int) ( $booking->employee_id ?? 0 ) );
		$start_dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $start, $tz );
		$end_dt   = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $end, $tz );
		if ( ! $start_dt || ! $end_dt ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Fecha u hora inválida.', 'agenda-lite' ) ), 400 );
		}
		if ( $end_dt <= $start_dt ) {
			wp_send_json_error( array( 'message' => esc_html__( 'El rango horario no es válido.', 'agenda-lite' ) ), 400 );
		}

		$start_date = wp_date( 'Y-m-d', $start_dt->getTimestamp(), $tz );
		$start_hm   = wp_date( 'H:i', $start_dt->getTimestamp(), $tz );
		$end_hm     = wp_date( 'H:i', $end_dt->getTimestamp(), $tz );
		$slots      = Availability::get_slots( $event, (int) ( $booking->employee_id ?? 0 ), $start_date, $id );
		$slot_ok    = false;
		foreach ( (array) $slots as $slot ) {
			if ( ( $slot['start'] ?? '' ) === $start_hm && ( $slot['end'] ?? '' ) === $end_hm && ( $slot['status'] ?? '' ) === 'available' ) {
				$slot_ok = true;
				break;
			}
		}
		if ( ! $slot_ok ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Ese horario ya está ocupado.', 'agenda-lite' ) ), 409 );
		}

		global $wpdb;
		$table       = $wpdb->prefix . 'litecal_bookings';
		$update_data = array(
			'start_datetime' => $start,
			'end_datetime'   => $end,
			'updated_at'     => current_time( 'mysql' ),
		);
		if ( $mark_rescheduled ) {
			$update_data['status'] = 'rescheduled';
		}
		$wpdb->update( $table, $update_data, array( 'id' => $id ) );

		$snapshot = Bookings::decode_snapshot( $booking );
		$changes  = array();
		if ( $booking->start_datetime !== $start ) {
			$changes['start_datetime']    = array(
				'from' => $booking->start_datetime,
				'to'   => $start,
			);
			$snapshot['booking']['start'] = $start;
		}
		if ( $booking->end_datetime !== $end ) {
			$changes['end_datetime']    = array(
				'from' => $booking->end_datetime,
				'to'   => $end,
			);
			$snapshot['booking']['end'] = $end;
		}
		if ( $mark_rescheduled && $booking->status !== 'rescheduled' ) {
			$changes['status'] = array(
				'from' => $booking->status,
				'to'   => 'rescheduled',
			);
		}
		if ( $changes ) {
			Bookings::update_snapshot(
				$id,
				$snapshot,
				array(
					'at'      => current_time( 'mysql' ),
					'by'      => get_current_user_id(),
					'changes' => $changes,
				)
			);
		}
		if ( $mark_rescheduled ) {
			\LiteCal\Rest\Rest::notify_booking_status( $id, 'rescheduled', true );
			\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking( $id, 'rescheduled' );
		}
		wp_send_json_success( array( 'status' => 'ok' ) );
	}
}
