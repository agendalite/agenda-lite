<?php
/**
 * Staff and availability screens extracted from Admin.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads request vars for admin UI state and list filters.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.

use LiteCal\Core\Employees;
use LiteCal\Core\Helpers;

trait AdminStaffAvailabilityTrait {
	public static function employees() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		$employees         = Employees::all_booking_managers( true );
		$scope_employee_id = self::current_user_employee_id();
		$staff_scoped      = $scope_employee_id > 0 && ! self::can_manage();
		if ( $staff_scoped ) {
			$employees = array_values(
				array_filter(
					(array) $employees,
					static function ( $employee ) use ( $scope_employee_id ) {
						return (int) ( $employee->id ?? 0 ) === $scope_employee_id;
					}
				)
			);
		}
		$employees = self::ordered_employees( (array) $employees );
		$editing   = null;
		$show_form = false;
		if ( ! empty( $_GET['edit'] ) && $_GET['edit'] !== 'new' ) {
			$candidate = Employees::get( (int) $_GET['edit'] );
			if ( $candidate && (int) ( $candidate->wp_user_id ?? 0 ) > 0 && ( ! $staff_scoped || (int) $candidate->id === $scope_employee_id ) ) {
				$editing   = $candidate;
				$show_form = true;
			}
		}

		self::shell_start( 'employees' );
		echo '<div class="lc-admin">';
		echo '<div class="lc-header-row">';
		echo '<div><h1>' . esc_html__( 'Profesionales', 'agenda-lite' ) . '</h1><p class="description">' . esc_html__( 'Este listado se sincroniza automáticamente con Usuarios de WordPress.', 'agenda-lite' ) . '</p></div>';
		echo '<div class="lc-header-actions">';
		if ( $show_form && $editing ) {
			echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'employees' ) ) . '">' . esc_html__( 'Volver al listado', 'agenda-lite' ) . '</a>';
		} elseif ( ! $staff_scoped ) {
			$users_url       = admin_url( 'users.php' );
			$create_user_url = admin_url( 'user-new.php' );
			echo '<a class="button" href="' . esc_url( $users_url ) . '">' . esc_html__( 'Ver usuarios', 'agenda-lite' ) . '</a>';
			echo '<a class="button button-primary" href="' . esc_url( $create_user_url ) . '">' . esc_html__( '+ Nuevo usuario', 'agenda-lite' ) . '</a>';
		}
		echo '</div>';
		echo '</div>';

		if ( $show_form && $editing ) {
			$wp_user_id     = (int) ( $editing->wp_user_id ?? 0 );
			$wp_user        = $wp_user_id > 0 ? get_userdata( $wp_user_id ) : null;
			$readonly_name  = $wp_user ? (string) $wp_user->display_name : (string) $editing->name;
			$readonly_email = $wp_user ? (string) $wp_user->user_email : (string) $editing->email;
			echo '<div class="lc-detail-header">';
			echo '<div class="lc-detail-title">' . esc_html__( 'Profesional', 'agenda-lite' ) . '</div>';
			echo '<div class="lc-detail-actions lc-employee-form-actions">';
			if ( $wp_user_id > 0 ) {
				echo '<a class="button" href="' . esc_url( add_query_arg( array( 'user_id' => $wp_user_id ), admin_url( 'user-edit.php' ) ) ) . '">' . esc_html__( 'Editar usuario', 'agenda-lite' ) . '</a>';
			}
			echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'employees' ) ) . '">' . esc_html__( 'Volver al listado', 'agenda-lite' ) . '</a>';
			echo '</div>';
			echo '</div>';
			echo '<div class="lc-panel lc-employee-timeoff">';
			echo '<p class="description"><strong>' . esc_html( $readonly_name ) . '</strong> · ' . esc_html( $readonly_email ) . '</p>';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Profesional sincronizado', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'Ajusta sus datos desde el usuario de WordPress y configura horarios de atención desde Disponibilidad.', 'agenda-lite' ) . '</p>';
			echo '</div>';
		} else {
			echo '<div class="lc-panel lc-event-list lc-list-shell">';
			echo '<div class="lc-event-list-header"><span>' . esc_html__( 'Profesionales sincronizados', 'agenda-lite' ) . '</span><small>' . esc_html__( 'Arrastra y suelta para reordenar el listado.', 'agenda-lite' ) . '</small></div>';

			if ( empty( $employees ) ) {
				echo '<div class="lc-empty-state"><div>' . esc_html__( 'No hay usuarios con rol Gestor de reservas o Administrador.', 'agenda-lite' ) . '</div></div>';
			} else {
				$can_drag = count( $employees ) > 1;
				echo '<div data-lc-employee-order-list>';
				foreach ( $employees as $employee ) {
					$parts           = preg_split( '/\s+/', trim( (string) $employee->name ) );
					$initials        = strtoupper( substr( $parts[0] ?? '', 0, 1 ) . substr( $parts[1] ?? '', 0, 1 ) );
					$color_class     = self::avatar_color( (string) $employee->name );
					$user_id         = (int) ( $employee->wp_user_id ?? 0 );
					$edit_user_url   = $user_id > 0 ? add_query_arg( array( 'user_id' => $user_id ), admin_url( 'user-edit.php' ) ) : '';
					$edit_member_url = Helpers::admin_url( 'employees' ) . '&edit=' . (int) $employee->id;
					$wp_user         = $user_id > 0 ? get_userdata( $user_id ) : null;
					$is_admin        = $wp_user && in_array( 'administrator', (array) ( $wp_user->roles ?? array() ), true );
					$role_label      = $is_admin ? __( 'Administrador', 'agenda-lite' ) : __( 'Gestor de reservas', 'agenda-lite' );
					$status_text     = __( 'Disponible', 'agenda-lite' );
					$status_class    = 'is-active';
					$row_classes = 'lc-event-item lc-staff-list-item';
					if ( $can_drag ) {
						$row_classes .= ' is-draggable';
					}
					echo '<div class="' . esc_attr( $row_classes ) . '" data-lc-employee-row data-lc-employee-id="' . esc_attr( (int) $employee->id ) . '"' . ( $can_drag ? ' draggable="true"' : '' ) . '>';
					echo '<div class="lc-event-info">';
					echo '<div class="lc-event-title-row">';
					if ( $can_drag ) {
						echo '<span class="lc-drag-handle" title="' . esc_attr__( 'Arrastrar para ordenar', 'agenda-lite' ) . '">⋮⋮</span>';
					}
					if ( ! empty( $employee->avatar_url ) ) {
						echo '<span class="lc-employee-avatar lc-staff-list-avatar"><img src="' . esc_url( $employee->avatar_url ) . '" alt="' . esc_attr( $employee->name ) . '" /></span>';
					} else {
						echo '<span class="lc-employee-avatar lc-staff-list-avatar lc-avatar-badge ' . esc_attr( $color_class ) . '">' . esc_html( $initials ?: '•' ) . '</span>';
					}
					echo '<div class="lc-staff-list-head"><span class="lc-event-dot ' . esc_attr( $status_class ) . '"><span class="dot"></span></span><span class="lc-event-title-stack"><span class="lc-event-title">' . esc_html( $employee->name ) . '</span>';
					if ( ! empty( $employee->email ) ) {
						echo '<span class="lc-event-inline-sub">' . esc_html( $employee->email ) . '</span>';
					}
					echo '</span></div>';
					echo '<span class="lc-event-tag">' . esc_html( $status_text ) . '</span>';
					echo '<span class="lc-event-tag">' . esc_html( $role_label ) . '</span>';
					echo '</div>';
					echo '</div>';
					echo '<div class="lc-event-actions lc-event-actions--stack">';
					echo '<a class="button" href="' . esc_url( $edit_member_url ) . '">' . esc_html__( 'Ver profesional', 'agenda-lite' ) . '</a>';
					if ( $edit_user_url !== '' ) {
						echo '<a class="button" href="' . esc_url( $edit_user_url ) . '">' . esc_html__( 'Editar usuario', 'agenda-lite' ) . '</a>';
					}
					echo '</div>';
					echo '</div>';
				}
				echo '</div>';
				if ( $can_drag ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-lc-employee-order-form>';
					wp_nonce_field( 'litecal_save_employee_order' );
					echo '<input type="hidden" name="action" value="litecal_save_employee_order" />';
					echo '<input type="hidden" name="ids" value="" data-lc-employee-order-ids />';
					echo '</form>';
				}
			}
			echo '</div>';
		}

		echo '</div>';
		self::shell_end();
	}

	public static function availability() {
		$schedules  = self::ordered_schedules( (array) get_option( 'litecal_schedules', array() ) );
		$default_id = get_option( 'litecal_default_schedule', 'default' );
		$edit_id    = sanitize_text_field( wp_unslash( $_GET['schedule_id'] ?? '' ) );
		self::shell_start( 'availability' );
		echo '<div class="lc-admin">';
		echo '<div class="lc-header-row">';
			echo '<div><h1>' . esc_html__( 'Disponibilidad', 'agenda-lite' ) . '</h1><p class="description">' . esc_html__( 'Configura los horarios base de atención para tus servicios.', 'agenda-lite' ) . '</p></div>';
		echo '<div class="lc-header-actions">';
		if ( ! $edit_id ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">';
			wp_nonce_field( 'litecal_new_schedule' );
			echo '<input type="hidden" name="action" value="litecal_new_schedule" />';
			echo '<button class="button button-primary">' . esc_html__( '+ Nuevo horario', 'agenda-lite' ) . '</button>';
			echo '</form>';
		}
		echo '</div>';
		echo '</div>';

		if ( $edit_id && isset( $schedules[ $edit_id ] ) ) {
			$schedule        = $schedules[ $edit_id ];
			$schedule_breaks     = is_array( $schedule['breaks'] ?? null ) ? $schedule['breaks'] : array();
			$schedule_bounds     = is_array( $schedule['bounds'] ?? null ) ? $schedule['bounds'] : array();
			$schedule_modalities = is_array( $schedule['modalities'] ?? null ) ? $schedule['modalities'] : array();
			echo '<div class="lc-detail-header">';
			echo '<div class="lc-detail-title">' . esc_html( $schedule['name'] ) . '</div>';
			echo '<div class="lc-detail-actions">';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;">';
			wp_nonce_field( 'litecal_set_default_schedule' );
			echo '<input type="hidden" name="action" value="litecal_set_default_schedule" />';
			echo '<input type="hidden" name="schedule_id" value="' . esc_attr( $edit_id ) . '" />';
			echo '<label class="lc-toggle-row lc-toggle-row-left">';
			$is_default = $default_id === $edit_id;
			echo '<span class="lc-switch"><input type="checkbox" name="is_default" value="1" ' . checked( true, $is_default, false ) . ' ' . ( $is_default ? 'disabled' : 'data-lc-auto-submit' ) . '><span></span></span>';
			echo '<span>' . esc_html__( 'Predeterminado', 'agenda-lite' ) . '</span>';
			echo '</label>';
			echo '</form>';
			echo '<button class="button button-primary" type="submit" form="lc-schedule-form">' . esc_html__( 'Guardar', 'agenda-lite' ) . '</button>';
			echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'availability' ) ) . '">' . esc_html__( 'Cancelar', 'agenda-lite' ) . '</a>';
			echo '</div>';
			echo '</div>';
			echo '<p class="description">' . esc_html__( 'Define los días y horarios en los que aceptarás reservas.', 'agenda-lite' ) . '</p>';

			echo '<form id="lc-schedule-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'litecal_save_schedule' );
			echo '<input type="hidden" name="action" value="litecal_save_schedule" />';
			echo '<input type="hidden" name="schedule_id" value="' . esc_attr( $edit_id ) . '" />';
			echo '<div class="lc-panel lc-availability-side lc-availability-side-top">';
			echo '<label>' . esc_html__( 'Nombre del horario', 'agenda-lite' ) . '</label><input name="schedule_name" value="' . esc_attr( $schedule['name'] ) . '" />';
			echo '<p class="description">' . esc_html__( 'La zona horaria del horario se administra desde Ajustes > General.', 'agenda-lite' ) . '</p>';
			echo '</div>';
			echo '<div class="lc-availability-grid">';
			echo '<div class="lc-panel lc-availability-days">';
			$time_options = array();
			for ( $h = 0; $h < 24; $h++ ) {
				foreach ( array( 0, 30 ) as $m ) {
					$value   = sprintf( '%02d:%02d', $h, $m );
					$display = $value;
					if ( self::time_format() !== '24h' ) {
						$time_obj = \DateTimeImmutable::createFromFormat( 'H:i', $value, wp_timezone() );
						if ( $time_obj instanceof \DateTimeImmutable ) {
							$display = $time_obj->format( 'g:ia' );
						}
					}
					$time_options[] = array(
						'value' => $value,
						'label' => $display,
					);
				}
			}
			$days = array(
				__( 'Lunes', 'agenda-lite' ),
				__( 'Martes', 'agenda-lite' ),
				__( 'Miércoles', 'agenda-lite' ),
				__( 'Jueves', 'agenda-lite' ),
				__( 'Viernes', 'agenda-lite' ),
				__( 'Sábado', 'agenda-lite' ),
				__( 'Domingo', 'agenda-lite' ),
			);
			foreach ( $days as $index => $label ) {
				$day_num       = $index + 1;
				$day_ranges    = $schedule['days'][ $day_num ] ?? array();
				$main_start    = '';
				$main_end      = '';
				$break_start   = '';
				$break_end     = '';
				$break_enabled = false;
				$day_modality  = sanitize_key( (string) ( $schedule_modalities[ $day_num ] ?? 'presencial' ) );
			if ( $day_modality === '' ) {
				$day_modality = 'presencial';
			}
				if ( ! empty( $schedule_bounds[ $day_num ] ) && is_array( $schedule_bounds[ $day_num ] ) ) {
					$main_start = sanitize_text_field( (string) ( $schedule_bounds[ $day_num ]['start'] ?? '' ) );
					$main_end   = sanitize_text_field( (string) ( $schedule_bounds[ $day_num ]['end'] ?? '' ) );
				}
				if ( ! empty( $schedule_breaks[ $day_num ] ) && is_array( $schedule_breaks[ $day_num ] ) ) {
					$break_start   = sanitize_text_field( (string) ( $schedule_breaks[ $day_num ]['start'] ?? '' ) );
					$break_end     = sanitize_text_field( (string) ( $schedule_breaks[ $day_num ]['end'] ?? '' ) );
					$break_enabled = $break_start !== '' && $break_end !== '';
				}
				if ( ! empty( $day_ranges ) && is_array( $day_ranges ) ) {
					$first = $day_ranges[0] ?? array();
					$last  = end( $day_ranges );
					if ( $main_start === '' ) {
						$main_start = sanitize_text_field( (string) ( $first['start'] ?? '' ) );
					}
					if ( $main_end === '' ) {
						$main_end = sanitize_text_field( (string) ( ( $last['end'] ?? ( $first['end'] ?? '' ) ) ) );
					}
					if ( ! $break_enabled && count( $day_ranges ) >= 2 ) {
						$second       = $day_ranges[1] ?? array();
						$second_start = sanitize_text_field( (string) ( $second['start'] ?? '' ) );
						$last_end     = sanitize_text_field( (string) ( ( $last['end'] ?? $main_end ) ) );
						if ( $main_end !== '' && $second_start !== '' && $main_end < $second_start ) {
							$break_start   = $main_end;
							$break_end     = $second_start;
							$break_enabled = true;
						}
						if ( $last_end !== '' ) {
							$main_end = $last_end;
						}
					}
				}
				$enabled = $main_start !== '' && $main_end !== '';
				echo '<div class="lc-day-row" data-lc-day-row>';
				echo '<input type="hidden" name="day_enabled[' . esc_attr( $day_num ) . ']" value="0" />';
				echo '<label class="lc-switch"><input type="checkbox" name="day_enabled[' . esc_attr( $day_num ) . ']" value="1" ' . checked( true, $enabled, false ) . ' data-lc-day-toggle><span></span></label>';
				echo '<div class="lc-day-label"><label>' . esc_html( $label ) . '</label></div>';
				echo '<div class="lc-day-times-wrap" data-lc-day-times>';
				echo '<div class="lc-day-inline">';
				echo '<select class="lc-time-select" name="start[' . esc_attr( $day_num ) . ']" data-lc-day-start>';
				foreach ( $time_options as $opt ) {
					echo '<option value="' . esc_attr( $opt['value'] ) . '" ' . selected( (string) $main_start, (string) $opt['value'], false ) . '>' . esc_html( $opt['label'] ) . '</option>';
				}
				echo '</select>';
				echo '<span class="lc-day-sep">—</span>';
				echo '<select class="lc-time-select" name="end[' . esc_attr( $day_num ) . ']" data-lc-day-end>';
				foreach ( $time_options as $opt ) {
					echo '<option value="' . esc_attr( $opt['value'] ) . '" ' . selected( (string) $main_end, (string) $opt['value'], false ) . '>' . esc_html( $opt['label'] ) . '</option>';
				}
				echo '</select>';
				echo '</div>';
				echo '<div class="lc-day-break">';
				echo '<input type="hidden" name="break_enabled[' . esc_attr( $day_num ) . ']" value="' . esc_attr( $break_enabled ? '1' : '0' ) . '" data-lc-break-enabled />';
				echo '<button type="button" class="button lc-day-break-btn" data-lc-break-toggle>' . esc_html( $break_enabled ? __( 'Quitar descanso', 'agenda-lite' ) : __( 'Agregar descanso', 'agenda-lite' ) ) . '</button>';
				echo '<div class="lc-day-inline lc-day-break-fields ' . ( $break_enabled ? '' : 'is-hidden' ) . '" data-lc-break-fields>';
				echo '<select class="lc-time-select" name="break_start[' . esc_attr( $day_num ) . ']" data-lc-break-start>';
				foreach ( $time_options as $opt ) {
					echo '<option value="' . esc_attr( $opt['value'] ) . '" ' . selected( (string) $break_start, (string) $opt['value'], false ) . '>' . esc_html( $opt['label'] ) . '</option>';
				}
				echo '</select>';
				echo '<span class="lc-day-sep">—</span>';
				echo '<select class="lc-time-select" name="break_end[' . esc_attr( $day_num ) . ']" data-lc-break-end>';
				foreach ( $time_options as $opt ) {
					echo '<option value="' . esc_attr( $opt['value'] ) . '" ' . selected( (string) $break_end, (string) $opt['value'], false ) . '>' . esc_html( $opt['label'] ) . '</option>';
				}
				echo '</select>';
				echo '</div>';
				echo '</div>';
				echo '<div class="lc-day-modality" data-lc-day-modality-wrap>';
				echo '<select class="lc-modality-select" name="modality[' . esc_attr( $day_num ) . ']" data-lc-day-modality>';
				$modality_options = array(
					'presencial' => __( 'Presencial', 'agenda-lite' ),
					'virtual'    => __( 'Virtual', 'agenda-lite' ),
					'mixto'      => __( 'Mixto (cliente elige)', 'agenda-lite' ),
				);
				foreach ( $modality_options as $mod_value => $mod_label ) {
					echo '<option value="' . esc_attr( $mod_value ) . '" ' . selected( $day_modality, $mod_value, false ) . '>' . esc_html( $mod_label ) . '</option>';
				}
				echo '</select>';
				echo '</div>';
				echo '</div>';
				echo '</div>';
			}
			echo '</div>';
			echo '</div>';
			echo '</form>';
		} else {
			echo '<div class="lc-panel lc-event-list lc-list-shell">';
			echo '<div class="lc-event-list-header"><span>' . esc_html__( 'Horarios', 'agenda-lite' ) . '</span><small>' . esc_html__( 'Arrastra y suelta para reordenar los horarios.', 'agenda-lite' ) . '</small></div>';
			$can_drag = count( $schedules ) > 1;
			echo '<div data-lc-schedule-order-list>';
			foreach ( $schedules as $sid => $schedule ) {
				$summary            = self::schedule_summary( $schedule );
				$is_default         = $sid === $default_id;
				$has_assigned_hours = self::schedule_has_assigned_hours( $schedule );
				$wp_tz              = get_option( 'timezone_string' );
				$offset             = get_option( 'gmt_offset', 0 );
				$tz_label           = $wp_tz;
				if ( ! $wp_tz ) {
					$sign     = $offset >= 0 ? '+' : '-';
					$abs      = abs( $offset );
					$hours    = floor( $abs );
					$mins     = ( $abs - $hours ) * 60;
					$tz_label = sprintf( 'UTC%s%02d:%02d', $sign, $hours, $mins );
				}
				$row_classes = 'lc-event-item lc-schedule-list-item';
				if ( $can_drag ) {
					$row_classes .= ' is-draggable';
				}
				echo '<div class="' . esc_attr( $row_classes ) . '" data-lc-schedule-row data-lc-schedule-id="' . esc_attr( $sid ) . '"' . ( $can_drag ? ' draggable="true"' : '' ) . '>';
				echo '<div class="lc-event-info">';
				echo '<div class="lc-event-title-row">';
				if ( $can_drag ) {
					echo '<span class="lc-drag-handle" title="' . esc_attr__( 'Arrastrar para ordenar', 'agenda-lite' ) . '">⋮⋮</span>';
				}
				echo '<span class="lc-event-dot ' . ( $has_assigned_hours ? 'is-active' : 'is-inactive' ) . '"><span class="dot"></span></span>';
				echo '<span class="lc-event-title-stack"><span class="lc-event-title">' . esc_html( $schedule['name'] ) . '</span><span class="lc-event-inline-sub">' . esc_html( $summary ) . '</span></span>';
				echo '<span class="lc-event-tag">' . esc_html( $is_default ? __( 'Activo', 'agenda-lite' ) : __( 'Disponible', 'agenda-lite' ) ) . '</span>';
				if ( $is_default ) {
					echo '<span class="lc-event-tag">' . esc_html__( 'Predeterminado', 'agenda-lite' ) . '</span>';
				}
				echo '</div>';
				echo '</div>';
				echo '<div class="lc-event-actions lc-event-actions--stack">';
				echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'availability' ) . '&schedule_id=' . $sid ) . '">' . esc_html__( 'Editar', 'agenda-lite' ) . '</a>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0;">';
				wp_nonce_field( 'litecal_delete_schedule' );
				echo '<input type="hidden" name="action" value="litecal_delete_schedule" />';
				echo '<input type="hidden" name="schedule_id" value="' . esc_attr( $sid ) . '" />';
				echo '<button class="button button-link-delete">' . esc_html__( 'Eliminar', 'agenda-lite' ) . '</button>';
				echo '</form>';
				echo '</div>';
				echo '</div>';
			}
			echo '</div>';
			if ( $can_drag ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-lc-schedule-order-form>';
				wp_nonce_field( 'litecal_save_schedule_order' );
				echo '<input type="hidden" name="action" value="litecal_save_schedule_order" />';
				echo '<input type="hidden" name="ids" value="" data-lc-schedule-order-ids />';
				echo '</form>';
			}
			echo '</div>';
		}

		echo '</div>';
		self::shell_end();
	}
}
