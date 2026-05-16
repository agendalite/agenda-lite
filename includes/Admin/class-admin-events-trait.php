<?php
/**
 * Events admin screens/actions extracted from Admin.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads request vars for admin UI state and list filters.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.

use LiteCal\Core\Events;
use LiteCal\Core\Employees;
use LiteCal\Core\Bookings;
use LiteCal\Core\Availability;
use LiteCal\Core\Helpers;

trait AdminEventsTrait {
	public static function events() {
		if ( ! self::can_manage_events() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		$events = self::ordered_events( (array) Events::all() );
		self::shell_start( 'events' );
		echo '<div class="lc-admin">';
		echo '<div class="lc-header-row">';
		echo '<div><h1>Servicios</h1><p class="description">Crea servicios para que tus clientes reserven en tu calendario.</p></div>';
		echo '<div class="lc-header-actions">';
		echo '<a class="button button-primary" href="' . esc_url( wp_nonce_url( Helpers::admin_url( 'event' ) . '&event_id=new', 'litecal_create_event' ) ) . '">+ Nuevo</a>';
		echo '</div>';
		echo '</div>';

		echo '<div class="lc-panel lc-event-list">';
		echo '<div class="lc-event-list-header"><span>Servicios</span><small>' . esc_html__( 'Arrastra y suelta para definir el orden público de los servicios.', 'agenda-lite' ) . '</small></div>';
		echo '<div data-lc-service-order-list>';
		$location_labels = array(
			'google_meet' => array(
				'label' => 'Google Meet',
				'logo'  => LITECAL_URL . 'assets/logos/googlemeet.svg',
				'icon'  => 'ri-video-chat-line',
			),
			'zoom'        => array(
				'label' => 'Zoom',
				'logo'  => LITECAL_URL . 'assets/logos/zoom.svg',
				'icon'  => 'ri-video-on-line',
			),
			'presencial'  => array(
				'label' => 'Presencial',
				'icon'  => 'ri-map-pin-3-line',
			),
			'custom'      => array(
				'label' => 'Otro',
				'icon'  => 'ri-links-line',
			),
		);
		foreach ( $events as $event ) {
			$edit_url            = Helpers::admin_url( 'event' ) . '&event_id=' . $event->id . '&tab=config';
			$employees           = Events::employees( $event->id );
			$assigned_names      = array_values(
				array_filter(
					array_map(
						static function ( $employee ) {
							return trim( (string) ( $employee->name ?? '' ) );
						},
						(array) $employees
					)
				)
			);
			$assigned_name       = $assigned_names[0] ?? '';
			$assigned_extra      = array_slice( $assigned_names, 1 );
			$google_meet_allowed = (bool) apply_filters( 'litecal_google_meet_location_available', false, $event );
			$effective_location_modes = Helpers::effective_event_location_modes(
				$event,
				(array) $employees,
				$google_meet_allowed,
				defined( 'LITECAL_PRO_PATH' )
			);
			$desc          = trim( wp_strip_all_tags( $event->description ?: '' ) );
			$desc          = preg_replace( '/\s+/', ' ', $desc );
			if ( function_exists( 'mb_strimwidth' ) ) {
				$desc = mb_strimwidth( $desc, 0, 150, '…', 'UTF-8' );
			} elseif ( strlen( $desc ) > 150 ) {
				$desc = substr( $desc, 0, 150 ) . '…';
			}
			$event_options = json_decode( $event->options ?: '[]', true );
			if ( ! is_array( $event_options ) ) {
				$event_options = array();
			}
			$selected_providers = $event_options['payment_providers'] ?? array();
			if ( ! is_array( $selected_providers ) ) {
				$selected_providers = array_filter( array_map( 'trim', explode( ',', (string) $selected_providers ) ) );
			}
			$selected_providers     = array_values( array_unique( array_filter( array_map( 'sanitize_key', $selected_providers ) ) ) );
			$price_mode             = sanitize_key( (string) ( $event_options['price_mode'] ?? 'free' ) );
			$event_currency         = strtoupper( (string) ( $event->currency ?: ( get_option( 'litecal_settings', array() )['currency'] ?? 'USD' ) ) );
			$available_provider_map = array();
			foreach ( self::payment_methods_for_event( $event_currency, array(), null ) as $method ) {
				$available_provider_map[ $method['key'] ] = array(
					'label' => $method['label'] ?? strtoupper( (string) $method['key'] ),
					'logo'  => $method['logo'] ?? '',
				);
			}
			echo '<div class="lc-event-item is-draggable" data-lc-service-row data-lc-service-id="' . esc_attr( (int) $event->id ) . '" draggable="true">';
			echo '<div class="lc-event-info">';
			echo '<div class="lc-event-title-row">';
			echo '<span class="lc-drag-handle" title="' . esc_attr__( 'Arrastrar para ordenar', 'agenda-lite' ) . '">⋮⋮</span>';
			$status_class = $event->status === 'active' ? 'is-active' : 'is-inactive';
			echo '<span class="lc-event-dot ' . esc_attr( $status_class ) . '"><span class="dot"></span></span>';
			echo '<span class="lc-event-title">' . esc_html( $event->title ) . '</span>';
			echo '<div class="lc-event-title-tags">';
			$event_url = trailingslashit( home_url() ) . ltrim( (string) $event->slug, '/' );
			echo '<a class="lc-event-tag lc-event-tag--link" href="' . esc_url( $event_url ) . '" target="_blank" rel="noopener">';
			echo '<i class="ri-link"></i>';
			echo '<span>' . esc_html( $event->slug ) . '</span>';
			echo '</a>';
			echo '</div>';
			echo '</div>';
			if ( ! empty( $assigned_name ) ) {
				echo '<div class="lc-event-owner">';
				echo esc_html__( 'Asignado a', 'agenda-lite' ) . ' ' . esc_html( $assigned_name );
				if ( ! empty( $assigned_extra ) ) {
					$extra_count   = count( $assigned_extra );
					$extra_text    = '+' . $extra_count . ' ' . esc_html( _n( 'más', 'más', $extra_count, 'agenda-lite' ) );
					$extra_tooltip = implode( ', ', $assigned_extra );
					echo ' <button type="button" class="lc-event-owner-more lc-tooltip-fallback" data-lc-tooltip-content="' . esc_attr( $extra_tooltip ) . '" title="' . esc_attr( $extra_tooltip ) . '">' . esc_html( $extra_text ) . '</button>';
				}
				echo '</div>';
			}
			if ( ! empty( $desc ) ) {
				echo '<div class="lc-event-sub">' . esc_html( $desc ) . '</div>';
			}
			echo '<div class="lc-event-tags">';
			echo '<span class="lc-event-tag"><i class="ri-time-line"></i>' . esc_html( $event->duration ) . ' min</span>';
			if ( $price_mode === 'onsite' ) {
				echo '<span class="lc-event-tag lc-event-tag--payment">';
				echo '<i class="ri-hand-coin-line"></i>';
				echo '<span>' . esc_html__( 'Pago presencial', 'agenda-lite' ) . '</span>';
				echo '</span>';
			} elseif ( $price_mode !== 'free' && ! empty( $selected_providers ) ) {
				foreach ( $selected_providers as $provider ) {
					$meta = $available_provider_map[ $provider ] ?? null;
					if ( ! $meta ) {
						continue;
					}
					echo '<span class="lc-event-tag lc-event-tag--payment">';
					if ( ! empty( $meta['logo'] ) ) {
						echo '<img src="' . esc_url( $meta['logo'] ) . '" alt="' . esc_attr( $meta['label'] ) . '" />';
					}
					echo '<span>' . esc_html( $meta['label'] ) . '</span>';
					echo '</span>';
				}
			}
			foreach ( $effective_location_modes as $location_mode ) {
				$location_mode = sanitize_key( (string) $location_mode );
				$location_item = $location_labels[ $location_mode ] ?? array(
					'label' => 'Otro',
					'icon'  => 'ri-links-line',
				);
				echo '<span class="lc-event-tag lc-event-tag--location">';
				if ( ! empty( $location_item['logo'] ) ) {
					echo '<img src="' . esc_url( $location_item['logo'] ) . '" alt="' . esc_attr( $location_item['label'] ) . '" />';
				} else {
					echo '<i class="' . esc_attr( $location_item['icon'] ) . '"></i>';
				}
				echo '<span>' . esc_html( $location_item['label'] ) . '</span>';
				echo '</span>';
			}
			echo '</div>';
			echo '</div>';
			echo '<div class="lc-event-actions">';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;">';
			wp_nonce_field( 'litecal_toggle_event_status' );
			echo '<input type="hidden" name="action" value="litecal_toggle_event_status" />';
			echo '<input type="hidden" name="id" value="' . esc_attr( $event->id ) . '" />';
			echo '<label class="lc-toggle-row lc-toggle-row-left lc-event-toggle">';
			echo '<input type="hidden" name="status" value="inactive" />';
			echo '<span class="lc-switch"><input type="checkbox" name="status" value="active" ' . checked( 'active', $event->status, false ) . ' data-lc-auto-submit><span></span></span>';
			echo '<span>' . ( $event->status === 'active' ? 'Activo' : 'Inactivo' ) . '</span>';
			echo '</label>';
			echo '</form>';
			echo '<a class="button" href="' . esc_url( $edit_url ) . '">Editar</a>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;">';
			wp_nonce_field( 'litecal_duplicate_event' );
			echo '<input type="hidden" name="action" value="litecal_duplicate_event" />';
			echo '<input type="hidden" name="id" value="' . esc_attr( $event->id ) . '" />';
			echo '<button class="button">Duplicar</button>';
			echo '</form>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;" data-lc-confirm-delete>';
			wp_nonce_field( 'litecal_delete_event' );
			echo '<input type="hidden" name="action" value="litecal_delete_event" />';
			echo '<input type="hidden" name="id" value="' . esc_attr( $event->id ) . '" />';
			echo '<button class="button button-link-delete">Eliminar</button>';
			echo '</form>';
			echo '</div>';
			echo '</div>';
		}
		if ( ! $events ) {
			echo '<p class="description">' . esc_html__( 'Sin servicios aún.', 'agenda-lite' ) . '</p>';
		}
		echo '</div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-lc-service-order-form>';
		wp_nonce_field( 'litecal_save_event_order' );
		echo '<input type="hidden" name="action" value="litecal_save_event_order" />';
		echo '<input type="hidden" name="ids" value="" data-lc-service-order-ids />';
		echo '</form>';
		echo '</div>';
		echo '</div>';
		echo '</div>';
		self::shell_end();
	}

	private static function ordered_events( array $events ) {
		if ( empty( $events ) ) {
			return array();
		}
		$order    = get_option( 'litecal_event_order', array() );
		$order    = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', (array) $order ),
					static function ( $id ) {
						return $id > 0;
					}
				)
			)
		);
		$position = array_flip( $order );
		usort(
			$events,
			static function ( $a, $b ) use ( $position ) {
				$a_id  = (int) ( $a->id ?? 0 );
				$b_id  = (int) ( $b->id ?? 0 );
				$a_pos = array_key_exists( $a_id, $position ) ? (int) $position[ $a_id ] : PHP_INT_MAX;
				$b_pos = array_key_exists( $b_id, $position ) ? (int) $position[ $b_id ] : PHP_INT_MAX;
				if ( $a_pos !== $b_pos ) {
					return $a_pos <=> $b_pos;
				}
				$a_created = (string) ( $a->created_at ?? '' );
				$b_created = (string) ( $b->created_at ?? '' );
				if ( $a_created !== $b_created ) {
					return strcmp( $b_created, $a_created );
				}
				return $b_id <=> $a_id;
			}
		);
		return $events;
	}

	private static function normalize_event_order( array $ordered_ids = array() ) {
		$events = (array) Events::all();
		if ( empty( $events ) ) {
			return array();
		}
		$valid_ids = array();
		foreach ( $events as $event ) {
			$id = (int) ( $event->id ?? 0 );
			if ( $id > 0 ) {
				$valid_ids[ $id ] = true;
			}
		}

		$result = array();
		foreach ( $ordered_ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 || ! isset( $valid_ids[ $id ] ) ) {
				continue;
			}
			$result[ $id ] = true;
		}
		foreach ( self::ordered_events( $events ) as $event ) {
			$id = (int) ( $event->id ?? 0 );
			if ( $id > 0 ) {
				$result[ $id ] = true;
			}
		}
		return array_keys( $result );
	}

	public static function save_event_order() {
		if ( ! self::can_manage_events() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_event_order' );
		$raw_ids     = sanitize_text_field( trim( (string) wp_unslash( $_POST['ids'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized on this line.
		$ordered_ids = array();
		if ( $raw_ids !== '' ) {
			$ordered_ids = array_values(
				array_filter(
					array_map( 'intval', explode( ',', $raw_ids ) ),
					static function ( $id ) {
						return $id > 0;
					}
				)
			);
		}
		$normalized = self::normalize_event_order( $ordered_ids );
		update_option( 'litecal_event_order', $normalized, false );
		self::flash_notice( esc_html__( 'Orden de servicios actualizado.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( Helpers::admin_url( 'events' ) );
		exit;
	}

	private static function ordered_employees( array $employees ) {
		if ( empty( $employees ) ) {
			return array();
		}
		$order    = get_option( 'litecal_employee_order', array() );
		$order    = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', (array) $order ),
					static function ( $id ) {
						return $id > 0;
					}
				)
			)
		);
		$position = array_flip( $order );
		usort(
			$employees,
			static function ( $a, $b ) use ( $position ) {
				$a_id  = (int) ( $a->id ?? 0 );
				$b_id  = (int) ( $b->id ?? 0 );
				$a_pos = array_key_exists( $a_id, $position ) ? (int) $position[ $a_id ] : PHP_INT_MAX;
				$b_pos = array_key_exists( $b_id, $position ) ? (int) $position[ $b_id ] : PHP_INT_MAX;
				if ( $a_pos !== $b_pos ) {
					return $a_pos <=> $b_pos;
				}
				$a_name = trim( (string) ( $a->name ?? '' ) );
				$b_name = trim( (string) ( $b->name ?? '' ) );
				return strcasecmp( $a_name, $b_name );
			}
		);
		return $employees;
	}

	private static function normalize_employee_order( array $ordered_ids = array() ) {
		$employees = (array) Employees::all_booking_managers( true );
		if ( empty( $employees ) ) {
			return array();
		}
		$valid_ids = array();
		foreach ( $employees as $employee ) {
			$id = (int) ( $employee->id ?? 0 );
			if ( $id > 0 ) {
				$valid_ids[ $id ] = true;
			}
		}
		$result = array();
		foreach ( $ordered_ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 || ! isset( $valid_ids[ $id ] ) ) {
				continue;
			}
			$result[ $id ] = true;
		}
		foreach ( self::ordered_employees( $employees ) as $employee ) {
			$id = (int) ( $employee->id ?? 0 );
			if ( $id > 0 ) {
				$result[ $id ] = true;
			}
		}
		return array_keys( $result );
	}

	public static function save_employee_order() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_employee_order' );
		$raw_ids     = sanitize_text_field( trim( (string) wp_unslash( $_POST['ids'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized on this line.
		$ordered_ids = array();
		if ( $raw_ids !== '' ) {
			$ordered_ids = array_values(
				array_filter(
					array_map( 'intval', explode( ',', $raw_ids ) ),
					static function ( $id ) {
						return $id > 0;
					}
				)
			);
		}
		$normalized = self::normalize_employee_order( $ordered_ids );
		update_option( 'litecal_employee_order', $normalized, false );
		self::flash_notice( esc_html__( 'Orden de profesionales actualizado.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( Helpers::admin_url( 'employees' ) );
		exit;
	}

	private static function ordered_schedules( array $schedules ) {
		if ( empty( $schedules ) ) {
			return array();
		}
		$order    = get_option( 'litecal_schedule_order', array() );
		$order    = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_text_field', (array) $order ),
					static function ( $id ) {
						return $id !== '';
					}
				)
			)
		);
		$position = array_flip( $order );
		uksort(
			$schedules,
			static function ( $a, $b ) use ( $position, $schedules ) {
				$a_key     = (string) $a;
				$b_key     = (string) $b;
				$a_pos_key = sanitize_text_field( $a_key );
				$b_pos_key = sanitize_text_field( $b_key );
				$a_pos     = array_key_exists( $a_pos_key, $position ) ? (int) $position[ $a_pos_key ] : PHP_INT_MAX;
				$b_pos     = array_key_exists( $b_pos_key, $position ) ? (int) $position[ $b_pos_key ] : PHP_INT_MAX;
				if ( $a_pos !== $b_pos ) {
					return $a_pos <=> $b_pos;
				}
				$a_name = trim( (string) ( $schedules[ $a_key ]['name'] ?? $a_key ) );
				$b_name = trim( (string) ( $schedules[ $b_key ]['name'] ?? $b_key ) );
				return strcasecmp( $a_name, $b_name );
			}
		);
		return $schedules;
	}

	private static function normalize_schedule_order( array $ordered_ids = array() ) {
		$schedules = self::ordered_schedules( (array) get_option( 'litecal_schedules', array() ) );
		if ( empty( $schedules ) ) {
			return array();
		}
		$valid_keys = array();
		foreach ( array_keys( $schedules ) as $sid ) {
			$sid = sanitize_text_field( (string) $sid );
			if ( $sid !== '' ) {
				$valid_keys[ $sid ] = true;
			}
		}
		$result = array();
		foreach ( $ordered_ids as $sid ) {
			$sid = sanitize_text_field( (string) $sid );
			if ( $sid === '' || ! isset( $valid_keys[ $sid ] ) ) {
				continue;
			}
			$result[ $sid ] = true;
		}
		foreach ( array_keys( $schedules ) as $sid ) {
			$sid = sanitize_text_field( (string) $sid );
			if ( $sid !== '' ) {
				$result[ $sid ] = true;
			}
		}
		return array_keys( $result );
	}

	public static function save_schedule_order() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_schedule_order' );
		$raw_ids     = sanitize_text_field( trim( (string) wp_unslash( $_POST['ids'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input sanitized on this line.
		$ordered_ids = array();
		if ( $raw_ids !== '' ) {
			$ordered_ids = array_values(
				array_filter(
					array_map( 'sanitize_text_field', explode( ',', $raw_ids ) ),
					static function ( $id ) {
						return $id !== '';
					}
				)
			);
		}
		$normalized = self::normalize_schedule_order( $ordered_ids );
		update_option( 'litecal_schedule_order', $normalized, false );
		self::flash_notice( esc_html__( 'Orden de horarios actualizado.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( Helpers::admin_url( 'availability' ) );
		exit;
	}

	public static function toggle_event_status() {
		if ( ! self::can_manage_events() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_toggle_event_status' );
		$id = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		if ( $id ) {
			$status = ( isset( $_POST['status'] ) && $_POST['status'] === 'active' ) ? 'active' : 'draft';
			$event  = Events::get( $id );
			if ( $status === 'active' && $event && self::event_requires_presential_address( $event ) ) {
				Events::update( $id, array( 'status' => 'draft' ) );
				self::flash_notice( esc_html__( 'Debes ingresar la dirección cuando Presencial está activo.', 'agenda-lite' ), 'error' );
			} elseif ( $status === 'active' && ! self::event_has_active_employee( $id ) ) {
				Events::update( $id, array( 'status' => 'draft' ) );
				self::flash_notice( esc_html__( 'Para activar el servicio debes asignar un profesional activo.', 'agenda-lite' ), 'error' );
			} else {
				Events::update( $id, array( 'status' => $status ) );
			}
		}
		wp_safe_redirect( Helpers::admin_url( 'events' ) );
		exit;
	}

	private static function event_requires_presential_address( $event ) {
		if ( ! $event ) {
			return false;
		}
		$options = json_decode( (string) ( $event->options ?? '[]' ), true );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		$location_modes = isset( $options['location_modes'] ) && is_array( $options['location_modes'] )
			? array_values( array_filter( array_map( 'sanitize_key', $options['location_modes'] ) ) )
			: array();
		if ( empty( $location_modes ) ) {
			$legacy_location = sanitize_key( (string) ( $event->location ?? '' ) );
			$location_modes  = $legacy_location !== '' ? array( $legacy_location ) : array( 'presencial' );
		}
		$has_presencial = in_array( 'presencial', $location_modes, true );
		return $has_presencial && trim( (string) ( $event->location_details ?? '' ) ) === '';
	}

	public static function event_detail() {
		if ( ! self::can_manage_events() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		$event_id = sanitize_text_field( wp_unslash( $_GET['event_id'] ?? '' ) );
		if ( $event_id === 'new' ) {
			if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'litecal_create_event' ) ) {
				wp_die( esc_html__( 'Solicitud inválida.', 'agenda-lite' ) );
			}
			$new_id           = Events::create(
				array(
					'title'    => 'Nuevo servicio',
					'slug'     => 'nuevo-servicio-' . wp_rand( 100, 999 ),
					'status'   => 'draft',
					'location' => 'presencial',
				)
			);
			$event_id         = $new_id;
			$_GET['event_id'] = $new_id;
			$_GET['tab']      = 'config';
		}

		$event = Events::get( (int) $event_id );
		if ( ! $event ) {
			self::shell_start( 'events' );
			echo '<div class="lc-admin">';
			echo '<h1>' . esc_html__( 'Servicio', 'agenda-lite' ) . '</h1>';
			echo '<div class="lc-card">';
			echo '<p class="description">' . esc_html__( 'Selecciona un servicio desde Servicios para editarlo.', 'agenda-lite' ) . '</p>';
			echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'events' ) ) . '">' . esc_html__( 'Volver a Servicios', 'agenda-lite' ) . '</a>';
			echo '</div>';
			echo '</div>';
			self::shell_end();
			return;
		}
		$tab                = sanitize_text_field( wp_unslash( $_GET['tab'] ?? 'config' ) );
		if ( $tab === 'availability' ) {
			$tab = 'config';
		}
		$employees          = Employees::all_booking_managers( true );
		$selected_employees = array_map( 'intval', wp_list_pluck( Events::employees( $event->id ), 'id' ) );
		$options            = json_decode( $event->options ?: '[]', true );
		$custom_fields      = json_decode( $event->custom_fields ?: '[]', true );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		if ( ! is_array( $custom_fields ) ) {
			$custom_fields = array();
		}
		$has_pending_employee_selection = false;
		$pending_event_settings         = self::take_event_settings_draft( $event->id, $tab );
		if ( $tab === 'config' && ! empty( $pending_event_settings ) ) {
			if ( ! empty( $pending_event_settings['data'] ) && is_array( $pending_event_settings['data'] ) ) {
				foreach ( $pending_event_settings['data'] as $draft_key => $draft_value ) {
					$event->{$draft_key} = $draft_value;
				}
			}
			if ( ! empty( $pending_event_settings['options'] ) && is_array( $pending_event_settings['options'] ) ) {
				$options = array_replace( $options, $pending_event_settings['options'] );
			}
			if ( array_key_exists( 'selected_employees', $pending_event_settings ) && is_array( $pending_event_settings['selected_employees'] ) ) {
				$selected_employees = array_values( array_map( 'intval', $pending_event_settings['selected_employees'] ) );
			}
			$has_pending_employee_selection = ! empty( $pending_event_settings['selected_employees_explicit'] );
		}
		$base_field_labels = self::event_base_field_labels( $options );
		$integrations      = get_option( 'litecal_integrations', array() );

		self::shell_start( 'events' );
		echo '<div class="lc-admin lc-event-detail">';
		echo '<div class="lc-detail-header">';
		echo '<div class="lc-detail-title"><a href="' . esc_url( Helpers::admin_url( 'events' ) ) . '">←</a> ' . esc_html( $event->title ) . '</div>';
		echo '<div class="lc-detail-actions">';
		echo '<label class="lc-toggle-row lc-toggle-row-left">';
		echo '<input type="hidden" name="status_toggle" form="lc-event-form" value="0" />';
		echo '<span class="lc-switch"><input type="checkbox" name="status_toggle" form="lc-event-form" value="1" ' . checked( 'active', $event->status, false ) . '><span></span></span>';
		echo '<span>' . ( $event->status === 'active' ? esc_html__( 'Servicio Activo', 'agenda-lite' ) : esc_html__( 'Servicio desactivado', 'agenda-lite' ) ) . '</span>';
		echo '</label>';
		echo '<button class="button button-primary" type="submit" form="lc-event-form">' . esc_html__( 'Guardar', 'agenda-lite' ) . '</button>';
		echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'events' ) ) . '">' . esc_html__( 'Cancelar', 'agenda-lite' ) . '</a>';
		echo '</div>';
		echo '</div>';

		echo '<div class="lc-detail-layout">';
		echo '<aside class="lc-subnav">';
			$tabs = array(
				'config'       => array(
					'label' => __( 'Configuración del servicio', 'agenda-lite' ),
					/* translators: %d: service duration in minutes. */
					'desc'  => sprintf( esc_html__( '%d minutos', 'agenda-lite' ), (int) $event->duration ),
					'icon'  => 'ri-settings-3-line',
				),
				'limits'       => array(
					'label' => __( 'Límites', 'agenda-lite' ),
					'desc'  => __( 'Con qué frecuencia se puede reservar', 'agenda-lite' ),
					'icon'  => 'ri-shield-check-line',
				),
				'self_service' => array(
					'label' => __( 'Autogestión', 'agenda-lite' ),
					'desc'  => __( 'Políticas de reservas del cliente', 'agenda-lite' ),
					'icon'  => 'ri-user-settings-line',
				),
				'advanced'     => array(
					'label' => __( 'Campos personalizados', 'agenda-lite' ),
					'desc'  => __( 'Preguntas de la reserva', 'agenda-lite' ),
					'icon'  => 'ri-list-check-2',
				),
				'extras'       => array(
					'label' => __( 'Extras', 'agenda-lite' ),
					'desc'  => __( 'Límites y verificación', 'agenda-lite' ),
					'icon'  => 'ri-add-circle-line',
				),
				'code'         => array(
					'label' => __( 'Código', 'agenda-lite' ),
					'desc'  => __( 'Iframe', 'agenda-lite' ),
					'icon'  => 'ri-code-s-slash-line',
				),
			);
			foreach ( $tabs as $key => $item ) {
				$active = $tab === $key ? 'is-active' : '';
				$url    = Helpers::admin_url( 'event' ) . '&event_id=' . $event->id . '&tab=' . $key;
				echo '<a class="lc-subnav-item ' . esc_attr( $active ) . '" href="' . esc_url( $url ) . '">';
				echo '<span class="lc-subnav-title">';
				if ( ! empty( $item['icon'] ) ) {
					echo '<i class="' . esc_attr( $item['icon'] ) . ' lc-subnav-icon"></i>';
				}
				echo esc_html( $item['label'] ) . '</span>';
				echo '<small>' . esc_html( $item['desc'] ) . '</small>';
				echo '</a>';
			}
			echo '</aside>';

			echo '<div class="lc-detail-content">';
			echo '<form id="lc-event-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'litecal_save_event_settings' );
			echo '<input type="hidden" name="action" value="litecal_save_event_settings" />';
			echo '<input type="hidden" name="id" value="' . esc_attr( $event->id ) . '" />';
			echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';

			if ( $tab === 'config' ) {
				$settings             = get_option( 'litecal_settings', array() );
				$currency             = $settings['currency'] ?? 'USD';
				$price_mode           = $options['price_mode'] ?? 'free';
				$partial_percent      = (int) ( $options['partial_percent'] ?? 30 );
				$partial_fixed_amount = $options['partial_fixed_amount'] ?? '';
				if ( ! in_array( $partial_percent, array( 10, 20, 30, 40, 50, 60, 70, 80, 90 ), true ) ) {
					$partial_percent = 30;
				}
				$currency_meta = self::currency_meta( $currency );

				echo '<div class="lc-card" id="lc-location-section">';
				echo '<label>' . esc_html__( 'Título', 'agenda-lite' ) . '</label><input name="title" value="' . esc_attr( $event->title ) . '" />';
				echo '<label>' . esc_html__( 'Descripción', 'agenda-lite' ) . '</label>';
				echo '<div class="lc-richtext" data-lc-richtext>';
				echo '<div class="lc-richtext-toolbar">';
				echo '<button type="button" class="button" data-lc-rt-action="bold"><strong>B</strong></button>';
				echo '<button type="button" class="button" data-lc-rt-action="italic"><em>I</em></button>';
				echo '<button type="button" class="button" data-lc-rt-action="link">' . esc_html__( 'Link', 'agenda-lite' ) . '</button>';
				echo '</div>';
				echo '<div class="lc-richtext-editor" contenteditable="true" data-lc-rt-editor>' . wp_kses_post( wpautop( (string) ( $event->description ?? '' ) ) ) . '</div>';
				echo '<textarea name="description" data-lc-rt-input style="display:none;">' . esc_textarea( $event->description ?? '' ) . '</textarea>';
				echo '</div>';
				echo '<p class="description">' . esc_html__( 'Puedes usar párrafos, saltos de línea, listas, negritas, cursivas y enlaces.', 'agenda-lite' ) . '</p>';
				$base_url = trailingslashit( home_url() );
				echo '<label>' . esc_html__( 'URL', 'agenda-lite' ) . '</label>';
				echo '<div class="lc-url-input">';
				echo '<span class="lc-url-prefix">' . esc_html( $base_url ) . '</span>';
				echo '<input class="lc-url-slug" name="slug" value="' . esc_attr( $event->slug ) . '" placeholder="slug-del-servicio" />';
				echo '</div>';
				echo '</div>';

				echo '<div class="lc-card">';
				echo '<label>' . esc_html__( 'Duración', 'agenda-lite' ) . '</label><select name="duration" class="lc-full-select lc-duration-select">';
				for ( $i = 15; $i <= 240; $i += 5 ) {
					echo '<option value="' . esc_attr( $i ) . '" ' . selected( (int) $event->duration, $i, false ) . '>' . esc_html( $i ) . ' ' . esc_html__( 'min', 'agenda-lite' ) . '</option>';
				}
				echo '</select>';
				echo '</div>';

				echo '<div class="lc-card" id="lc-payments-section">';
				echo '<label>' . esc_html__( 'Medios de pago', 'agenda-lite' ) . '</label>';
				echo '<label>' . esc_html__( 'Precio de la reserva', 'agenda-lite' ) . '</label>';
				echo '<select name="price_mode" data-lc-price-mode class="lc-full-select">';
				$price_modes = array(
					'free'            => __( 'Gratis', 'agenda-lite' ),
					'total'           => __( 'Precio total', 'agenda-lite' ),
					'partial_percent' => __( 'Pago parcial según un porcentaje', 'agenda-lite' ),
					'partial_fixed'   => __( 'Pago parcial según un monto fijado', 'agenda-lite' ),
					'onsite'          => __( 'Pago presencial', 'agenda-lite' ),
				);
				foreach ( $price_modes as $key => $label ) {
					echo '<option value="' . esc_attr( $key ) . '" ' . selected( $price_mode, $key, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select>';

				echo '<div class="lc-payment-price" data-lc-price-wrap>';
				$price_regular = $options['price_regular'] ?? ( $event->price ?? 0 );
				$price_sale    = $options['price_sale'] ?? '';
				echo '<label>' . esc_html__( 'Precio normal', 'agenda-lite' ) . '</label>';
				echo '<div class="lc-price-input lc-price-input-row">';
				echo '<span class="lc-price-prefix">' . esc_html( strtoupper( $currency ) ) . '</span>';
				echo '<input name="price_regular" value="' . esc_attr( self::format_money( $price_regular, $currency ) ) . '" placeholder="' . esc_attr( $currency_meta['example'] ) . '" />';
				echo '</div>';
				echo '<label>' . esc_html__( 'Precio de oferta (opcional)', 'agenda-lite' ) . '</label>';
				echo '<div class="lc-price-input lc-price-input-row">';
				echo '<span class="lc-price-prefix">' . esc_html( strtoupper( $currency ) ) . '</span>';
				echo '<input name="price_sale" value="' . esc_attr( $price_sale !== '' ? self::format_money( $price_sale, $currency ) : '' ) . '" placeholder="' . esc_attr( $currency_meta['example'] ) . '" />';
				echo '</div>';
				echo '</div>';

				echo '<div class="lc-payment-partial" data-lc-partial-wrap>';
				echo '<label>' . esc_html__( 'Porcentaje a cobrar', 'agenda-lite' ) . '</label>';
				echo '<select name="partial_percent" class="lc-full-select">';
				for ( $i = 10; $i <= 90; $i += 10 ) {
					echo '<option value="' . esc_attr( $i ) . '" ' . selected( $partial_percent, $i, false ) . '>' . esc_html( $i ) . '%</option>';
				}
				echo '</select>';
				echo '</div>';
				echo '<div class="lc-payment-fixed" data-lc-fixed-wrap>';
				echo '<label>' . esc_html__( 'Monto fijo a cobrar', 'agenda-lite' ) . '</label>';
				echo '<div class="lc-price-input lc-price-input-row">';
				echo '<span class="lc-price-prefix">' . esc_html( strtoupper( $currency ) ) . '</span>';
				echo '<input name="partial_fixed_amount" value="' . esc_attr( $partial_fixed_amount !== '' ? self::format_money( $partial_fixed_amount, $currency ) : '' ) . '" placeholder="' . esc_attr( $currency_meta['example'] ) . '" />';
				echo '</div>';
				echo '</div>';
				echo '<div class="lc-payment-onsite" data-lc-onsite-wrap>';
				echo '<p class="description">' . esc_html__( 'La reserva se confirma sin pagar online. El cliente pagará de forma presencial al momento de la cita.', 'agenda-lite' ) . '</p>';
				echo '</div>';

				$active_payments = self::payment_methods_for_event( $currency, array(), null );
				echo '<div class="lc-payments-wrap" data-lc-payments-wrap>';
				if ( $active_payments ) {
					$selected_payments = $options['payment_providers'] ?? array();
					if ( ! is_array( $selected_payments ) ) {
						$selected_payments = array_filter( array_map( 'trim', explode( ',', (string) $selected_payments ) ) );
					}
					$active_payment_keys = array_column( $active_payments, 'key' );
					$selected_payments   = array_values( array_intersect( $selected_payments, $active_payment_keys ) );
					if ( ! $selected_payments ) {
						$selected_payments = $active_payment_keys;
					}

					$payment_map = array();
					foreach ( $active_payments as $payment ) {
						$payment_map[ $payment['key'] ] = $payment;
					}
					$ordered_payments = array();
					foreach ( $selected_payments as $pid ) {
						if ( isset( $payment_map[ $pid ] ) ) {
							$ordered_payments[] = $payment_map[ $pid ];
							unset( $payment_map[ $pid ] );
						}
					}
					foreach ( $payment_map as $payment ) {
						$ordered_payments[] = $payment;
					}

					echo '<div class="lc-event-payments-list" data-lc-event-payments-list>';
					foreach ( $ordered_payments as $payment ) {
						$enabled = in_array( $payment['key'], $selected_payments, true );
						echo '<div class="lc-event-payment-row is-draggable" data-lc-payment-key="' . esc_attr( $payment['key'] ) . '" draggable="true">';
						echo '<div>';
						echo '<div class="lc-event-payment-title">';
						echo '<span class="lc-drag-handle">⋮⋮</span>';
						if ( ! empty( $payment['logo'] ) ) {
							echo '<img class="lc-event-payment-logo" src="' . esc_url( $payment['logo'] ) . '" alt="' . esc_attr( $payment['label'] ) . '" />';
						} else {
							echo '<i class="ri-bank-card-line"></i>';
						}
						echo '<span>' . esc_html( $payment['label'] ) . '</span>';
						echo '</div>';
						if ( ! empty( $payment['desc'] ) ) {
							echo '<div class="lc-event-payment-sub">' . esc_html( $payment['desc'] ) . '</div>';
						}
						echo '</div>';
						echo '<div class="lc-event-payment-actions">';
						echo '<label class="lc-toggle-row lc-toggle-row-left">';
						echo '<span class="lc-switch"><input type="checkbox" name="payment_providers[]" value="' . esc_attr( $payment['key'] ) . '" data-lc-payment-toggle ' . checked( $enabled, true, false ) . '><span></span></span>';
						echo '<span data-lc-payment-status>' . ( $enabled ? esc_html__( 'Mostrar', 'agenda-lite' ) : esc_html__( 'Oculto', 'agenda-lite' ) ) . '</span>';
						echo '</label>';
						echo '</div>';
						echo '</div>';
					}
					echo '</div>';
				} else {
					echo '<div class="lc-empty-state"><div>' . esc_html__( 'No hay medios de pago asignados.', 'agenda-lite' ) . '</div></div>';
				}
				echo '<div class="lc-section-footer">';
				echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'integrations' ) ) . '">' . esc_html__( 'Gestionar integraciones', 'agenda-lite' ) . '</a>';
				echo '<span>' . esc_html__( 'Activa tus medios de pago desde Integraciones.', 'agenda-lite' ) . '</span>';
				echo '</div>';
				echo '</div>';
				echo '</div>';

				echo '<div class="lc-card" id="lc-location-section">';
				echo '<label>' . esc_html__( 'Ubicación', 'agenda-lite' ) . '</label>';
				$available_modes     = array(
					'presencial' => array(
						'label' => __( 'Presencial', 'agenda-lite' ),
						'icon'  => 'ri-map-pin-3-line',
					),
				);
					// Meeting integrations are provided by separate add-ons when available.
					if ( defined( 'LITECAL_PRO_PATH' ) ) {
						$integrations        = get_option( 'litecal_integrations', array() );
						$google_meet_allowed = (bool) apply_filters( 'litecal_google_meet_location_available', false, $event );
					if ( $google_meet_allowed ) {
						$available_modes['google_meet'] = array(
							'label' => __( 'Google Meet', 'agenda-lite' ),
							'logo'  => LITECAL_URL . 'assets/logos/googlemeet.svg',
						);
					}
					if ( ! empty( $integrations['zoom'] ) ) {
						$available_modes['zoom'] = array(
							'label' => __( 'Zoom', 'agenda-lite' ),
							'logo'  => LITECAL_URL . 'assets/logos/zoom.svg',
						);
					}
				}
				$enabled_modes = isset( $options['location_modes'] ) && is_array( $options['location_modes'] ) ? $options['location_modes'] : null;
				if ( empty( $enabled_modes ) ) {
					$legacy        = $event->location ?: 'presencial';
					$enabled_modes = array( $legacy );
				}
			$enabled_modes = array_values( array_intersect( $enabled_modes, array_keys( $available_modes ) ) );
			if ( empty( $enabled_modes ) ) {
				$enabled_modes = array( 'presencial' );
			}
			if ( 'onsite' === $price_mode ) {
				$enabled_modes = array( 'presencial' );
			}
			$details_presencial = $event->location_details ?? '';
			echo '<div class="lc-location-options" data-lc-location-modes>';
			foreach ( $available_modes as $mode_key => $mode_item ) {
				$is_checked  = in_array( $mode_key, $enabled_modes, true );
				$is_disabled = ( 'onsite' === $price_mode && 'presencial' !== $mode_key );
				echo '<label class="lc-location-card' . ( $is_disabled ? ' is-disabled' : '' ) . '">';
				echo '<input type="checkbox" class="lc-location-check" name="location_modes[]" value="' . esc_attr( $mode_key ) . '"' . checked( $is_checked, true, false ) . ( $is_disabled ? ' disabled' : '' ) . ' />';
					echo '<span class="lc-option-meta lc-location-option">';
					if ( ! empty( $mode_item['logo'] ) ) {
						echo '<img src="' . esc_url( $mode_item['logo'] ) . '" alt="' . esc_attr( $mode_item['label'] ) . '" class="lc-location-logo" />';
					} else {
						echo '<i class="' . esc_attr( $mode_item['icon'] ) . '"></i>';
					}
					echo '<span>' . esc_html( $mode_item['label'] ) . '</span>';
					echo '</span>';
					echo '</label>';
				}
				echo '</div>';
				$presencial_hidden = in_array( 'presencial', $enabled_modes, true ) ? '' : ' is-hidden';
				echo '<div class="lc-location-details-wrap' . esc_attr( $presencial_hidden ) . '" data-lc-location-details="presencial">';
				echo '<label class="lc-location-details">' . esc_html__( 'Dirección', 'agenda-lite' ) . '</label>';
				echo '<input class="lc-location-details" name="location_details" value="' . esc_attr( $details_presencial ) . '" />';
				echo '</div>';

				echo '<div class="lc-section-footer">';
				echo '<span>' . esc_html__( 'Activa uno o varios modos de atención para este servicio.', 'agenda-lite' ) . '</span>';
				echo '</div>';
				echo '</div>';
				echo '<div class="lc-card" id="lc-team-section">';
				echo '<label>' . esc_html__( 'Profesionales', 'agenda-lite' ) . '</label>';
				if ( $employees ) {
					$employee_ids       = array_map(
						static function ( $item ) {
							return (int) ( $item->id ?? 0 );
						},
						$employees
					);
					$selected_employees = array_values( array_intersect( $selected_employees, $employee_ids ) );
					if ( empty( $selected_employees ) && ! $has_pending_employee_selection && ! empty( $employees[0]->id ) ) {
						$selected_employees = array( (int) $employees[0]->id );
					}
					if ( ! empty( $selected_employees ) ) {
						$selected_employees = array( (int) $selected_employees[0] );
					}
					echo '<input type="hidden" name="employee_order" value="' . esc_attr( implode( ',', $selected_employees ) ) . '" data-lc-team-order-input />';
					echo '<div class="lc-event-payments-list lc-event-team-list" data-lc-event-team-list data-lc-team-max="1">';
					foreach ( $employees as $employee ) {
						$parts       = preg_split( '/\s+/', trim( $employee->name ) );
						$initials    = strtoupper( substr( $parts[0] ?? '', 0, 1 ) . substr( $parts[1] ?? '', 0, 1 ) );
						$color_class = self::avatar_color( $employee->name );
						$is_selected = in_array( (int) $employee->id, $selected_employees, true );
						echo '<div class="lc-event-payment-row lc-event-team-row" data-lc-team-id="' . esc_attr( (int) $employee->id ) . '">';
						echo '<div>';
						echo '<div class="lc-event-payment-title">';
						echo '<span class="lc-event-team-avatar">';
						if ( ! empty( $employee->avatar_url ) ) {
							echo '<img src="' . esc_url( $employee->avatar_url ) . '" alt="' . esc_attr( $employee->name ) . '" />';
						} else {
							echo '<span class="lc-avatar lc-avatar-sm lc-avatar-badge ' . esc_attr( $color_class ) . '">' . esc_html( $initials ?: '•' ) . '</span>';
						}
						echo '</span>';
						echo '<span>' . esc_html( $employee->name ) . '</span>';
						echo '</div>';
						echo '<div class="lc-event-payment-sub">' . esc_html( $employee->email ) . '</div>';
						echo '</div>';
						echo '<div class="lc-event-payment-actions">';
						echo '<label class="lc-toggle-row lc-toggle-row-left">';
						echo '<span class="lc-switch"><input type="checkbox" name="employees[]" value="' . esc_attr( (int) $employee->id ) . '" data-lc-team-toggle ' . checked( $is_selected, true, false ) . '><span></span></span>';
						echo '<span data-lc-team-status>' . ( $is_selected ? esc_html__( 'Asignado', 'agenda-lite' ) : esc_html__( 'No asignado', 'agenda-lite' ) ) . '</span>';
						echo '</label>';
						echo '</div>';
						echo '</div>';
					}
					echo '</div>';
				} else {
					echo '<div class="lc-empty-state"><div>' . esc_html__( 'No hay usuarios con rol Gestor de reservas o Administrador.', 'agenda-lite' ) . '</div></div>';
				}
				echo '<div class="lc-section-footer">';
				echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'employees' ) ) . '">' . esc_html__( 'Gestionar profesionales', 'agenda-lite' ) . '</a>';
				echo '<span>' . esc_html__( 'Selecciona quién atenderá este servicio.', 'agenda-lite' ) . '</span>';
				echo '</div>';
				echo '</div>';

				echo '<div class="lc-card" id="lc-custom-fields-section">';
				echo '<label>' . esc_html__( 'Campos personalizados', 'agenda-lite' ) . '</label>';
				$advanced_url = Helpers::admin_url( 'event' ) . '&event_id=' . $event->id . '&tab=advanced';
				if ( empty( $custom_fields ) ) {
					echo '<div class="lc-empty-state">';
					echo '<div>' . esc_html__( 'No hay campos personalizados.', 'agenda-lite' ) . '</div>';
					echo '</div>';
				} else {
					echo '<div class="lc-compact-list">';
					foreach ( $custom_fields as $field ) {
						if ( isset( $field['enabled'] ) && ! $field['enabled'] ) {
							continue;
						}
						$label      = $field['label'] ?? $field['key'];
						$type       = sanitize_key( (string) ( $field['type'] ?? 'short_text' ) );
						$type_label = self::custom_field_type_label( $type );
						$required   = self::is_structural_custom_field_type( $type )
						? __( 'Elemento visual', 'agenda-lite' )
						: ( ! empty( $field['required'] ) ? __( 'Requerido', 'agenda-lite' ) : __( 'Opcional', 'agenda-lite' ) );
						echo '<div class="lc-compact-row">';
						echo '<div><strong>' . esc_html( $label ) . '</strong><div class="description">' . esc_html( $type_label . ' · ' . $required ) . '</div></div>';
						echo '</div>';
					}
					echo '</div>';
				}
				echo '<div class="lc-section-footer">';
				echo '<a class="button" href="' . esc_url( $advanced_url ) . '">' . esc_html__( 'Editar campos', 'agenda-lite' ) . '</a>';
				echo '<span>' . esc_html__( 'Configura preguntas personalizadas para tu servicio.', 'agenda-lite' ) . '</span>';
				echo '</div>';
				echo '</div>';
			}

			if ( $tab === 'code' ) {
				$event_url = trailingslashit( home_url( $event->slug ) );
				$iframe    = '<iframe src="' . esc_url( $event_url ) . '" width="100%" height="800" loading="lazy"></iframe>';
				echo '<div class="lc-card lc-code-card">';
				echo '<h3 class="lc-card-title">' . esc_html__( 'Código', 'agenda-lite' ) . '</h3>';
				echo '<p class="description">' . esc_html__( 'Copia y pega este código en tu sitio para mostrar el servicio.', 'agenda-lite' ) . '</p>';
				echo '<div class="lc-code-grid">';
				echo '<div class="lc-code-block">';
				echo '<label>' . esc_html__( 'Iframe', 'agenda-lite' ) . '</label>';
				echo '<p class="description">' . esc_html__( 'Copia y pega este código en HTML.', 'agenda-lite' ) . '</p>';
				echo '<textarea readonly rows="4">' . esc_textarea( $iframe ) . '</textarea>';
				echo '</div>';
				echo '</div>';
				echo '</div>';
			}

		if ( $tab === 'limits' ) {
				$gap_minutes = isset( $options['gap_between_bookings'] )
				? max( 0, (int) $options['gap_between_bookings'] )
				: max( 0, (int) $event->buffer_before, (int) $event->buffer_after );
				echo '<div class="lc-card">';
				echo '<label>' . esc_html__( 'Tiempo entre reservas', 'agenda-lite' ) . '</label>';
				echo '<p class="description">' . esc_html__( 'Minutos que se dejan entre una reserva y otra. Ej: termina 11:00 → siguiente desde 11:15.', 'agenda-lite' ) . '</p>';
				echo '<div class="lc-input-suffix"><input type="number" min="0" step="1" name="gap_between_bookings" value="' . esc_attr( $gap_minutes ) . '" /><span>' . esc_html__( 'Minutos', 'agenda-lite' ) . '</span></div>';
				echo '</div>';

				echo '<div class="lc-card">';
				echo '<label>' . esc_html__( 'Anticipación mínima para reservar', 'agenda-lite' ) . '</label>';
				echo '<p class="description">' . esc_html__( 'Evita reservas “para ya”. Define cuántas horas antes debe reservar el cliente como mínimo.', 'agenda-lite' ) . '</p>';
				echo '<div class="lc-input-suffix"><input type="number" name="notice_hours" value="' . esc_attr( $options['notice_hours'] ?? 2 ) . '" /><span>' . esc_html__( 'Horas', 'agenda-lite' ) . '</span></div>';
				echo '</div>';

			}

			if ( $tab === 'self_service' ) {
				echo '<div class="lc-card">';
				echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Autogestión', 'agenda-lite' ) . '</strong></div>';
					echo wp_kses( self::pro_feature_hint_html( __( 'La autogestión avanzada se configura desde Funciones adicionales.', 'agenda-lite' ) ), self::pro_hint_allowed_html() );
				echo '</div>';
			}

			if ( $tab === 'extras' ) {
				echo '<div class="lc-card">';
				echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Extras', 'agenda-lite' ) . '</strong></div>';
					echo wp_kses( self::pro_feature_hint_html( __( 'Las opciones avanzadas se configuran desde Funciones adicionales.', 'agenda-lite' ) ), self::pro_hint_allowed_html() );
				echo '</div>';
			}

			if ( $tab === 'advanced' ) {
				$ordered_custom_fields = array();
				$regular_fields        = array();
				foreach ( $custom_fields as $custom_field_item ) {
					if ( ! is_array( $custom_field_item ) ) {
						continue;
					}
					$current_type            = sanitize_key( (string) ( $custom_field_item['type'] ?? 'short_text' ) );
					$ordered_custom_fields[] = $custom_field_item;
					if ( ! self::is_structural_custom_field_type( $current_type ) ) {
						$regular_fields[] = $custom_field_item;
					}
				}
				$base_insert_index       = isset( $event_options['base_fields_insert_index'] ) ? (int) $event_options['base_fields_insert_index'] : -1;
				$base_insert_before_key  = sanitize_key( (string) ( $event_options['base_fields_insert_before_key'] ?? '' ) );
				$base_insert_after_key   = sanitize_key( (string) ( $event_options['base_fields_insert_after_key'] ?? '' ) );
				$base_insert_before_keys = array();
				if ( isset( $event_options['base_fields_before_keys'] ) && is_array( $event_options['base_fields_before_keys'] ) ) {
					foreach ( $event_options['base_fields_before_keys'] as $before_key_item ) {
						$clean_before_key = sanitize_key( (string) $before_key_item );
						if ( $clean_before_key !== '' ) {
							$base_insert_before_keys[] = $clean_before_key;
						}
					}
				}
				if ( ! empty( $base_insert_before_keys ) ) {
					$cursor_index = 0;
					$last_index   = -1;
					foreach ( $base_insert_before_keys as $before_key ) {
						for ( $i = $cursor_index; $i < count( $ordered_custom_fields ); $i++ ) {
							$candidate_key = sanitize_key( (string) ( $ordered_custom_fields[ $i ]['key'] ?? '' ) );
							if ( $candidate_key === $before_key ) {
								$last_index   = (int) $i;
								$cursor_index = (int) $i + 1;
								break;
							}
						}
					}
					$base_insert_index = max( 0, min( count( $ordered_custom_fields ), $last_index + 1 ) );
				} elseif ( $base_insert_after_key !== '' ) {
					$matched_indices = array();
					foreach ( $ordered_custom_fields as $index => $ordered_field ) {
						$ordered_key = sanitize_key( (string) ( $ordered_field['key'] ?? '' ) );
						if ( $ordered_key === $base_insert_after_key ) {
							$matched_indices[] = (int) $index;
						}
					}
					if ( ! empty( $matched_indices ) ) {
						$target_index      = max( 0, (int) $base_insert_index - 1 );
						$matched_after_idx = (int) $matched_indices[0];
						foreach ( $matched_indices as $matched_index ) {
							if ( abs( (int) $matched_index - $target_index ) < abs( (int) $matched_after_idx - $target_index ) ) {
								$matched_after_idx = (int) $matched_index;
							}
						}
						$base_insert_index = $matched_after_idx + 1;
					}
				} elseif ( $base_insert_before_key !== '' ) {
					$matched_indices = array();
					foreach ( $ordered_custom_fields as $index => $ordered_field ) {
						$ordered_key = sanitize_key( (string) ( $ordered_field['key'] ?? '' ) );
						if ( $ordered_key === $base_insert_before_key ) {
							$matched_indices[] = (int) $index;
						}
					}
					if ( ! empty( $matched_indices ) ) {
						$target_index      = max( 0, (int) $base_insert_index );
						$base_insert_index = (int) $matched_indices[0];
						foreach ( $matched_indices as $matched_index ) {
							if ( abs( (int) $matched_index - $target_index ) < abs( (int) $base_insert_index - $target_index ) ) {
								$base_insert_index = (int) $matched_index;
							}
						}
					}
				}
				if ( $base_insert_index < 0 ) {
					$base_insert_index = count( $ordered_custom_fields );
					foreach ( $ordered_custom_fields as $index => $ordered_field ) {
						$ordered_type = sanitize_key( (string) ( $ordered_field['type'] ?? 'short_text' ) );
						if ( ! self::is_structural_custom_field_type( $ordered_type ) ) {
							$base_insert_index = (int) $index;
							break;
						}
					}
				}
				$base_insert_index     = max( 0, min( count( $ordered_custom_fields ), (int) $base_insert_index ) );
				$ordered_before_fields = array();
				$ordered_after_fields  = array();
				foreach ( $ordered_custom_fields as $index => $ordered_field ) {
					if ( ! is_array( $ordered_field ) ) {
						continue;
					}
					$ordered_type = sanitize_key( (string) ( $ordered_field['type'] ?? 'short_text' ) );
					$zone         = sanitize_key( (string) ( $ordered_field['lc_zone'] ?? '' ) );
					if ( ! in_array( $zone, array( 'before_base', 'after_base' ), true ) ) {
						$zone = ( (int) $index < $base_insert_index ) ? 'before_base' : 'after_base';
					}
					if ( $zone === 'before_base' && ! self::is_structural_custom_field_type( $ordered_type ) ) {
						$zone = 'after_base';
					}
					$ordered_field['lc_zone'] = $zone;
					if ( $zone === 'before_base' ) {
						$ordered_before_fields[] = $ordered_field;
					} else {
						$ordered_after_fields[] = $ordered_field;
					}
				}
				$ordered_custom_fields        = array_merge( $ordered_before_fields, $ordered_after_fields );
				$base_insert_index            = count( $ordered_before_fields );
				$base_insert_before_key_value = '';
				if ( isset( $ordered_custom_fields[ $base_insert_index ] ) && is_array( $ordered_custom_fields[ $base_insert_index ] ) ) {
					$base_insert_before_key_value = sanitize_key( (string) ( $ordered_custom_fields[ $base_insert_index ]['key'] ?? '' ) );
				}
				$base_insert_after_key_value = '';
				if ( $base_insert_index > 0 && isset( $ordered_custom_fields[ $base_insert_index - 1 ] ) && is_array( $ordered_custom_fields[ $base_insert_index - 1 ] ) ) {
					$base_insert_after_key_value = sanitize_key( (string) ( $ordered_custom_fields[ $base_insert_index - 1 ]['key'] ?? '' ) );
				}
				$base_insert_before_keys_value = array();
				for ( $i = 0; $i < $base_insert_index; $i++ ) {
					$before_key = sanitize_key( (string) ( $ordered_custom_fields[ $i ]['key'] ?? '' ) );
					if ( $before_key !== '' ) {
						$base_insert_before_keys_value[] = $before_key;
					}
				}
				$render_custom_row = static function ( $field ) {
					$key               = $field['key'] ?? '';
					$label             = $field['label'] ?? $key;
					$type              = $field['type'] ?? 'short_text';
					$enabled           = ! isset( $field['enabled'] ) || $field['enabled'];
					$type              = sanitize_key( (string) $type );
					$type_key          = $type !== '' ? $type : 'short_text';
					$is_structural     = self::is_structural_custom_field_type( $type_key );
					$type_class_suffix = str_replace( '_', '-', $type_key );
					$type_label        = self::custom_field_type_label( $type_key );
					$structural_icons  = array(
						'section_title'    => 'ri-heading',
						'section_subtitle' => 'ri-text',
						'separator'        => 'ri-separator',
						'helper_text'      => 'ri-information-line',
					);
					$structural_icon   = $structural_icons[ $type_key ] ?? 'ri-shape-line';
					$type_meta         = array();
					if ( $is_structural ) {
						$type_meta[] = __( 'Elemento visual', 'agenda-lite' );
					}
					if ( $type_key === 'number' ) {
						$has_min = isset( $field['min_value'] ) && $field['min_value'] !== '';
						$has_max = isset( $field['max_value'] ) && $field['max_value'] !== '';
						if ( $has_min || $has_max ) {
							/* translators: 1: min number, 2: max number. */
							$type_meta[] = sprintf( __( 'Rango: %1$s a %2$s', 'agenda-lite' ), $has_min ? (string) $field['min_value'] : '−∞', $has_max ? (string) $field['max_value'] : '∞' );
						}
					}
					if ( ! empty( $field['conditional_enabled'] ) && ! empty( $field['conditional_source_key'] ) ) {
						$type_meta[] = __( 'Condicional', 'agenda-lite' );
					}
					$row_classes = 'lc-question-row is-draggable' . ( $is_structural ? ' is-structural is-structural--' . $type_class_suffix : '' );
					echo '<div class="' . esc_attr( $row_classes ) . '" data-lc-field-key="' . esc_attr( $key ) . '" data-lc-field-type="' . esc_attr( $type_key ) . '" draggable="true">';
					echo '<div>';
					echo '<div class="lc-question-title"><span class="lc-drag-handle">⋮⋮</span>' . ( $is_structural ? '<span class="lc-structural-mark" aria-hidden="true"><i class="' . esc_attr( $structural_icon ) . '"></i></span>' : '' ) . esc_html( $label ) . '</div>';
					$type_sub = $type_label;
					if ( ! empty( $type_meta ) ) {
						$type_sub .= ' · ' . implode( ' · ', array_map( 'sanitize_text_field', $type_meta ) );
					}
					echo '<div class="lc-question-sub">' . esc_html( $type_sub ) . '</div>';
					echo '</div>';
					echo '<div class="lc-question-actions">';
					echo '<label class="lc-toggle-row lc-toggle-row-left">';
					echo '<span class="lc-switch"><input type="checkbox" data-lc-field-toggle ' . checked( true, $enabled, false ) . '><span></span></span>';
					echo '<span data-lc-field-status>' . ( $is_structural ? esc_html__( 'Mostrar', 'agenda-lite' ) : ( $enabled ? esc_html__( 'Mostrar', 'agenda-lite' ) : esc_html__( 'Oculto', 'agenda-lite' ) ) ) . '</span>';
					echo '</label>';
					echo '<button type="button" class="button" data-lc-field-edit>' . esc_html__( 'Editar', 'agenda-lite' ) . '</button>';
					echo '<button type="button" class="button button-link-delete" data-lc-field-delete>' . esc_html__( 'Eliminar', 'agenda-lite' ) . '</button>';
					echo '</div>';
					echo '</div>';
				};
				$render_base_rows  = static function () use ( $base_field_labels ) {
					echo '<div class="lc-question-row lc-question-row-base" data-lc-base-row="1" data-lc-base-key="first_name">';
					echo '<div>';
					echo '<div class="lc-question-title"><span class="lc-drag-handle is-disabled" aria-hidden="true">⋮⋮</span><span data-lc-base-label-title="first_name">' . esc_html( $base_field_labels['first_name'] ) . '</span></div>';
					echo '<div class="lc-question-sub">Short Text · ' . esc_html__( 'Campo obligatorio del sistema', 'agenda-lite' ) . '</div>';
					echo '</div>';
					echo '<div class="lc-question-actions"><button type="button" class="button" data-lc-base-edit="first_name">' . esc_html__( 'Editar', 'agenda-lite' ) . '</button><button type="button" class="button button-link-delete" disabled aria-disabled="true">' . esc_html__( 'Eliminar', 'agenda-lite' ) . '</button></div>';
					echo '</div>';
					echo '<div class="lc-question-row lc-question-row-base" data-lc-base-row="1" data-lc-base-key="last_name">';
					echo '<div>';
					echo '<div class="lc-question-title"><span class="lc-drag-handle is-disabled" aria-hidden="true">⋮⋮</span><span data-lc-base-label-title="last_name">' . esc_html( $base_field_labels['last_name'] ) . '</span></div>';
					echo '<div class="lc-question-sub">Short Text · ' . esc_html__( 'Campo obligatorio del sistema', 'agenda-lite' ) . '</div>';
					echo '</div>';
					echo '<div class="lc-question-actions"><button type="button" class="button" data-lc-base-edit="last_name">' . esc_html__( 'Editar', 'agenda-lite' ) . '</button><button type="button" class="button button-link-delete" disabled aria-disabled="true">' . esc_html__( 'Eliminar', 'agenda-lite' ) . '</button></div>';
					echo '</div>';
					echo '<div class="lc-question-row lc-question-row-base" data-lc-base-row="1" data-lc-base-key="email">';
					echo '<div>';
					echo '<div class="lc-question-title"><span class="lc-drag-handle is-disabled" aria-hidden="true">⋮⋮</span><span data-lc-base-label-title="email">' . esc_html( $base_field_labels['email'] ) . '</span></div>';
					echo '<div class="lc-question-sub">Email · ' . esc_html__( 'Campo obligatorio del sistema', 'agenda-lite' ) . '</div>';
					echo '</div>';
					echo '<div class="lc-question-actions"><button type="button" class="button" data-lc-base-edit="email">' . esc_html__( 'Editar', 'agenda-lite' ) . '</button><button type="button" class="button button-link-delete" disabled aria-disabled="true">' . esc_html__( 'Eliminar', 'agenda-lite' ) . '</button></div>';
					echo '</div>';
					echo '<div class="lc-question-row lc-question-row-base" data-lc-base-row="1" data-lc-base-key="phone">';
					echo '<div>';
					echo '<div class="lc-question-title"><span class="lc-drag-handle is-disabled" aria-hidden="true">⋮⋮</span><span data-lc-base-label-title="phone">' . esc_html( $base_field_labels['phone'] ) . '</span></div>';
					echo '<div class="lc-question-sub">Phone · ' . esc_html__( 'Campo obligatorio del sistema', 'agenda-lite' ) . '</div>';
					echo '</div>';
					echo '<div class="lc-question-actions"><button type="button" class="button" data-lc-base-edit="phone">' . esc_html__( 'Editar', 'agenda-lite' ) . '</button><button type="button" class="button button-link-delete" disabled aria-disabled="true">' . esc_html__( 'Eliminar', 'agenda-lite' ) . '</button></div>';
					echo '</div>';
				};
				echo '<div class="lc-card">';
				echo '<div class="lc-availability-title">' . esc_html__( 'Preguntas sobre la reserva', 'agenda-lite' ) . '</div>';
				echo '<div class="lc-availability-sub">' . esc_html__( 'Personaliza el formulario de reservas. Los campos base siempre quedan bloqueados en su posición central.', 'agenda-lite' ) . '</div>';
				echo '<textarea name="custom_fields_json" data-lc-custom-fields-json style="display:none;">' . esc_textarea( $event->custom_fields ?: '[]' ) . '</textarea>';
				echo '<input type="hidden" name="base_label_first_name" value="' . esc_attr( $base_field_labels['first_name'] ) . '" data-lc-base-label-input="first_name" />';
				echo '<input type="hidden" name="base_label_last_name" value="' . esc_attr( $base_field_labels['last_name'] ) . '" data-lc-base-label-input="last_name" />';
				echo '<input type="hidden" name="base_label_email" value="' . esc_attr( $base_field_labels['email'] ) . '" data-lc-base-label-input="email" />';
				echo '<input type="hidden" name="base_label_phone" value="' . esc_attr( $base_field_labels['phone'] ) . '" data-lc-base-label-input="phone" />';
				echo '<input type="hidden" name="base_fields_insert_index" value="' . esc_attr( (string) $base_insert_index ) . '" data-lc-base-insert-index />';
				echo '<input type="hidden" name="base_fields_insert_before_key" value="' . esc_attr( $base_insert_before_key_value ) . '" data-lc-base-insert-before-key />';
				echo '<input type="hidden" name="base_fields_insert_after_key" value="' . esc_attr( $base_insert_after_key_value ) . '" data-lc-base-insert-after-key />';
				echo '<input type="hidden" name="base_fields_before_keys" value="' . esc_attr( implode( ',', $base_insert_before_keys_value ) ) . '" data-lc-base-before-keys />';
				echo '<div class="lc-questions" data-lc-questions-list>';
				$base_rendered = false;
				foreach ( $ordered_custom_fields as $index => $field ) {
					if ( ! $base_rendered && (int) $index >= $base_insert_index ) {
						$render_base_rows();
						$base_rendered = true;
					}
					$render_custom_row( $field );
				}
				if ( ! $base_rendered ) {
					$render_base_rows();
				}
				if ( empty( $ordered_custom_fields ) ) {
					echo '<div class="lc-empty-row">' . esc_html__( 'No hay campos personalizados.', 'agenda-lite' ) . '</div>';
				}
				echo '</div>';
				echo '<div class="lc-section-footer">';
				echo '<button type="button" class="button" data-lc-add-question>' . esc_html__( '+ Agregar una pregunta', 'agenda-lite' ) . '</button>';
				echo '<span>' . esc_html__( 'Define qué información debe entregar el cliente.', 'agenda-lite' ) . '</span>';
				echo '</div>';
				echo '<div class="lc-question-modal" data-lc-question-modal hidden>';
				echo '<div class="lc-question-modal-backdrop" data-lc-question-close></div>';
				echo '<div class="lc-question-modal-card">';
				echo '<div class="lc-question-modal-title">' . esc_html__( 'Agregar una pregunta', 'agenda-lite' ) . '</div>';
				echo '<label>' . esc_html__( 'Tipo de entrada', 'agenda-lite' ) . '</label>';
				echo '<select data-lc-question-type class="lc-compact-select">';
				echo '<option value="short_text">Short Text</option>';
				echo '<option value="long_text">Long Text</option>';
				echo '<option value="select">Select</option>';
				echo '<option value="multiselect">MultiSelect</option>';
				echo '<option value="checkbox_group">Checkbox Group</option>';
				echo '<option value="radio_group">Radio Group</option>';
				echo '<option value="checkbox">Checkbox</option>';
				echo '<option value="url">URL</option>';
				echo '<option value="number">Number</option>';
				echo '<option value="address">Address</option>';
					echo '<option value="multiple_emails">Multiple Emails</option>';
					echo '<option value="email">Email</option>';
					echo '<option value="phone">Phone</option>';
					echo '<option value="document">' . esc_html__( 'Documento / ID', 'agenda-lite' ) . '</option>';
					echo '<option value="section_title">' . esc_html__( 'Título de sección', 'agenda-lite' ) . '</option>';
				echo '<option value="section_subtitle">' . esc_html__( 'Subtítulo de sección', 'agenda-lite' ) . '</option>';
				echo '<option value="separator">' . esc_html__( 'Separador visual', 'agenda-lite' ) . '</option>';
				echo '<option value="helper_text">' . esc_html__( 'Texto descriptivo', 'agenda-lite' ) . '</option>';
				echo '</select>';
				echo '<label>' . esc_html__( 'Identificador', 'agenda-lite' ) . '</label><input data-lc-question-key placeholder="' . esc_attr__( 'identificador', 'agenda-lite' ) . '" />';
				echo '<small class="lc-help">' . esc_html__( 'Si lo dejas vacío, se genera desde la etiqueta.', 'agenda-lite' ) . '</small>';
				echo '<div class="lc-question-error" data-lc-question-key-error hidden>' . esc_html__( 'El identificador ya existe. Usa otro.', 'agenda-lite' ) . '</div>';
				echo '<label>' . esc_html__( 'Etiqueta', 'agenda-lite' ) . '</label><input data-lc-question-label placeholder="' . esc_attr__( 'Etiqueta', 'agenda-lite' ) . '" />';
				echo '<label data-lc-question-options-label>' . esc_html__( 'Opciones', 'agenda-lite' ) . '</label>';
				echo '<div class="lc-question-options" data-lc-question-options-wrap>';
				echo '<div class="lc-question-options-list" data-lc-question-options-list></div>';
				echo '<button type="button" class="button" data-lc-question-options-add>' . esc_html__( '+ Agregar opción', 'agenda-lite' ) . '</button>';
				echo '</div>';
				echo '<div class="lc-question-number" data-lc-question-number style="display:none;">';
				echo '<label>' . esc_html__( 'Mínimo permitido', 'agenda-lite' ) . '</label>';
				echo '<input type="number" step="any" data-lc-number-min placeholder="' . esc_attr__( 'Sin mínimo', 'agenda-lite' ) . '" />';
				echo '<label>' . esc_html__( 'Máximo permitido', 'agenda-lite' ) . '</label>';
				echo '<input type="number" step="any" data-lc-number-max placeholder="' . esc_attr__( 'Sin máximo', 'agenda-lite' ) . '" />';
				echo '<label>' . esc_html__( 'Mensaje de validación (opcional)', 'agenda-lite' ) . '</label>';
				echo '<input type="text" data-lc-number-message placeholder="' . esc_attr__( 'Valor fuera del rango permitido.', 'agenda-lite' ) . '" />';
				echo '</div>';
				echo '<div class="lc-question-conditional" data-lc-question-conditional>';
				echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Lógica condicional', 'agenda-lite' ) . '</strong></div>';
				echo '<label class="lc-checkbox"><input type="checkbox" data-lc-conditional-enabled /> ' . esc_html__( 'Activar regla condicional', 'agenda-lite' ) . '</label>';
				echo '<div class="lc-question-conditional-body" data-lc-conditional-body style="display:none;">';
				$conditional_sources = array(
					'first_name' => $base_field_labels['first_name'],
					'last_name'  => $base_field_labels['last_name'],
					'email'      => $base_field_labels['email'],
					'phone'      => $base_field_labels['phone'],
				);
				foreach ( $regular_fields as $existing_field ) {
					if ( ! is_array( $existing_field ) ) {
						continue;
					}
					$existing_key = sanitize_key( (string) ( $existing_field['key'] ?? '' ) );
					if ( $existing_key === '' ) {
						continue;
					}
					$existing_label                       = sanitize_text_field( (string) ( $existing_field['label'] ?? $existing_key ) );
					$conditional_sources[ $existing_key ] = $existing_label !== '' ? $existing_label : $existing_key;
				}
				echo '<label>' . esc_html__( 'Campo origen', 'agenda-lite' ) . '</label>';
				echo '<select data-lc-conditional-source class="lc-compact-select" data-lc-conditional-source-select>';
				echo '<option value="">' . esc_html__( 'Selecciona un campo', 'agenda-lite' ) . '</option>';
				foreach ( $conditional_sources as $source_key => $source_label ) {
					echo '<option value="' . esc_attr( $source_key ) . '">' . esc_html( $source_label ) . '</option>';
				}
				echo '</select>';
				echo '<small class="lc-help">' . esc_html__( 'Elige el campo que dispara la condición usando su etiqueta visible.', 'agenda-lite' ) . '</small>';
				echo '<label>' . esc_html__( 'Condición', 'agenda-lite' ) . '</label>';
				echo '<select data-lc-conditional-operator class="lc-compact-select">';
				echo '<option value="eq">' . esc_html__( 'Es igual a', 'agenda-lite' ) . '</option>';
				echo '<option value="contains">' . esc_html__( 'Contiene', 'agenda-lite' ) . '</option>';
				echo '</select>';
				echo '<label>' . esc_html__( 'Valor esperado', 'agenda-lite' ) . '</label>';
				echo '<select data-lc-conditional-value-select class="lc-compact-select" style="display:none;"></select>';
				echo '<input type="text" data-lc-conditional-value placeholder="' . esc_attr__( 'Valor', 'agenda-lite' ) . '" />';
				echo '<small class="lc-help" data-lc-conditional-value-help>' . esc_html__( 'Ingresa el valor esperado.', 'agenda-lite' ) . '</small>';
				echo '<label>' . esc_html__( 'Acción', 'agenda-lite' ) . '</label>';
				echo '<select data-lc-conditional-action class="lc-compact-select">';
				echo '<option value="show">' . esc_html__( 'Mostrar cuando se cumpla', 'agenda-lite' ) . '</option>';
				echo '<option value="hide">' . esc_html__( 'Ocultar cuando se cumpla', 'agenda-lite' ) . '</option>';
				echo '</select>';
				echo '<small class="lc-help">' . esc_html__( 'La obligatoriedad del campo se define únicamente con el check principal de obligatorio.', 'agenda-lite' ) . '</small>';
				echo '</div>';
				echo '</div>';
				echo '<div class="lc-question-error" data-lc-question-error hidden>' . esc_html__( 'Debes agregar al menos una opción.', 'agenda-lite' ) . '</div>';
				echo '<label class="lc-checkbox"><input type="checkbox" data-lc-question-required /> ' . esc_html__( 'Hacer que este campo sea obligatorio', 'agenda-lite' ) . '</label>';
				echo '<div class="lc-question-modal-actions">';
				echo '<button type="button" class="button" data-lc-question-close>' . esc_html__( 'Cancelar', 'agenda-lite' ) . '</button>';
				echo '<button type="button" class="button button-primary" data-lc-question-save>' . esc_html__( 'Guardar', 'agenda-lite' ) . '</button>';
				echo '</div>';
				echo '</div>';
				echo '</div>';
				echo '</div>';
			}

			echo '</form>';
			echo '</div>';
			echo '</div>';
			echo '</div>';
			self::shell_end();
	}
}
