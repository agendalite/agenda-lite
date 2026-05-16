<?php
/**
 * Customer helpers extracted from Admin.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

use LiteCal\Core\Bookings;
use LiteCal\Core\Clients;
use LiteCal\Core\Events;
use LiteCal\Rest\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CustomerService {

	private const LEGACY_HIDDEN_CUSTOMER_PENDING_RECONCILED_OPTION = 'litecal_hidden_customer_pending_reconciled_at';

	/**
	 * Runtime cache for customer abuse status lookups.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static $customer_abuse_status_runtime = array();

	public static function customer_name_parts_from_booking( $booking ) {
		$snapshot = array();
		$raw      = '';
		if ( is_object( $booking ) && property_exists( $booking, 'latest_snapshot' ) ) {
			$raw = (string) $booking->latest_snapshot;
		} elseif ( is_array( $booking ) && isset( $booking['latest_snapshot'] ) ) {
			$raw = (string) $booking['latest_snapshot'];
		} else {
			$snapshot = Bookings::decode_snapshot( $booking );
		}
		if ( $raw !== '' ) {
			$decoded = Bookings::decode_snapshot( array( 'snapshot' => $raw ) );
			if ( is_array( $decoded ) ) {
				$snapshot = $decoded;
			}
		}
		$first_name = trim( (string) ( $snapshot['booking']['first_name'] ?? '' ) );
		$last_name  = trim( (string) ( $snapshot['booking']['last_name'] ?? '' ) );
		if ( $first_name !== '' || $last_name !== '' ) {
			return array(
				'first_name' => $first_name,
				'last_name'  => $last_name,
			);
		}
		$name = trim( (string) ( $booking->latest_name ?? $booking->name ?? '' ) );
		if ( $name === '' ) {
			return array(
				'first_name' => '',
				'last_name'  => '',
			);
		}
		$parts = preg_split( '/\s+/', $name );
		if ( ! is_array( $parts ) || empty( $parts ) ) {
			return array(
				'first_name' => $name,
				'last_name'  => '',
			);
		}
		$first_name = (string) array_shift( $parts );
		$last_name  = trim( implode( ' ', $parts ) );
		return array(
			'first_name' => $first_name,
			'last_name'  => $last_name,
		);
	}

	public static function customer_history_button_html( $email_key, $count, $client_id = 0 ) {
		$ajax_url = add_query_arg(
			array(
				'action'    => 'litecal_customer_history',
				'nonce'     => wp_create_nonce( 'litecal_customer_history' ),
				'email'     => (string) $email_key,
				'client_id' => max( 0, (int) $client_id ),
			),
			admin_url( 'admin-ajax.php' )
		);
		$count    = max( 0, (int) $count );
		$label    = sprintf(
			/* translators: %d: customer bookings count. */
			_n( '%d reserva', '%d reservas', $count, 'agenda-lite' ),
			$count
		);
		return '<button type="button" class="button button-link lc-customer-history-btn" data-lc-customer-history="' . esc_attr( $ajax_url ) . '">' . esc_html( $label ) . '</button>';
	}

	public static function customer_abuse_status_meta( $email_key, $include_history = false, ?callable $status_fetcher = null ) {
		$email_key = Bookings::normalize_email_key( $email_key );
		if ( $email_key === '' ) {
			return array(
				'key'    => 'normal',
				'label'  => __( 'Normal', 'agenda-lite' ),
				'class'  => 'is-success',
				'status' => array(),
			);
		}
		$cache_key = $email_key . '|' . ( ! empty( $include_history ) ? '1' : '0' );
		if ( isset( self::$customer_abuse_status_runtime[ $cache_key ] ) && is_array( self::$customer_abuse_status_runtime[ $cache_key ] ) ) {
			$status = self::$customer_abuse_status_runtime[ $cache_key ];
		} else {
			if ( $status_fetcher ) {
				$status = $status_fetcher( $email_key, $include_history );
			} else {
				$status = Rest::booking_abuse_status_for_email( $email_key, $include_history );
			}
			self::$customer_abuse_status_runtime[ $cache_key ] = is_array( $status ) ? $status : array();
		}
		if ( ! empty( $status['manual_blocked'] ) ) {
			return array(
				'key'    => 'blocked_manual',
				'label'  => __( 'Bloqueado manual', 'agenda-lite' ),
				'class'  => 'is-danger',
				'status' => $status,
			);
		}
		if ( ! empty( $status['is_blocked'] ) ) {
			return array(
				'key'    => 'blocked_preventive',
				'label'  => __( 'Bloqueo temporal', 'agenda-lite' ),
				'class'  => 'is-warning',
				'status' => $status,
			);
		}
		return array(
			'key'    => 'normal',
			'label'  => __( 'Normal', 'agenda-lite' ),
			'class'  => 'is-success',
			'status' => $status,
		);
	}

	public static function customer_email_keys_by_abuse_filter( $filter, $scope_employee_id = 0, ?callable $abuse_meta_fetcher = null ) {
		$filter            = sanitize_key( (string) $filter );
		$scope_employee_id = max( 0, (int) $scope_employee_id );
		if ( ! in_array( $filter, array( 'blocked_any', 'blocked_preventive', 'blocked_manual' ), true ) ) {
			return array();
		}
		$emails = Bookings::customer_email_keys( 'active', $scope_employee_id );
		$result = array();
		foreach ( $emails as $email_key ) {
			$meta = $abuse_meta_fetcher
				? $abuse_meta_fetcher( $email_key, true )
				: self::customer_abuse_status_meta( $email_key, true );
			$key  = sanitize_key( (string) ( $meta['key'] ?? 'normal' ) );
			$hit  = false;
			if ( $filter === 'blocked_any' ) {
				$hit = in_array( $key, array( 'blocked_preventive', 'blocked_manual' ), true );
			} elseif ( $filter === 'blocked_preventive' ) {
				$hit = $key === 'blocked_preventive';
			} elseif ( $filter === 'blocked_manual' ) {
				$hit = $key === 'blocked_manual';
			}
			if ( $hit ) {
				$result[] = Bookings::normalize_email_key( $email_key );
			}
		}
		return array_values( array_unique( array_filter( $result ) ) );
	}

	public static function grid_customer_row( $customer, $trash_view = false, array $helpers = array() ) {
		$format_date_short          = $helpers['format_date_short'] ?? static function ( $value ) {
			return (string) $value;
		};
		$format_time_short          = $helpers['format_time_short'] ?? static function ( $value ) {
			return (string) $value;
		};
		$customer_history_button    = $helpers['customer_history_button_html'] ?? static function ( $email, $count, $client_id = 0 ) {
			return self::customer_history_button_html( $email, $count, $client_id );
		};
		$customer_abuse_status_meta = $helpers['customer_abuse_status_meta'] ?? static function ( $email, $include_history ) {
			return self::customer_abuse_status_meta( $email, $include_history );
		};
		$can_manage                 = ! empty( $helpers['can_manage'] );
		$is_booking_manager_user    = ! empty( $helpers['is_booking_manager_user'] );

		$email_key       = (string) ( $customer->email_key ?? '' );
		$client_id       = max( 0, (int) ( $customer->client_id ?? 0 ) );
		$parts           = self::customer_name_parts_from_booking( $customer );
		$first_name      = $parts['first_name'];
		$last_name       = $parts['last_name'];
		$email           = (string) ( $customer->latest_email ?? $email_key );
		$phone           = (string) ( $customer->latest_phone ?? '' );
		$total_bookings  = max( 0, (int) ( $customer->total_bookings ?? 0 ) );
		$last_booking_at = (string) ( $customer->last_booking_at ?? '' );
		$last_date_label = $last_booking_at ? $format_date_short( $last_booking_at ) : '-';
		$last_time_label = $last_booking_at ? $format_time_short( $last_booking_at ) : '-';
		$last_order      = $last_booking_at ? substr( $last_booking_at, 0, 19 ) : '';
		$abuse_meta      = $customer_abuse_status_meta( $email_key, true );
		$clinical_cell   = '<div class="lc-cell-center">—</div>';
		if ( ! $trash_view
			&& class_exists( '\LiteCal\Modules\Clinical\ClinicalModule' )
			&& method_exists( '\LiteCal\Modules\Clinical\ClinicalModule', 'integration_enabled' )
			&& \LiteCal\Modules\Clinical\ClinicalModule::integration_enabled()
			&& method_exists( '\LiteCal\Modules\Clinical\ClinicalModule', 'can_access_patient_workspace' )
			&& \LiteCal\Modules\Clinical\ClinicalModule::can_access_patient_workspace()
			&& method_exists( '\LiteCal\Modules\Clinical\ClinicalModule', 'admin_patient_page_url' ) ) {
			if ( $client_id <= 0 && method_exists( '\LiteCal\Modules\Clinical\ClinicalModule', 'resolve_client_id_by_email' ) ) {
				$client_id = (int) \LiteCal\Modules\Clinical\ClinicalModule::resolve_client_id_by_email( $email_key );
			}
			if ( $client_id > 0 && method_exists( '\LiteCal\Modules\Clinical\ClinicalModule', 'patient_clinical_action' ) ) {
				$clinical_action = \LiteCal\Modules\Clinical\ClinicalModule::patient_clinical_action( $client_id );
				$clinical_url    = (string) ( $clinical_action['url'] ?? '' );
				if ( $clinical_url !== '' ) {
					$has_profile = ! empty( $clinical_action['has_profile'] );
					$label       = (string) ( $clinical_action['label'] ?? ( $has_profile ? __( 'Abrir ficha clínica', 'agenda-lite' ) : __( 'Crear o vincular ficha clínica', 'agenda-lite' ) ) );
					$icon        = sanitize_html_class( (string) ( $clinical_action['icon'] ?? ( $has_profile ? 'ri-heart-pulse-line' : 'ri-file-add-line' ) ) );
					$extra_class = $has_profile ? 'lc-icon-btn-clinical' : 'lc-icon-btn-clinical-create';
					$clinical_cell = '<div class="lc-cell-center"><a class="button lc-icon-btn ' . esc_attr( $extra_class ) . '" href="' . esc_url( $clinical_url ) . '" aria-label="' . esc_attr( $label ) . '" title="' . esc_attr( $label ) . '"><i class="' . esc_attr( $icon ) . '"></i></a></div>';
				}
			} else {
				$clinical_url = $client_id > 0 ? (string) \LiteCal\Modules\Clinical\ClinicalModule::admin_patient_page_url( $client_id ) : '';
				if ( $clinical_url !== '' ) {
					$clinical_cell = '<div class="lc-cell-center"><a class="button lc-icon-btn lc-icon-btn-clinical" href="' . esc_url( $clinical_url ) . '" aria-label="' . esc_attr__( 'Abrir ficha clínica', 'agenda-lite' ) . '" title="' . esc_attr__( 'Abrir ficha clínica', 'agenda-lite' ) . '"><i class="ri-heart-pulse-line"></i></a></div>';
				}
			}
		}

		$last_booking_col = '<span class="lc-date-cell" data-order="' . esc_attr( $last_order ) . '">' .
			esc_html( $last_date_label ) .
			'<small class="lc-subtime-cell">' . esc_html( $last_time_label ) . '</small>' .
			'</span>';

		$staff_limited = ! $can_manage && $is_booking_manager_user;
		$delete_cell   = '';
		if ( $staff_limited ) {
			$delete_cell = '';
		} elseif ( $trash_view ) {
			$restore_nonce = wp_create_nonce( 'litecal_bulk_update_clients' );
			$delete_nonce  = wp_create_nonce( 'litecal_bulk_update_clients' );
			$restore_form  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lc-inline-form">'
				. '<input type="hidden" name="_wpnonce" value="' . esc_attr( $restore_nonce ) . '">'
				. '<input type="hidden" name="action" value="litecal_bulk_update_clients">'
				. '<input type="hidden" name="redirect" value="clients">'
				. '<input type="hidden" name="redirect_view" value="trash">'
				. '<input type="hidden" name="ids" value="' . esc_attr( $email_key ) . '">'
				. '<input type="hidden" name="bulk_status" value="restore">'
				. '<button class="button lc-icon-btn lc-icon-btn-restore" type="submit" aria-label="' . esc_attr__( 'Restaurar cliente', 'agenda-lite' ) . '" title="' . esc_attr__( 'Restaurar cliente', 'agenda-lite' ) . '"><i class="ri-restart-line"></i></button>'
				. '</form>';
			$delete_form   = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lc-inline-form" data-lc-confirm-delete data-lc-confirm-title="' . esc_attr__( '¿Eliminar permanentemente este cliente?', 'agenda-lite' ) . '" data-lc-confirm-text="' . esc_attr__( 'El cliente se quitará del historial de clientes y sus reservas futuras activas se cancelarán para liberar agenda. Esta acción no se puede deshacer.', 'agenda-lite' ) . '" data-lc-confirm-yes="' . esc_attr__( 'Eliminar permanentemente', 'agenda-lite' ) . '" data-lc-confirm-class="button button-link-delete">'
				. '<input type="hidden" name="_wpnonce" value="' . esc_attr( $delete_nonce ) . '">'
				. '<input type="hidden" name="action" value="litecal_bulk_update_clients">'
				. '<input type="hidden" name="redirect" value="clients">'
				. '<input type="hidden" name="redirect_view" value="trash">'
				. '<input type="hidden" name="ids" value="' . esc_attr( $email_key ) . '">'
				. '<input type="hidden" name="bulk_status" value="delete_permanent">'
				. '<button class="button lc-icon-btn lc-icon-btn-delete" type="submit" aria-label="' . esc_attr__( 'Eliminar permanentemente', 'agenda-lite' ) . '" title="' . esc_attr__( 'Eliminar permanentemente', 'agenda-lite' ) . '"><i class="ri-delete-bin-line"></i></button>'
				. '</form>';
			$delete_cell   = '<div class="lc-inline-actions">' . $restore_form . $delete_form . '</div>';
		} else {
			$delete_cell = '<button class="button button-link-delete lc-icon-btn lc-icon-btn-delete" type="button" data-lc-delete-id="' . esc_attr( $email_key ) . '" aria-label="' . esc_attr__( 'Mover cliente a papelera', 'agenda-lite' ) . '"><i class="ri-delete-bin-line"></i></button>';
		}

		return array(
			'id_raw'         => $email_key,
			'first_name'     => '<span class="lc-ellipsis">' . esc_html( $first_name !== '' ? $first_name : '—' ) . '</span>',
			'last_name'      => '<span class="lc-ellipsis">' . esc_html( $last_name !== '' ? $last_name : '—' ) . '</span>',
			'email'          => '<span class="lc-ellipsis">' . esc_html( $email !== '' ? $email : '—' ) . '</span>',
			'phone'          => '<span class="lc-ellipsis">' . esc_html( $phone !== '' ? $phone : '—' ) . '</span>',
			'abuse_status'   => '<div class="lc-cell-center"><span class="lc-badge ' . esc_attr( (string) ( $abuse_meta['class'] ?? 'is-muted' ) ) . '">' . esc_html( (string) ( $abuse_meta['label'] ?? __( 'Normal', 'agenda-lite' ) ) ) . '</span></div>',
			'total_bookings' => '<div class="lc-cell-center">' . $customer_history_button( $email_key, $total_bookings, $client_id ) . '</div>',
			'last_booking'   => $last_booking_col,
			'clinical'       => $clinical_cell,
			'delete'         => $delete_cell !== '' ? '<div class="lc-cell-center">' . $delete_cell . '</div>' : '',
		);
	}

	public static function customer_history_html( $email_key, $scope_employee_id = 0, array $helpers = array(), $client_id = 0 ) {
		$name_parts_from_booking    = $helpers['customer_name_parts_from_booking'] ?? static function ( $booking ) {
			return self::customer_name_parts_from_booking( $booking );
		};
		$customer_abuse_status_meta = $helpers['customer_abuse_status_meta'] ?? static function ( $email, $include_history ) {
			return self::customer_abuse_status_meta( $email, $include_history );
		};
		$status_label               = $helpers['status_label'] ?? static function ( $status ) {
			return (string) $status;
		};
		$booking_status_dot_class   = $helpers['booking_status_dot_class'] ?? static function () {
			return 'is-pending';
		};
		$format_date_short          = $helpers['format_date_short'] ?? static function ( $value ) {
			return (string) $value;
		};
		$format_time_short          = $helpers['format_time_short'] ?? static function ( $value ) {
			return (string) $value;
		};
		$is_customer_removed        = $helpers['is_customer_removed_email_key'] ?? static function () {
			return false;
		};
		$can_manage                 = ! empty( $helpers['can_manage'] );

		$email_key = Bookings::normalize_email_key( $email_key );
		$client_id = max( 0, (int) $client_id );
		if ( $email_key === '' && $client_id <= 0 ) {
			return array(
				'title' => __( 'Historial del cliente', 'agenda-lite' ),
				'html'  => '<div class="lc-empty-state"><div>' . esc_html__( 'Cliente no encontrado.', 'agenda-lite' ) . '</div></div>',
			);
		}

		$rows = $client_id > 0
			? Bookings::customer_history_by_client_id( $client_id, $scope_employee_id, true )
			: Bookings::customer_history( $email_key, $scope_employee_id, true );
		if ( empty( $rows ) ) {
			return array(
				'title' => __( 'Historial del cliente', 'agenda-lite' ),
				'html'  => '<div class="lc-empty-state"><div>' . esc_html__( 'No hay historial para este cliente.', 'agenda-lite' ) . '</div></div>',
			);
		}

		$latest            = $rows[0];
		$client_profile    = $client_id > 0 ? Clients::get( $client_id ) : null;
		$linked_email_keys = array();
		$linked_phone_keys = array();
		foreach ( (array) $rows as $row ) {
			$row_email_key = Bookings::normalize_email_key( (string) ( $row->email ?? '' ) );
			if ( $row_email_key !== '' ) {
				$linked_email_keys[] = $row_email_key;
			}
			$row_phone_key = Clients::normalize_phone( (string) ( $row->phone ?? '' ) );
			if ( $row_phone_key !== '' ) {
				$linked_phone_keys[] = $row_phone_key;
			}
		}
		$linked_email_keys = array_values( array_unique( array_filter( $linked_email_keys ) ) );
		$linked_phone_keys = array_values( array_unique( array_filter( $linked_phone_keys ) ) );
		$canonical_email   = is_array( $client_profile ) ? Bookings::normalize_email_key( (string) ( $client_profile['canonical_email'] ?? '' ) ) : '';
		if ( $canonical_email !== '' ) {
			$email_key = $canonical_email;
		} elseif ( $email_key === '' && ! empty( $linked_email_keys ) ) {
			$email_key = (string) $linked_email_keys[0];
		}
		if ( $email_key !== '' ) {
			$linked_email_keys = array_values( array_unique( array_merge( array( $email_key ), $linked_email_keys ) ) );
		}
		$parts        = $name_parts_from_booking( $latest );
		$profile_name = is_array( $client_profile ) ? trim( (string) ( $client_profile['full_name'] ?? '' ) ) : '';
		$display_name = $profile_name !== '' ? $profile_name : trim( $parts['first_name'] . ' ' . $parts['last_name'] );
		$display_name = $display_name !== '' ? $display_name : trim( (string) ( $latest->name ?? $latest->email ?? $email_key ) );
		$profile_phone = is_array( $client_profile ) ? trim( (string) ( $client_profile['canonical_phone'] ?? '' ) ) : '';
		$display_phone = $profile_phone !== '' ? $profile_phone : trim( (string) ( $latest->phone ?? '' ) );
		$canonical_phone = Clients::normalize_phone( $display_phone );
		if ( $canonical_phone !== '' ) {
			$linked_phone_keys = array_values( array_unique( array_merge( array( $canonical_phone ), $linked_phone_keys ) ) );
		}
		$history_markup = '';
		$abuse_meta     = $customer_abuse_status_meta( $email_key, true );
		foreach ( $linked_email_keys as $linked_email_key ) {
			$linked_meta = $customer_abuse_status_meta( $linked_email_key, true );
			$linked_key  = sanitize_key( (string) ( $linked_meta['key'] ?? 'normal' ) );
			$current_key = sanitize_key( (string) ( $abuse_meta['key'] ?? 'normal' ) );
			if ( $linked_key === 'blocked_manual' || ( $linked_key === 'blocked_preventive' && $current_key !== 'blocked_manual' ) ) {
				$abuse_meta = $linked_meta;
			}
		}
		$abuse_status      = is_array( $abuse_meta['status'] ?? null ) ? $abuse_meta['status'] : array();
		$is_manual_blocked = ! empty( $abuse_status['manual_blocked'] );
		$abuse_key         = sanitize_key( (string) ( $abuse_meta['key'] ?? 'normal' ) );
		$show_unlock       = in_array( $abuse_key, array( 'blocked_preventive', 'blocked_manual' ), true ) || $is_manual_blocked;
		$deleted_count     = 0;
		$unlock_url        = add_query_arg(
			array(
				'action'    => 'litecal_customer_unlock_abuse',
				'nonce'     => wp_create_nonce( 'litecal_customer_unlock_abuse' ),
				'email'     => (string) $email_key,
				'client_id' => (int) $client_id,
			),
			admin_url( 'admin-ajax.php' )
		);
		$block_url         = add_query_arg(
			array(
				'action'    => 'litecal_customer_block_abuse',
				'nonce'     => wp_create_nonce( 'litecal_customer_block_abuse' ),
				'email'     => (string) $email_key,
				'client_id' => (int) $client_id,
				'block'     => 1,
			),
			admin_url( 'admin-ajax.php' )
		);

		foreach ( $rows as $booking ) {
			$snapshot       = Bookings::decode_snapshot( $booking );
			$event_exists   = Events::get( (int) ( $booking->event_id ?? 0 ) );
			$event_title    = trim( (string) ( $snapshot['event']['title'] ?? $booking->event_title ?? '' ) );
			$event_title    = $event_title !== '' ? $event_title : __( 'Servicio eliminado', 'agenda-lite' );
			$status_raw     = sanitize_key( (string) ( $booking->status ?? '' ) );
			$status_label_s = $status_label( $status_raw, 'booking' );
			$attendance_raw = sanitize_key( (string) ( $booking->attendance_status ?? 'unrecorded' ) );
			$status_dot     = $booking_status_dot_class( $status_raw );
			$booking_time   = (string) ( $booking->start_datetime ?? $booking->created_at ?? '' );
			$date_label     = $booking_time ? $format_date_short( $booking_time ) : '—';
			$time_label     = $booking_time ? $format_time_short( $booking_time ) : '—';
			$booking_date   = $booking_time ? substr( $booking_time, 0, 10 ) : '';
			$is_deleted     = $status_raw === 'deleted';
			$client_deleted = $is_customer_removed( $booking->email ?? '' );
			$item_classes   = 'lc-cal-popover-list-item lc-customer-history-link';
			$line_classes   = 'lc-cal-line';
			$title_classes  = 'lc-cal-line-title';
			$meta_notes     = array( $date_label . ' · ' . $status_label_s );
			if ( $attendance_raw !== '' && $attendance_raw !== 'unrecorded' ) {
				$attendance_labels = array(
					'confirmed' => __( 'Confirmada por paciente', 'agenda-lite' ),
					'attended'  => __( 'Asistió', 'agenda-lite' ),
					'no_show'   => __( 'No asistió', 'agenda-lite' ),
				);
				$meta_notes[] = $attendance_labels[ $attendance_raw ] ?? __( 'Asistencia registrada', 'agenda-lite' );
			}
			if ( $client_deleted ) {
				$meta_notes[] = __( 'Cliente eliminado', 'agenda-lite' );
			}
			if ( ! $event_exists ) {
				$meta_notes[] = __( 'Servicio eliminado del sistema', 'agenda-lite' );
			}
			if ( $is_deleted ) {
				++$deleted_count;
				$item_classes  .= ' is-disabled';
				$line_classes  .= ' is-deleted';
				$title_classes .= ' is-deleted';
				$meta_notes[]   = __( 'Reserva eliminada', 'agenda-lite' );
			}

			$line_html = '<span class="' . esc_attr( $line_classes ) . '">'
				. '<span class="lc-cal-status-dot ' . esc_attr( $status_dot ) . '"></span>'
				. '<span class="lc-cal-line-time">' . esc_html( $time_label ) . '</span>'
				. '<span class="' . esc_attr( $title_classes ) . '">' . esc_html( $event_title ) . '</span>'
				. '</span>';

			if ( ! empty( $meta_notes ) ) {
				$line_html .= '<span class="lc-customer-history-link-notes">' . esc_html( implode( ' · ', $meta_notes ) ) . '</span>';
			}

			if ( $is_deleted || empty( $booking_date ) ) {
				$history_markup .= '<span class="' . esc_attr( $item_classes ) . '" aria-disabled="true">' . $line_html . '</span>';
				continue;
			}

			$calendar_url = add_query_arg(
				array(
					'page'          => 'litecal-dashboard',
					'booking_id'    => (int) ( $booking->id ?? 0 ),
					'calendar_date' => $booking_date,
				),
				admin_url( 'admin.php' )
			);

			$history_markup .= '<a class="' . esc_attr( $item_classes ) . '" href="' . esc_url( $calendar_url ) . '" data-lc-customer-booking-link>' . $line_html . '</a>';
		}

		$actions_html  = '';
		$actions_html .= '<div class="lc-customer-history-actions">';
		if ( $can_manage && $deleted_count > 0 ) {
			$clear_deleted_url = add_query_arg(
				array(
					'action' => 'litecal_customer_clear_deleted_history',
					'nonce'  => wp_create_nonce( 'litecal_customer_clear_deleted_history' ),
					'email'  => (string) $email_key,
				),
				admin_url( 'admin-ajax.php' )
			);
			$actions_html     .= '<button type="button" class="button lc-customer-history-clear-btn" data-lc-customer-clear-deleted="' . esc_attr( $clear_deleted_url ) . '">' . esc_html__( 'Limpiar historial de reservas eliminadas', 'agenda-lite' ) . '</button>';
		}
		if ( ! $is_manual_blocked ) {
			$actions_html .= '<button type="button" class="button button-link-delete lc-customer-history-block-btn" data-lc-customer-block="' . esc_attr( $block_url ) . '">' . esc_html__( 'Bloquear cliente (manual)', 'agenda-lite' ) . '</button>';
		}
		if ( $show_unlock ) {
			$actions_html .= '<button type="button" class="button lc-customer-history-unlock-btn" data-lc-customer-unlock="' . esc_attr( $unlock_url ) . '">' . esc_html__( 'Desbloquear cliente', 'agenda-lite' ) . '</button>';
		}
		if ( $is_manual_blocked ) {
			$actions_html .= '<small>' . esc_html__( 'Bloqueo manual activo. El cliente no podrá crear reservas hasta ser desbloqueado.', 'agenda-lite' ) . '</small>';
		} elseif ( $client_id > 0 && count( $linked_email_keys ) > 1 ) {
			$actions_html .= '<small>' . esc_html__( 'La acción se aplicará solo al correo seleccionado en este historial.', 'agenda-lite' ) . '</small>';
		}
		$actions_html .= '</div>';
		$linked_email_count = count( $linked_email_keys );
		$linked_phone_count = count( $linked_phone_keys );
		$identity_html      = '';
		if ( $can_manage && $client_id > 0 && ( $linked_email_count > 1 || $linked_phone_count > 1 ) ) {
			$identity_html .= '<div class="lc-customer-history-identity">';
			if ( $linked_email_count > 1 ) {
				$identity_html .= '<details class="lc-customer-history-identity-group"><summary><span><i class="ri-links-line" aria-hidden="true"></i> ' . esc_html__( 'Correos vinculados', 'agenda-lite' ) . '</span><small>' . esc_html(
					sprintf(
						/* translators: %d: linked email count. */
						_n( '%d correo', '%d correos', $linked_email_count, 'agenda-lite' ),
						$linked_email_count
					)
				) . '</small></summary><div class="lc-customer-history-identity-rows">';
				foreach ( $linked_email_keys as $linked_email_key ) {
					$is_primary_email = $linked_email_key === $email_key;
					$primary_url      = add_query_arg(
						array(
							'action'    => 'litecal_customer_set_primary_contact',
							'nonce'     => wp_create_nonce( 'litecal_customer_set_primary_contact' ),
							'client_id' => (int) $client_id,
							'type'      => 'email',
							'value'     => $linked_email_key,
							'email'     => (string) $email_key,
						),
						admin_url( 'admin-ajax.php' )
					);
					$primary_post_url = add_query_arg(
						array(
							'action'    => 'litecal_customer_set_primary_contact',
							'nonce'     => wp_create_nonce( 'litecal_customer_set_primary_contact' ),
							'client_id' => (int) $client_id,
							'type'      => 'email',
							'value'     => $linked_email_key,
							'email'     => (string) $email_key,
						),
						admin_url( 'admin-post.php' )
					);
					$confirm_text   = sprintf(
						/* translators: %s: email address. */
						__( '¿Marcar %s como correo principal del cliente?', 'agenda-lite' ),
						$linked_email_key
					);
					$unlink_url     = add_query_arg(
						array(
							'action'    => 'litecal_customer_unlink_contact',
							'nonce'     => wp_create_nonce( 'litecal_customer_unlink_contact' ),
							'client_id' => (int) $client_id,
							'type'      => 'email',
							'value'     => $linked_email_key,
							'email'     => (string) $email_key,
						),
						admin_url( 'admin-ajax.php' )
					);
					$unlink_post_url = add_query_arg(
						array(
							'action'    => 'litecal_customer_unlink_contact',
							'nonce'     => wp_create_nonce( 'litecal_customer_unlink_contact' ),
							'client_id' => (int) $client_id,
							'type'      => 'email',
							'value'     => $linked_email_key,
							'email'     => (string) $email_key,
						),
						admin_url( 'admin-post.php' )
					);
					$unlink_confirm_text = sprintf(
						/* translators: %s: email address. */
						__( '¿Desvincular %s de este cliente? Sus reservas se moverán a otro cliente separado. No se elimina historial.', 'agenda-lite' ),
						$linked_email_key
					);
					$identity_html .= '<div class="lc-customer-history-identity-row' . ( $is_primary_email ? ' is-primary' : '' ) . '" style="display:grid;grid-template-columns:28px minmax(0,1fr)auto auto;align-items:center;gap:8px;min-height:34px;padding:6px 8px;border:1px solid ' . ( $is_primary_email ? '#fde68a' : '#e5e7eb' ) . ';border-radius:9px;background:' . ( $is_primary_email ? '#fffbeb' : '#f8fafc' ) . ';">';
					$identity_html .= $is_primary_email
						? '<span class="lc-primary-star is-primary" style="display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;border:1px solid #facc15;border-radius:999px;background:#fef3c7;color:#d97706;font-size:16px;line-height:1;" title="' . esc_attr__( 'Correo principal', 'agenda-lite' ) . '" aria-label="' . esc_attr__( 'Correo principal', 'agenda-lite' ) . '">★</span>'
						: '<a href="' . esc_url( $primary_post_url ) . '" class="lc-primary-star" data-lc-customer-primary-contact="' . esc_attr( $primary_url ) . '" data-lc-confirm="' . esc_attr( $confirm_text ) . '" style="display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;border:1px solid #cbd5e1;border-radius:999px;background:#fff;color:#94a3b8;font-size:16px;line-height:1;text-decoration:none;" title="' . esc_attr__( 'Marcar como correo principal', 'agenda-lite' ) . '" aria-label="' . esc_attr__( 'Marcar como correo principal', 'agenda-lite' ) . '">☆</a>';
					$identity_html .= '<span class="lc-customer-history-identity-value" style="min-width:0;overflow:hidden;color:#0f172a;font-size:13px;font-weight:600;text-overflow:ellipsis;white-space:nowrap;">' . esc_html( $linked_email_key ) . '</span>';
					$identity_html .= $is_primary_email
						? '<span class="lc-primary-label" style="display:inline-flex;align-items:center;justify-content:center;min-height:22px;padding:2px 8px;border-radius:999px;background:#dcfce7;color:#15803d;font-size:11px;font-weight:700;white-space:nowrap;">' . esc_html__( 'Principal', 'agenda-lite' ) . '</span>'
						: '<span class="lc-primary-hint" style="display:inline-flex;align-items:center;justify-content:center;min-height:22px;padding:2px 8px;border-radius:999px;background:#f1f5f9;color:#64748b;font-size:11px;font-weight:700;white-space:nowrap;">' . esc_html__( 'Alternativo', 'agenda-lite' ) . '</span>';
					$identity_html .= $is_primary_email
						? '<span aria-hidden="true"></span>'
						: '<a href="' . esc_url( $unlink_post_url ) . '" class="lc-customer-history-unlink-contact" data-lc-customer-unlink-contact="' . esc_attr( $unlink_url ) . '" data-lc-confirm="' . esc_attr( $unlink_confirm_text ) . '" style="display:inline-flex;align-items:center;justify-content:center;min-height:24px;padding:2px 8px;border:1px solid #fecaca;border-radius:999px;background:#fff;color:#dc2626;font-size:11px;font-weight:700;text-decoration:none;white-space:nowrap;">' . esc_html__( 'Desvincular', 'agenda-lite' ) . '</a>';
					$identity_html .= '</div>';
				}
				$identity_html .= '</div></details>';
			}
			if ( $linked_phone_count > 1 ) {
				$identity_html .= '<details class="lc-customer-history-identity-group"><summary><span><i class="ri-phone-find-line" aria-hidden="true"></i> ' . esc_html__( 'Teléfonos vinculados', 'agenda-lite' ) . '</span><small>' . esc_html(
					sprintf(
						/* translators: %d: linked phone count. */
						_n( '%d teléfono', '%d teléfonos', $linked_phone_count, 'agenda-lite' ),
						$linked_phone_count
					)
				) . '</small></summary><div class="lc-customer-history-identity-rows">';
				foreach ( $linked_phone_keys as $linked_phone_key ) {
					$is_primary_phone = $linked_phone_key === $canonical_phone;
					$primary_url      = add_query_arg(
						array(
							'action'    => 'litecal_customer_set_primary_contact',
							'nonce'     => wp_create_nonce( 'litecal_customer_set_primary_contact' ),
							'client_id' => (int) $client_id,
							'type'      => 'phone',
							'value'     => $linked_phone_key,
							'email'     => (string) $email_key,
						),
						admin_url( 'admin-ajax.php' )
					);
					$primary_post_url = add_query_arg(
						array(
							'action'    => 'litecal_customer_set_primary_contact',
							'nonce'     => wp_create_nonce( 'litecal_customer_set_primary_contact' ),
							'client_id' => (int) $client_id,
							'type'      => 'phone',
							'value'     => $linked_phone_key,
							'email'     => (string) $email_key,
						),
						admin_url( 'admin-post.php' )
					);
					$confirm_text   = sprintf(
						/* translators: %s: phone number. */
						__( '¿Marcar %s como teléfono principal del cliente?', 'agenda-lite' ),
						$linked_phone_key
					);
					$unlink_url     = add_query_arg(
						array(
							'action'    => 'litecal_customer_unlink_contact',
							'nonce'     => wp_create_nonce( 'litecal_customer_unlink_contact' ),
							'client_id' => (int) $client_id,
							'type'      => 'phone',
							'value'     => $linked_phone_key,
							'email'     => (string) $email_key,
						),
						admin_url( 'admin-ajax.php' )
					);
					$unlink_post_url = add_query_arg(
						array(
							'action'    => 'litecal_customer_unlink_contact',
							'nonce'     => wp_create_nonce( 'litecal_customer_unlink_contact' ),
							'client_id' => (int) $client_id,
							'type'      => 'phone',
							'value'     => $linked_phone_key,
							'email'     => (string) $email_key,
						),
						admin_url( 'admin-post.php' )
					);
					$unlink_confirm_text = sprintf(
						/* translators: %s: phone number. */
						__( '¿Desvincular %s de este cliente? Sus reservas se moverán a otro cliente separado. No se elimina historial.', 'agenda-lite' ),
						$linked_phone_key
					);
					$identity_html .= '<div class="lc-customer-history-identity-row' . ( $is_primary_phone ? ' is-primary' : '' ) . '" style="display:grid;grid-template-columns:28px minmax(0,1fr)auto auto;align-items:center;gap:8px;min-height:34px;padding:6px 8px;border:1px solid ' . ( $is_primary_phone ? '#fde68a' : '#e5e7eb' ) . ';border-radius:9px;background:' . ( $is_primary_phone ? '#fffbeb' : '#f8fafc' ) . ';">';
					$identity_html .= $is_primary_phone
						? '<span class="lc-primary-star is-primary" style="display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;border:1px solid #facc15;border-radius:999px;background:#fef3c7;color:#d97706;font-size:16px;line-height:1;" title="' . esc_attr__( 'Teléfono principal', 'agenda-lite' ) . '" aria-label="' . esc_attr__( 'Teléfono principal', 'agenda-lite' ) . '">★</span>'
						: '<a href="' . esc_url( $primary_post_url ) . '" class="lc-primary-star" data-lc-customer-primary-contact="' . esc_attr( $primary_url ) . '" data-lc-confirm="' . esc_attr( $confirm_text ) . '" style="display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;border:1px solid #cbd5e1;border-radius:999px;background:#fff;color:#94a3b8;font-size:16px;line-height:1;text-decoration:none;" title="' . esc_attr__( 'Marcar como teléfono principal', 'agenda-lite' ) . '" aria-label="' . esc_attr__( 'Marcar como teléfono principal', 'agenda-lite' ) . '">☆</a>';
					$identity_html .= '<span class="lc-customer-history-identity-value" style="min-width:0;overflow:hidden;color:#0f172a;font-size:13px;font-weight:600;text-overflow:ellipsis;white-space:nowrap;">' . esc_html( $linked_phone_key ) . '</span>';
					$identity_html .= $is_primary_phone
						? '<span class="lc-primary-label" style="display:inline-flex;align-items:center;justify-content:center;min-height:22px;padding:2px 8px;border-radius:999px;background:#dcfce7;color:#15803d;font-size:11px;font-weight:700;white-space:nowrap;">' . esc_html__( 'Principal', 'agenda-lite' ) . '</span>'
						: '<span class="lc-primary-hint" style="display:inline-flex;align-items:center;justify-content:center;min-height:22px;padding:2px 8px;border-radius:999px;background:#f1f5f9;color:#64748b;font-size:11px;font-weight:700;white-space:nowrap;">' . esc_html__( 'Alternativo', 'agenda-lite' ) . '</span>';
					$identity_html .= $is_primary_phone
						? '<span aria-hidden="true"></span>'
						: '<a href="' . esc_url( $unlink_post_url ) . '" class="lc-customer-history-unlink-contact" data-lc-customer-unlink-contact="' . esc_attr( $unlink_url ) . '" data-lc-confirm="' . esc_attr( $unlink_confirm_text ) . '" style="display:inline-flex;align-items:center;justify-content:center;min-height:24px;padding:2px 8px;border:1px solid #fecaca;border-radius:999px;background:#fff;color:#dc2626;font-size:11px;font-weight:700;text-decoration:none;white-space:nowrap;">' . esc_html__( 'Desvincular', 'agenda-lite' ) . '</a>';
					$identity_html .= '</div>';
				}
				$identity_html .= '</div></details>';
			}
			$identity_html .= '</div>';
		}

		$summary = '<div class="lc-customer-history-summary">'
			. '<div class="lc-customer-history-summary-head">'
			. '<div class="lc-customer-history-summary-name-wrap">'
			. '<div class="lc-customer-history-summary-name">' . esc_html( $display_name ) . '</div>'
			. '<div class="lc-customer-history-summary-count">' . esc_html(
				sprintf(
					/* translators: %d: bookings count. */
					_n( '%d reserva registrada', '%d reservas registradas', count( $rows ), 'agenda-lite' ),
					count( $rows )
				)
			) . '</div>'
			. '</div>'
			. '</div>'
			. '<div class="lc-customer-history-summary-meta">'
			. '<span><i class="ri-mail-line" aria-hidden="true"></i> ' . esc_html( $email_key ) . '</span>'
			. '<span><i class="ri-phone-line" aria-hidden="true"></i> ' . esc_html( $display_phone !== '' ? $display_phone : '—' ) . '</span>'
			. ( $linked_email_count > 1 ? '<span title="' . esc_attr( implode( ', ', $linked_email_keys ) ) . '"><i class="ri-links-line" aria-hidden="true"></i> ' . esc_html(
				sprintf(
					/* translators: %d: linked email count. */
					_n( '%d correo vinculado', '%d correos vinculados', $linked_email_count, 'agenda-lite' ),
					$linked_email_count
				)
			) . '</span>' : '' )
			. ( $linked_phone_count > 1 ? '<span title="' . esc_attr( implode( ', ', $linked_phone_keys ) ) . '"><i class="ri-phone-find-line" aria-hidden="true"></i> ' . esc_html(
				sprintf(
					/* translators: %d: linked phone count. */
					_n( '%d teléfono vinculado', '%d teléfonos vinculados', $linked_phone_count, 'agenda-lite' ),
					$linked_phone_count
				)
			) . '</span>' : '' )
			. '<span><i class="ri-shield-check-line" aria-hidden="true"></i> <span class="lc-badge ' . esc_attr( (string) ( $abuse_meta['class'] ?? 'is-muted' ) ) . '">' . esc_html( (string) ( $abuse_meta['label'] ?? __( 'Normal', 'agenda-lite' ) ) ) . '</span></span>'
			. '</div>'
			. $identity_html
			. ( $can_manage ? $actions_html : '' )
			. '</div>';

		return array(
			'title' => __( 'Historial del cliente', 'agenda-lite' ),
			'html'  => $summary . '<div class="lc-cal-popover-list lc-customer-history-list">' . $history_markup . '</div>',
		);
	}

	private static function duplicate_name_key( $value ) {
		$value = strtolower( remove_accents( sanitize_text_field( (string) $value ) ) );
		$value = preg_replace( '/[^a-z0-9]+/', ' ', $value );
		$value = is_string( $value ) ? trim( preg_replace( '/\s+/', ' ', $value ) ) : '';
		return $value;
	}

	private static function duplicate_row_label( $row ) {
		$parts = self::customer_name_parts_from_booking( $row );
		$name  = trim( (string) ( $parts['first_name'] ?? '' ) . ' ' . (string) ( $parts['last_name'] ?? '' ) );
		if ( $name === '' ) {
			$name = trim( (string) ( $row->latest_name ?? '' ) );
		}
		$email = Bookings::normalize_email_key( (string) ( $row->latest_email ?? $row->email_key ?? '' ) );
		$phone = Clients::normalize_phone( (string) ( $row->latest_phone ?? '' ) );
		$bits  = array();
		if ( $name !== '' ) {
			$bits[] = $name;
		}
		if ( $email !== '' ) {
			$bits[] = $email;
		}
		if ( $phone !== '' ) {
			$bits[] = $phone;
		}
		$client_id = (int) ( $row->client_id ?? 0 );
		if ( $client_id > 0 ) {
			$bits[] = '#' . $client_id;
		}
		return ! empty( $bits ) ? implode( ' · ', $bits ) : __( 'Cliente sin datos', 'agenda-lite' );
	}

	public static function possible_duplicate_clients( $scope_employee_id = 0, $limit = 25 ) {
		$scope_employee_id = max( 0, (int) $scope_employee_id );
		$limit             = max( 1, min( 100, (int) $limit ) );
		[$rows]            = Bookings::customer_search( '', 1, 50000, 'active', 'last_booking_at', 'desc', $scope_employee_id );
		$prepared          = array();
		foreach ( (array) $rows as $row ) {
			$client_id = (int) ( $row->client_id ?? 0 );
			if ( $client_id <= 0 ) {
				continue;
			}
			$parts = self::customer_name_parts_from_booking( $row );
			$name  = trim( (string) ( $parts['first_name'] ?? '' ) . ' ' . (string) ( $parts['last_name'] ?? '' ) );
			if ( $name === '' ) {
				$name = trim( (string) ( $row->latest_name ?? '' ) );
			}
			$prepared[] = array(
				'row'        => $row,
				'client_id'  => $client_id,
				'email'      => Bookings::normalize_email_key( (string) ( $row->latest_email ?? $row->email_key ?? '' ) ),
				'phone'      => Clients::normalize_phone( (string) ( $row->latest_phone ?? '' ) ),
				'name_key'   => self::duplicate_name_key( $name ),
				'name_label' => $name,
				'total'      => (int) ( $row->total_bookings ?? 0 ),
				'last_at'    => (string) ( $row->last_booking_at ?? '' ),
			);
		}

		$candidates = array();
		$seen       = array();
		$count      = count( $prepared );
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$a = $prepared[ $i ];
				$b = $prepared[ $j ];
				if ( $a['client_id'] === $b['client_id'] ) {
					continue;
				}
				$signals = array();
				$score   = 0;
				if ( $a['phone'] !== '' && $a['phone'] === $b['phone'] ) {
					$score    += 90;
					$signals[] = __( 'Mismo teléfono', 'agenda-lite' );
				}
				if ( $a['email'] !== '' && $a['email'] === $b['email'] ) {
					$score    += 100;
					$signals[] = __( 'Mismo correo', 'agenda-lite' );
				}
				if ( $a['name_key'] !== '' && $a['name_key'] === $b['name_key'] ) {
					$score    += 55;
					$signals[] = __( 'Mismo nombre', 'agenda-lite' );
				}
				if ( $score < 55 ) {
					continue;
				}
				$pair_key = implode( ':', array( min( $a['client_id'], $b['client_id'] ), max( $a['client_id'], $b['client_id'] ) ) );
				if ( isset( $seen[ $pair_key ] ) ) {
					continue;
				}
				$seen[ $pair_key ] = true;
				$target = $a;
				$source = $b;
				if ( $b['total'] > $a['total'] || ( $b['total'] === $a['total'] && strcmp( $b['last_at'], $a['last_at'] ) > 0 ) ) {
					$target = $b;
					$source = $a;
				}
				$candidates[] = array(
					'score'   => $score,
					'signals' => $signals,
					'target'  => $target,
					'source'  => $source,
				);
			}
		}

		usort(
			$candidates,
			static function ( $a, $b ) {
				return (int) ( $b['score'] ?? 0 ) <=> (int) ( $a['score'] ?? 0 );
			}
		);

		return array_slice( $candidates, 0, $limit );
	}

	public static function possible_duplicates_html( $scope_employee_id = 0 ) {
		$candidates = self::possible_duplicate_clients( $scope_employee_id, 25 );
		if ( empty( $candidates ) ) {
			return array(
				'title' => __( 'Posibles duplicados', 'agenda-lite' ),
				'html'  => '<div class="lc-empty-state"><div>' . esc_html__( 'No encontramos posibles duplicados con las señales actuales.', 'agenda-lite' ) . '</div></div>',
			);
		}

		$html  = '<div class="lc-duplicate-list">';
		$html .= '<p class="description">' . esc_html__( 'Revisa coincidencias por nombre, correo o teléfono. La fusión mueve reservas e identificadores al cliente principal.', 'agenda-lite' ) . '</p>';
		foreach ( $candidates as $candidate ) {
			$source = $candidate['source'];
			$target = $candidate['target'];
			$signals = implode( ' · ', array_unique( (array) ( $candidate['signals'] ?? array() ) ) );
			$source_id = (int) ( $source['client_id'] ?? 0 );
			$target_id = (int) ( $target['client_id'] ?? 0 );
			if ( $source_id <= 0 || $target_id <= 0 || $source_id === $target_id ) {
				continue;
			}
			$html .= '<div class="lc-duplicate-card">';
			$html .= '<div class="lc-duplicate-card-head">';
			$html .= '<span class="lc-badge is-warning">' . esc_html( $signals ) . '</span>';
			/* translators: %d: Duplicate confidence score from 0 to 100. */
			$html .= '<span class="lc-duplicate-score">' . esc_html( sprintf( __( 'Confianza %d', 'agenda-lite' ), min( 100, (int) ( $candidate['score'] ?? 0 ) ) ) ) . '</span>';
			$html .= '</div>';
			$html .= '<div class="lc-duplicate-columns">';
			/* translators: %d: Number of bookings linked to the primary client. */
			$html .= '<div><small>' . esc_html__( 'Cliente principal', 'agenda-lite' ) . '</small><strong>' . esc_html( self::duplicate_row_label( $target['row'] ) ) . '</strong><span>' . esc_html( sprintf( _n( '%d reserva', '%d reservas', (int) $target['total'], 'agenda-lite' ), (int) $target['total'] ) ) . '</span></div>';
			/* translators: %d: Number of bookings linked to the possible duplicate client. */
			$html .= '<div><small>' . esc_html__( 'Posible duplicado', 'agenda-lite' ) . '</small><strong>' . esc_html( self::duplicate_row_label( $source['row'] ) ) . '</strong><span>' . esc_html( sprintf( _n( '%d reserva', '%d reservas', (int) $source['total'], 'agenda-lite' ), (int) $source['total'] ) ) . '</span></div>';
			$html .= '</div>';
			$html .= '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lc-duplicate-actions" data-lc-confirm-delete data-lc-confirm-title="' . esc_attr__( '¿Fusionar estos clientes?', 'agenda-lite' ) . '" data-lc-confirm-text="' . esc_attr__( 'Las reservas e identificadores del duplicado pasarán al cliente principal. Revisa que sea la misma persona antes de continuar.', 'agenda-lite' ) . '" data-lc-confirm-yes="' . esc_attr__( 'Fusionar clientes', 'agenda-lite' ) . '" data-lc-confirm-class="button button-primary">';
			$html .= wp_nonce_field( 'litecal_merge_clients_' . $source_id . '_' . $target_id, '_wpnonce', true, false );
			$html .= '<input type="hidden" name="action" value="litecal_merge_clients" />';
			$html .= '<input type="hidden" name="source_client_id" value="' . esc_attr( (string) $source_id ) . '" />';
			$html .= '<input type="hidden" name="target_client_id" value="' . esc_attr( (string) $target_id ) . '" />';
			$html .= '<button type="submit" class="button button-primary">' . esc_html__( 'Fusionar duplicado', 'agenda-lite' ) . '</button>';
			$html .= '</form>';
			$html .= '</div>';
		}
		$html .= '</div>';

		return array(
			'title' => __( 'Posibles duplicados', 'agenda-lite' ),
			'html'  => $html,
		);
	}

	public static function normalize_customer_email_keys( $ids ) {
		if ( is_string( $ids ) ) {
			$ids = array_filter( explode( ',', $ids ) );
		} elseif ( ! is_array( $ids ) ) {
			$ids = array( $ids );
		}
		$normalized = array();
		foreach ( (array) $ids as $email ) {
			$key = Bookings::normalize_email_key( $email );
			if ( $key !== '' ) {
				$normalized[] = $key;
			}
		}
		return array_values( array_unique( $normalized ) );
	}

	public static function customer_trash_email_keys() {
		return self::normalize_customer_email_keys( get_option( 'litecal_clients_trash', array() ) );
	}

	public static function store_customer_trash_email_keys( array $emails ) {
		update_option( 'litecal_clients_trash', self::normalize_customer_email_keys( $emails ), false );
		Bookings::bump_cache_version();
	}

	public static function add_customer_emails_to_trash( array $emails ) {
		$current = self::customer_trash_email_keys();
		self::store_customer_trash_email_keys( array_merge( $current, $emails ) );
	}

	public static function remove_customer_emails_from_trash( array $emails ) {
		$current = self::customer_trash_email_keys();
		if ( empty( $current ) ) {
			return;
		}
		self::store_customer_trash_email_keys( array_values( array_diff( $current, self::normalize_customer_email_keys( $emails ) ) ) );
	}

	public static function customer_removed_email_keys() {
		return self::normalize_customer_email_keys( get_option( 'litecal_clients_removed', array() ) );
	}

	public static function store_customer_removed_email_keys( array $emails ) {
		Bookings::set_customer_removed_keys( self::normalize_customer_email_keys( $emails ) );
	}

	public static function add_customer_emails_to_removed( array $emails ) {
		$current = self::customer_removed_email_keys();
		self::store_customer_removed_email_keys( array_merge( $current, $emails ) );
	}

	public static function is_customer_removed_email_key( $email_key ) {
		return in_array( Bookings::normalize_email_key( $email_key ), self::customer_removed_email_keys(), true );
	}

	public static function filter_owned_customer_email_keys( array $emails, $can_manage = false, $scope_employee_id = 0 ) {
		if ( $can_manage ) {
			return self::normalize_customer_email_keys( $emails );
		}
		$scope_employee_id = max( 0, (int) $scope_employee_id );
		$owned             = array();
		foreach ( $emails as $email ) {
			$ids = Bookings::customer_booking_ids_by_email( $email, $scope_employee_id, true );
			if ( ! empty( $ids ) ) {
				$owned[] = Bookings::normalize_email_key( $email );
			}
		}
		return array_values( array_unique( $owned ) );
	}

	private static function cancel_future_bookings_for_customer_emails( array $emails, $scope_employee_id = 0, ?array $allowed_statuses = null ) {
		$emails            = self::normalize_customer_email_keys( $emails );
		$scope_employee_id = max( 0, (int) $scope_employee_id );
		$allowed_statuses  = is_array( $allowed_statuses ) ? array_values( array_filter( array_map( 'sanitize_key', $allowed_statuses ) ) ) : array();
		if ( empty( $emails ) ) {
			return array();
		}

		$now          = current_time( 'mysql' );
		$cancelled_ids = array();

		foreach ( $emails as $email_key ) {
			$booking_ids = Bookings::customer_booking_ids_by_email( $email_key, $scope_employee_id, true );
			if ( empty( $booking_ids ) ) {
				continue;
			}

			foreach ( $booking_ids as $booking_id ) {
				$booking = Bookings::get( (int) $booking_id );
				if ( ! $booking ) {
					continue;
				}

				$current_status = sanitize_key( (string) ( $booking->status ?? '' ) );
				if ( in_array( $current_status, array( 'cancelled', 'canceled', 'deleted', 'expired' ), true ) ) {
					continue;
				}
				if ( ! empty( $allowed_statuses ) && ! in_array( $current_status, $allowed_statuses, true ) ) {
					continue;
				}

				$start_datetime = (string) ( $booking->start_datetime ?? '' );
				if ( $start_datetime !== '' && $start_datetime < $now ) {
					continue;
				}

				$snapshot = Bookings::decode_snapshot( $booking );
				if ( is_array( $snapshot ) && ! empty( $snapshot ) ) {
					$snapshot['booking']['status'] = 'cancelled';
				}

				Bookings::update_status( (int) $booking_id, 'cancelled' );

				if ( is_array( $snapshot ) && ! empty( $snapshot ) ) {
					Bookings::update_snapshot(
						(int) $booking_id,
						$snapshot,
						array(
							'at'      => current_time( 'mysql' ),
							'by'      => get_current_user_id(),
							'changes' => array(
								'status' => array(
									'from' => $current_status,
									'to'   => 'cancelled',
								),
							),
						)
					);
				}

				\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking( (int) $booking_id, 'cancelled' );
				$cancelled_ids[] = (int) $booking_id;
			}
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $cancelled_ids ) ) ) );
	}

	public static function reconcile_hidden_customer_pending_bookings_once() {
		$done_at = (int) get_option( self::LEGACY_HIDDEN_CUSTOMER_PENDING_RECONCILED_OPTION, 0 );
		if ( $done_at > 0 ) {
			return 0;
		}

		$emails = array_values(
			array_unique(
				array_merge(
					self::customer_trash_email_keys(),
					self::customer_removed_email_keys()
				)
			)
		);

		if ( empty( $emails ) ) {
			update_option( self::LEGACY_HIDDEN_CUSTOMER_PENDING_RECONCILED_OPTION, time(), false );
			return 0;
		}

		$cancelled_ids = self::cancel_future_bookings_for_customer_emails( $emails, 0, array( 'pending' ) );
		update_option( self::LEGACY_HIDDEN_CUSTOMER_PENDING_RECONCILED_OPTION, time(), false );
		return count( $cancelled_ids );
	}

	public static function trash_customer_email_keys( array $emails, $scope_employee_id = 0 ) {
		$emails = self::normalize_customer_email_keys( $emails );
		if ( empty( $emails ) ) {
			return array();
		}
		self::cancel_future_bookings_for_customer_emails( $emails, $scope_employee_id );
		self::add_customer_emails_to_trash( $emails );
		return $emails;
	}

	public static function restore_customer_email_keys( array $emails, $scope_employee_id = 0 ) {
		unset( $scope_employee_id );
		$emails = self::normalize_customer_email_keys( $emails );
		if ( empty( $emails ) ) {
			return array();
		}
		self::remove_customer_emails_from_trash( $emails );
		return $emails;
	}

	public static function delete_customer_email_keys_permanently( array $emails, $scope_employee_id = 0 ) {
		$emails = self::normalize_customer_email_keys( $emails );
		if ( empty( $emails ) ) {
			return array();
		}
		self::cancel_future_bookings_for_customer_emails( $emails, $scope_employee_id );
		self::add_customer_emails_to_removed( $emails );
		self::remove_customer_emails_from_trash( $emails );
		Bookings::remove_customer_registry_keys( $emails );
		return $emails;
	}
}
