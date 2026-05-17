<?php
/**
 * Admin area screens and actions for Agenda Lite.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-admin-events-trait.php';
require_once __DIR__ . '/class-admin-settingsscreens-trait.php';
require_once __DIR__ . '/class-admin-savesettings-trait.php';
require_once __DIR__ . '/class-admin-staffavailability-trait.php';
require_once __DIR__ . '/class-admin-businessscreens-trait.php';
require_once __DIR__ . '/class-admin-coreui-trait.php';
require_once __DIR__ . '/class-admin-actions-parta-trait.php';
require_once __DIR__ . '/class-admin-actions-partb-trait.php';

// phpcs:disable Squiz.Commenting,WordPress.NamingConventions.ValidVariableName -- Project style preference: keep concise docs and legacy variable names without functional impact.

// phpcs:disable WordPress.PHP.YodaConditions.NotYoda,Universal.Operators.DisallowShortTernary.Found -- Project style preference; no functional impact.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads request vars for UI state and list filters.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV exports use php://output lifecycle.

use LiteCal\Core\Events;
use LiteCal\Core\Employees;
use LiteCal\Core\Bookings;
use LiteCal\Core\Availability;
use LiteCal\Core\Helpers;
use LiteCal\Rest\Rest;

class Admin {

	use AdminEventsTrait;
	use AdminSettingsScreensTrait;
	use AdminSaveSettingsTrait;
	use AdminStaffAvailabilityTrait;
	use AdminBusinessScreensTrait;
	use AdminCoreUiTrait;
	use AdminActionsPartATrait;
	use AdminActionsPartBTrait;

	private const MAX_GUESTS_PER_BOOKING = 10;
	private static $asset_mode_cache     = null;

	private static function email_debug_enabled() {
		$settings = get_option( 'litecal_settings', array() );
		$enabled  = ( defined( 'LITECAL_DEBUG_LOG' ) && LITECAL_DEBUG_LOG ) || ! empty( $settings['debug'] );
		return (bool) apply_filters( 'litecal_debug_log_enabled', $enabled );
	}

	private static function email_debug_log( $message, array $context = array() ) {
		if ( ! self::email_debug_enabled() ) {
			return;
		}
		$clean = array();
		foreach ( $context as $key => $value ) {
			if ( is_array( $value ) || is_object( $value ) ) {
				continue;
			}
			$k = sanitize_key( (string) $key );
			if ( $k === '' ) {
				continue;
			}
			$clean[ $k ] = sanitize_text_field( (string) $value );
		}
		$line = '[AgendaLite][Mail] ' . sanitize_text_field( (string) $message );
		if ( $clean ) {
			$line .= ' ' . wp_json_encode( $clean );
		}
			error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug logging is opt-in via plugin debug setting or LITECAL_DEBUG_LOG.
	}

	private static function capability() {
		return 'manage_agendalite';
	}

	private static function booking_manager_role() {
		return defined( 'LITECAL_BOOKING_MANAGER_ROLE' )
			? sanitize_key( (string) LITECAL_BOOKING_MANAGER_ROLE )
			: 'litecal_booking_manager';
	}

	private static function is_booking_manager_user() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$user = wp_get_current_user();
		if ( ! ( $user instanceof \WP_User ) ) {
			return false;
		}
		$role = self::booking_manager_role();
		return in_array( $role, (array) $user->roles, true );
	}

	private static function can_access_staff_panel() {
		return self::can_manage() || self::is_booking_manager_user();
	}

	private static function current_user_employee_id() {
		static $employee_id = null;
		if ( $employee_id !== null ) {
			return $employee_id;
		}
		$employee_id = 0;
		if ( self::can_manage() || ! self::is_booking_manager_user() ) {
			return $employee_id;
		}
		Employees::sync_booking_manager_users();
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return $employee_id;
		}
		$employee = Employees::get_by_wp_user_id( $user_id, false );
		if ( $employee && ! empty( $employee->id ) ) {
			$employee_id = (int) $employee->id;
		}
		return $employee_id;
	}

	public static function enforce_staff_access_scope() {
		if ( ! is_admin() || self::can_manage() || ! self::is_booking_manager_user() ) {
			return;
		}
		if ( wp_doing_ajax() ) {
			return;
		}
		$pagenow = isset( $GLOBALS['pagenow'] ) ? strtolower( trim( (string) $GLOBALS['pagenow'] ) ) : '';
		if ( in_array( $pagenow, array( 'admin-ajax.php', 'async-upload.php', 'admin-post.php' ), true ) ) {
			return;
		}
		$allowed_core_pages = array( 'index.php', 'upload.php', 'media-new.php', 'profile.php' );
		if ( in_array( $pagenow, $allowed_core_pages, true ) ) {
			return;
		}
		if ( $pagenow === 'user-edit.php' ) {
			$user_id = absint( wp_unslash( $_GET['user_id'] ?? 0 ) );
			if ( $user_id > 0 && $user_id === get_current_user_id() ) {
				return;
			}
		}
		if ( $pagenow === 'admin.php' ) {
			$page    = sanitize_key( (string) wp_unslash( $_GET['page'] ?? '' ) );
			$allowed = array( 'litecal-dashboard', 'litecal-bookings', 'litecal-clients' );
			if ( in_array( $page, $allowed, true ) ) {
				return;
			}
		}
		wp_safe_redirect( admin_url( 'index.php' ) );
		exit;
	}

	public static function limit_staff_admin_menu() {
		if ( ! is_admin() || self::can_manage() || ! self::is_booking_manager_user() ) {
			return;
		}
		global $menu, $submenu;
		$allowed_top = array(
			'index.php',
			'upload.php',
			'profile.php',
			'litecal-dashboard',
		);
		foreach ( (array) $menu as $index => $item ) {
			$slug = (string) ( $item[2] ?? '' );
			if ( $slug === '' ) {
				continue;
			}
			if ( strpos( $slug, 'separator' ) === 0 ) {
				continue;
			}
			if ( in_array( $slug, $allowed_top, true ) ) {
				continue;
			}
			unset( $menu[ $index ] );
		}
		if ( isset( $submenu['litecal-dashboard'] ) && is_array( $submenu['litecal-dashboard'] ) ) {
			$allowed_sub = array( 'litecal-dashboard', 'litecal-bookings', 'litecal-clients' );
			foreach ( $submenu['litecal-dashboard'] as $index => $item ) {
				$slug = (string) ( $item[2] ?? '' );
				if ( ! in_array( $slug, $allowed_sub, true ) ) {
					unset( $submenu['litecal-dashboard'][ $index ] );
				}
			}
		}
	}

	private static function can_manage() {
		$user          = wp_get_current_user();
		$is_admin_role = ( $user instanceof \WP_User ) && in_array( 'administrator', (array) $user->roles, true );
		if (
			self::is_booking_manager_user()
			&& ! is_super_admin()
			&& ! current_user_can( 'manage_options' )
			&& ! $is_admin_role
		) {
			return false;
		}
		return is_super_admin()
			|| current_user_can( 'manage_options' )
			|| $is_admin_role
			|| current_user_can( self::capability() );
	}

	private static function can_manage_events() {
		return self::can_manage();
	}

	private static function pro_upgrade_url() {
		return admin_url( 'admin.php?page=litecal-upgrade' );
	}

	private static function pro_upgrade_external_url() {
		if ( function_exists( 'litecal_pro_upgrade_url' ) ) {
			return (string) litecal_pro_upgrade_url();
		}
		return 'https://www.agendalite.com/';
	}

	private static function pro_upgrade_image_url() {
		return LITECAL_URL . 'assets/admin/pro.webp';
	}

	private static function pro_badge_html( $label = '' ) {
		$label = trim( (string) $label );
		if ( $label === '' ) {
			$label = __( 'Complemento', 'agenda-lite' );
		}
		return '<span class="lc-pro-badge"><i class="ri-vip-crown-line" aria-hidden="true"></i><span>' . esc_html( $label ) . '</span></span>';
	}

		private static function pro_upgrade_text_html( $text ) {
			$text = trim( (string) $text );
			if ( $text === '' ) {
				$text = __( 'Funciones adicionales', 'agenda-lite' );
			}
			return '<span class="lc-pro-upgrade-text"><i class="ri-vip-crown-line" aria-hidden="true"></i><em>' . esc_html( $text ) . '</em></span>';
		}

		private static function pro_hint_allowed_html() {
			return array(
				'a'    => array(
					'class'  => true,
					'href'   => true,
					'rel'    => true,
					'target' => true,
				),
				'em'   => array(),
				'i'    => array(
					'aria-hidden' => true,
					'class'       => true,
				),
				'p'    => array(
					'class' => true,
				),
				'span' => array(
					'class' => true,
				),
			);
		}

	private static function pro_upgrade_standard_message() {
		return __( 'Esta opción puede ampliarse desde Funciones adicionales.', 'agenda-lite' );
	}

	private static function pro_upgrade_disabled_button_html( $text, $classes = 'button' ) {
		$classes = trim( (string) $classes );
		if ( $classes === '' ) {
			$classes = 'button';
		}
		return '<a class="' . esc_attr( $classes . ' lc-pro-upgrade-btn' ) . '" href="' . esc_url( self::pro_upgrade_url() ) . '">' . esc_html( trim( (string) $text ) !== '' ? $text : __( 'Funciones adicionales', 'agenda-lite' ) ) . '</a>';
	}

	private static function pro_upgrade_link_html( $text = '' ) {
		$text = trim( (string) $text );
		if ( $text === '' ) {
			$text = __( 'Funciones adicionales', 'agenda-lite' );
		}
		return '<a class="button lc-pro-upgrade-link" href="' . esc_url( self::pro_upgrade_url() ) . '">' . self::pro_upgrade_text_html( $text ) . '</a>';
	}

	private static function pro_lock_note_html( $message = '' ) {
		return '<div class="lc-pro-lock-note">' . self::pro_upgrade_text_html( self::pro_upgrade_standard_message() ) . '<a class="lc-pro-inline-link" href="' . esc_url( self::pro_upgrade_url() ) . '">' . esc_html__( 'Funciones adicionales', 'agenda-lite' ) . '</a></div>';
	}

	private static function pro_feature_hint_html( $message = '' ) {
		$message = trim( (string) $message );
		if ( $message === '' ) {
			$message = self::pro_upgrade_standard_message();
		}
		return '<p class="description lc-pro-feature-hint">' . self::pro_upgrade_text_html( $message ) . ' <a class="lc-pro-inline-link" href="' . esc_url( self::pro_upgrade_url() ) . '">' . esc_html__( 'Funciones adicionales', 'agenda-lite' ) . '</a></p>';
	}

	public static function event_base_field_labels( $event_options = array() ) {
		if ( ! is_array( $event_options ) ) {
			$event_options = array();
		}
		$raw = $event_options['base_field_labels'] ?? array();
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}
		$defaults = array(
			'first_name' => __( 'Nombre', 'agenda-lite' ),
			'last_name'  => __( 'Apellido', 'agenda-lite' ),
			'email'      => __( 'Email', 'agenda-lite' ),
			'phone'      => __( 'Teléfono', 'agenda-lite' ),
		);
		$labels   = array();
		foreach ( $defaults as $key => $fallback ) {
			$value          = trim( sanitize_text_field( (string) ( $raw[ $key ] ?? '' ) ) );
			$labels[ $key ] = $value !== '' ? $value : $fallback;
		}
		return $labels;
	}

	public static function custom_field_type_labels() {
		return array(
			'short_text'       => 'Short Text',
			'long_text'        => 'Long Text',
			'select'           => 'Select',
			'multiselect'      => 'MultiSelect',
			'checkbox_group'   => 'Checkbox Group',
			'radio_group'      => 'Radio Group',
			'checkbox'         => 'Checkbox',
			'url'              => 'URL',
			'number'           => 'Number',
			'address'          => 'Address',
			'multiple_emails'  => 'Multiple Emails',
			'email'            => 'Email',
			'phone'            => 'Phone',
			'document'         => __( 'Documento / ID', 'agenda-lite' ),
			'section_title'    => __( 'Título de sección', 'agenda-lite' ),
			'section_subtitle' => __( 'Subtítulo de sección', 'agenda-lite' ),
			'separator'        => __( 'Separador', 'agenda-lite' ),
			'helper_text'      => __( 'Texto descriptivo', 'agenda-lite' ),
		);
	}

	public static function custom_field_type_label( $type ) {
		$labels = self::custom_field_type_labels();
		$type   = sanitize_key( (string) $type );
		return $labels[ $type ] ?? $labels['short_text'];
	}

	public static function is_structural_custom_field_type( $type ) {
		$type = sanitize_key( (string) $type );
		return in_array( $type, array( 'section_title', 'section_subtitle', 'separator', 'helper_text' ), true );
	}

	private static function create_booking_event_meta( $event ) {
		$settings      = get_option( 'litecal_settings', array() );
		$currency      = sanitize_text_field( (string) ( $event->currency ?: ( $settings['currency'] ?? 'CLP' ) ) );
		$event_options = json_decode( (string) ( $event->options ?? '[]' ), true );
		if ( ! is_array( $event_options ) ) {
			$event_options = array();
		}
		$google_meet_allowed = (bool) apply_filters( 'litecal_google_meet_location_available', false, $event );
		$modes               = Helpers::service_location_modes(
			$event,
			$google_meet_allowed,
			defined( 'LITECAL_PRO_PATH' )
		);
		$location_map        = array(
			'presencial'  => array(
				'label' => __( 'Presencial', 'agenda-lite' ),
				'icon'  => 'ri-map-pin-3-line',
				'logo'  => '',
			),
			'google_meet' => array(
				'label' => 'Google Meet',
				'icon'  => 'ri-video-chat-line',
				'logo'  => esc_url( LITECAL_URL . 'assets/logos/googlemeet.svg' ),
			),
			'zoom'        => array(
				'label' => 'Zoom',
				'icon'  => 'ri-video-chat-line',
				'logo'  => esc_url( LITECAL_URL . 'assets/logos/zoom.svg' ),
			),
		);
		$location_labels = array_values(
			array_filter(
				array_map(
					static function ( $mode ) use ( $location_map ) {
						return (string) ( $location_map[ $mode ]['label'] ?? '' );
					},
					$modes
				)
			)
		);
		$employee_location_contexts = array();
		foreach ( (array) Events::employees( (int) ( $event->id ?? 0 ) ) as $employee_item ) {
			if ( ! is_object( $employee_item ) ) {
				continue;
			}
			$employee_id = (int) ( $employee_item->id ?? 0 );
			if ( $employee_id <= 0 ) {
				continue;
			}
			$schedule_context                          = Helpers::resolve_schedule_context( $employee_item, $event );
			$employee_location_contexts[ $employee_id ] = array(
				'schedule_days'       => array_values( array_map( 'intval', (array) ( $schedule_context['schedule_days'] ?? array() ) ) ),
				'schedule_modalities' => is_array( $schedule_context['schedule_modalities'] ?? null ) ? $schedule_context['schedule_modalities'] : array(),
			);
		}

		return array(
			'title'             => sanitize_text_field( (string) ( $event->title ?? '' ) ),
			'description'       => wp_trim_words( wp_strip_all_tags( (string) ( $event->description ?? '' ) ), 30, '...' ),
			'price_label'       => (float) ( $event->price ?? 0 ) > 0 ? self::format_money_label( (float) $event->price, $currency ) : __( 'Gratis', 'agenda-lite' ),
			'duration_label'    => max( 1, (int) ( $event->duration ?? 0 ) ) . ' ' . __( 'min', 'agenda-lite' ),
			'location_label'    => implode( ' · ', $location_labels ),
			'location_details'  => sanitize_text_field( (string) ( $event->location_details ?? '' ) ),
			'location_modes'    => $modes,
			'location_items'    => $location_map,
			'employee_location_contexts' => $employee_location_contexts,
			'limits'            => array(
				'future_days'  => max( 0, (int) ( $event_options['future_days'] ?? 0 ) ),
				'notice_hours' => max( 0, (int) ( $event_options['notice_hours'] ?? 0 ) ),
			),
			'base_field_labels' => self::event_base_field_labels( $event_options ),
		);
	}

	private static function render_create_booking_custom_fields_markup( $event ) {
		$defs = json_decode( (string) ( $event->custom_fields ?? '[]' ), true );
		if ( ! is_array( $defs ) || empty( $defs ) ) {
			return '';
		}

		ob_start();
		foreach ( $defs as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$enabled = ! isset( $field['enabled'] ) || ! empty( $field['enabled'] );
			if ( ! $enabled ) {
				continue;
			}
			$field_key = sanitize_key( (string) ( $field['key'] ?? '' ) );
			if ( $field_key === '' ) {
				continue;
			}
			$field_type = sanitize_key( (string) ( $field['type'] ?? 'short_text' ) );
			$label      = sanitize_text_field( (string) ( $field['label'] ?? $field_key ) );
			$required   = ! self::is_structural_custom_field_type( $field_type ) && ! empty( $field['required'] );
			$input_id   = 'lc-create-custom-' . (int) ( $event->id ?? 0 ) . '-' . $field_key;
			$wrapper    = 'lc-cal-create-custom-block lc-custom-field-block lc-custom-field-block--' . $field_type;
			$is_full    = in_array( $field_type, array( 'long_text', 'address', 'multiple_emails', 'separator', 'helper_text', 'section_title', 'section_subtitle', 'checkbox_group', 'radio_group', 'multiselect' ), true );
			if ( $is_full ) {
				$wrapper .= ' is-full';
			}
			echo '<div class="' . esc_attr( $wrapper ) . '">';
			if ( $field_type === 'section_title' ) {
				echo '<h3 class="lc-form-section-title">' . esc_html( $label ) . '</h3>';
				echo '</div>';
				continue;
			}
			if ( $field_type === 'section_subtitle' ) {
				echo '<p class="lc-form-section-subtitle">' . esc_html( $label ) . '</p>';
				echo '</div>';
				continue;
			}
			if ( $field_type === 'separator' ) {
				echo '<hr class="lc-form-separator" />';
				echo '</div>';
				continue;
			}
			if ( $field_type === 'helper_text' ) {
				echo '<p class="lc-form-helper">' . esc_html( $label ) . '</p>';
				echo '</div>';
				continue;
			}
			if ( ! array_key_exists( $field_type, self::custom_field_type_labels() ) ) {
				$field_type = 'short_text';
			}

			$label_suffix = $required ? ' *' : '';
			echo '<label for="' . esc_attr( $input_id ) . '">' . esc_html( $label . $label_suffix ) . '</label>';

			if ( in_array( $field_type, array( 'long_text', 'address', 'multiple_emails' ), true ) ) {
				echo '<textarea id="' . esc_attr( $input_id ) . '" name="custom_fields[' . esc_attr( $field_key ) . ']"' . ( $required ? ' required' : '' ) . '></textarea>';
				echo '</div>';
				continue;
			}

			if ( $field_type === 'select' || $field_type === 'multiselect' ) {
				echo '<select id="' . esc_attr( $input_id ) . '" name="custom_fields[' . esc_attr( $field_key ) . ']' . ( 'multiselect' === $field_type ? '[]' : '' ) . '"' . ( 'multiselect' === $field_type ? ' multiple' : '' ) . ( $required ? ' required' : '' ) . '>';
				if ( 'select' === $field_type ) {
					echo '<option value="">' . esc_html__( 'Selecciona una opción', 'agenda-lite' ) . '</option>';
				}
				foreach ( (array) ( $field['options'] ?? array() ) as $option_value ) {
					$option_value = sanitize_text_field( (string) $option_value );
					if ( $option_value === '' ) {
						continue;
					}
					echo '<option value="' . esc_attr( $option_value ) . '">' . esc_html( $option_value ) . '</option>';
				}
				echo '</select>';
				echo '</div>';
				continue;
			}

			if ( $field_type === 'radio_group' ) {
				echo '<div class="lc-field-group lc-cal-create-choice-list">';
				foreach ( (array) ( $field['options'] ?? array() ) as $index => $option_value ) {
					$option_value = sanitize_text_field( (string) $option_value );
					if ( $option_value === '' ) {
						continue;
					}
					$option_id = $input_id . '-' . $index;
					echo '<label class="lc-cal-create-choice lc-inline-option" for="' . esc_attr( $option_id ) . '">';
					echo '<input id="' . esc_attr( $option_id ) . '" type="radio" name="custom_fields[' . esc_attr( $field_key ) . ']" value="' . esc_attr( $option_value ) . '"' . ( $required ? ' required' : '' ) . ' />';
					echo '<span>' . esc_html( $option_value ) . '</span>';
					echo '</label>';
				}
				echo '</div>';
				echo '</div>';
				continue;
			}

			if ( $field_type === 'checkbox_group' ) {
				echo '<div class="lc-field-group lc-cal-create-choice-list">';
				foreach ( (array) ( $field['options'] ?? array() ) as $index => $option_value ) {
					$option_value = sanitize_text_field( (string) $option_value );
					if ( $option_value === '' ) {
						continue;
					}
					$option_id = $input_id . '-' . $index;
					echo '<label class="lc-cal-create-choice lc-inline-option" for="' . esc_attr( $option_id ) . '">';
					echo '<input id="' . esc_attr( $option_id ) . '" type="checkbox" name="custom_fields[' . esc_attr( $field_key ) . '][]" value="' . esc_attr( $option_value ) . '" />';
					echo '<span>' . esc_html( $option_value ) . '</span>';
					echo '</label>';
				}
				echo '</div>';
				echo '</div>';
				continue;
			}

			if ( $field_type === 'checkbox' ) {
				echo '<label class="lc-cal-create-choice lc-cal-create-choice--single lc-inline-option" for="' . esc_attr( $input_id ) . '">';
				echo '<input id="' . esc_attr( $input_id ) . '" type="checkbox" name="custom_fields[' . esc_attr( $field_key ) . ']" value="true" />';
				echo '<span>' . esc_html( $label ) . '</span>';
				echo '</label>';
				echo '</div>';
				continue;
			}

			$input_type = 'text';
			if ( in_array( $field_type, array( 'number', 'url', 'email', 'phone' ), true ) ) {
				$input_type = 'phone' === $field_type ? 'tel' : $field_type;
			}
			if ( 'document' === $field_type ) {
				$input_type = 'text';
			}
			echo '<input id="' . esc_attr( $input_id ) . '" type="' . esc_attr( $input_type ) . '" name="custom_fields[' . esc_attr( $field_key ) . ']"';
			if ( 'phone' === $field_type ) {
				echo ' class="lc-phone-input lc-phone-field"';
			}
			if ( $required ) {
				echo ' required';
			}
			if ( 'number' === $field_type ) {
				echo ' step="any"';
				if ( isset( $field['min_value'] ) && $field['min_value'] !== '' ) {
					echo ' min="' . esc_attr( (string) $field['min_value'] ) . '"';
				}
				if ( isset( $field['max_value'] ) && $field['max_value'] !== '' ) {
					echo ' max="' . esc_attr( (string) $field['max_value'] ) . '"';
				}
			}
			echo ' />';
			echo '</div>';
		}

		return trim( (string) ob_get_clean() );
	}

	private static function asset_mode() {
		if ( self::$asset_mode_cache !== null ) {
			return self::$asset_mode_cache;
		}
		$settings = get_option( 'litecal_settings', array() );
		$mode     = sanitize_key( (string) ( $settings['asset_mode'] ?? 'cdn_fallback' ) );
		if ( ! in_array( $mode, array( 'cdn_fallback', 'local_only' ), true ) ) {
			$mode = 'cdn_fallback';
		}
		self::$asset_mode_cache = $mode;
		return $mode;
	}

	private static function allow_cdn_fallback() {
		return self::asset_mode() !== 'local_only';
	}

	private static function role_choices() {
		$roles_obj    = function_exists( 'wp_roles' ) ? wp_roles() : null;
		$roles        = ( $roles_obj instanceof \WP_Roles ) ? (array) $roles_obj->roles : array();
		$choices      = array();
		$booking_role = self::booking_manager_role();
		foreach ( $roles as $slug => $def ) {
			if ( sanitize_key( (string) $slug ) === $booking_role ) {
				continue;
			}
			$choices[ sanitize_key( (string) $slug ) ] = translate_user_role( (string) ( $def['name'] ?? $slug ) );
		}
		return $choices;
	}

	private static function allowed_roles_from_settings( $settings ) {
		$choices = self::role_choices();
		$default = function_exists( 'litecal_default_role_caps' ) ? litecal_default_role_caps() : array( 'administrator', 'editor', 'shop_manager' );
		$saved   = isset( $settings['roles_allowed'] ) && is_array( $settings['roles_allowed'] ) ? $settings['roles_allowed'] : $default;
		$allowed = array_values(
			array_filter(
				array_map( 'sanitize_key', (array) $saved ),
				static function ( $slug ) use ( $choices ) {
					return $slug !== '' && isset( $choices[ $slug ] );
				}
			)
		);
		if ( ! in_array( 'administrator', $allowed, true ) ) {
			$allowed[] = 'administrator';
		}
		return array_values( array_unique( $allowed ) );
	}

	private static function enqueue_style_if_available( $handle, $url, $deps = array(), $ver = false, $media = 'all' ) {
		if ( ! $url ) {
			return false;
		}
		wp_enqueue_style( $handle, $url, $deps, $ver, $media );
		return true;
	}

	private static function enqueue_script_if_available( $handle, $url, $deps = array(), $ver = false, $in_footer = false ) {
		if ( ! $url ) {
			return false;
		}
		wp_enqueue_script( $handle, $url, $deps, $ver, $in_footer );
		return true;
	}

	private static function vendor_asset_url( $relative, $cdn_url, &$is_external = null ) {
		$relative   = ltrim( (string) $relative, '/' );
		$local_path = LITECAL_PATH . 'assets/vendor/' . $relative;
		if ( file_exists( $local_path ) ) {
			$is_external = false;
			return LITECAL_URL . 'assets/vendor/' . $relative;
		}
		$is_external = false;
		return '';
	}

	public static function init() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_menu', array( self::class, 'limit_staff_admin_menu' ), 9999 );
		add_action( 'admin_init', array( self::class, 'enforce_staff_access_scope' ), 1 );
		add_action( 'admin_head-nav-menus.php', array( self::class, 'register_services_nav_menu_metabox' ) );
		add_action( 'admin_footer-nav-menus.php', array( self::class, 'print_services_nav_menu_helper_script' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_head', array( self::class, 'hide_internal_submenu_items' ) );
		add_action( 'admin_post_litecal_save_event', array( self::class, 'save_event' ) );
		add_action( 'admin_post_litecal_save_event_order', array( self::class, 'save_event_order' ) );
		add_action( 'admin_post_litecal_save_employee_order', array( self::class, 'save_employee_order' ) );
		add_action( 'admin_post_litecal_save_schedule_order', array( self::class, 'save_schedule_order' ) );
		add_action( 'admin_post_litecal_save_event_settings', array( self::class, 'save_event_settings' ) );
		add_action( 'admin_post_litecal_delete_event', array( self::class, 'delete_event' ) );
		add_action( 'admin_post_litecal_duplicate_event', array( self::class, 'duplicate_event' ) );
		add_action( 'admin_post_litecal_toggle_event_status', array( self::class, 'toggle_event_status' ) );
		add_action( 'admin_post_litecal_save_employee', array( self::class, 'save_employee' ) );
		add_action( 'admin_post_litecal_toggle_employee_status', array( self::class, 'toggle_employee_status' ) );
		add_action( 'admin_post_litecal_delete_employee', array( self::class, 'delete_employee' ) );
		add_action( 'admin_post_litecal_update_booking', array( self::class, 'update_booking' ) );
		add_action( 'admin_post_litecal_update_booking_full', array( self::class, 'update_booking_full' ) );
		add_action( 'admin_post_litecal_create_booking_full', array( self::class, 'create_booking_full' ) );
		add_action( 'admin_post_litecal_bulk_update_bookings', array( self::class, 'bulk_update_bookings' ) );
		add_action( 'admin_post_litecal_bulk_update_clients', array( self::class, 'bulk_update_clients' ) );
		add_action( 'admin_post_litecal_merge_clients', array( self::class, 'merge_clients' ) );
		add_action( 'admin_post_litecal_empty_bookings_trash', array( self::class, 'empty_bookings_trash' ) );
		add_action( 'admin_post_litecal_empty_clients_trash', array( self::class, 'empty_clients_trash' ) );
		add_action( 'admin_post_litecal_export_bookings', array( self::class, 'export_bookings' ) );
		add_action( 'admin_post_litecal_export_clients', array( self::class, 'export_clients' ) );
		add_action( 'admin_post_litecal_export_payments', array( self::class, 'export_payments' ) );
		add_action( 'admin_post_litecal_export_analytics', array( self::class, 'export_analytics' ) );
		add_action( 'admin_post_litecal_delete_bookings', array( self::class, 'delete_bookings' ) );
		add_action( 'admin_post_litecal_delete_payments', array( self::class, 'delete_payments' ) );
		add_action( 'admin_post_litecal_save_settings', array( self::class, 'save_settings' ) );
		add_action( 'admin_post_litecal_save_schedule', array( self::class, 'save_schedule' ) );
		// Inject modality data whenever any code (Free or Pro) saves the schedules option.
		add_filter( 'pre_update_option_litecal_schedules', array( self::class, 'inject_schedule_modality' ), 10, 2 );
		add_action( 'admin_post_litecal_new_schedule', array( self::class, 'new_schedule' ) );
		add_action( 'admin_post_litecal_delete_schedule', array( self::class, 'delete_schedule' ) );
		add_action( 'admin_post_litecal_set_default_schedule', array( self::class, 'set_default_schedule' ) );
		add_action( 'admin_post_litecal_save_appearance', array( self::class, 'save_appearance' ) );
		add_action( 'admin_post_litecal_test_smtp', array( self::class, 'test_smtp' ) );
		add_action( 'admin_post_litecal_toggle_template', array( self::class, 'toggle_template' ) );
		add_action( 'admin_post_litecal_delete_template', array( self::class, 'delete_template' ) );
		add_action( 'admin_post_litecal_customer_set_primary_contact', array( self::class, 'handle_customer_set_primary_contact' ) );
		add_action( 'admin_post_litecal_customer_unlink_contact', array( self::class, 'handle_customer_unlink_contact' ) );
		add_action( 'wp_ajax_litecal_update_booking_time', array( self::class, 'ajax_update_booking_time' ) );
		add_action( 'wp_ajax_litecal_calendar_bookings', array( self::class, 'ajax_calendar_bookings' ) );
		add_action( 'wp_ajax_litecal_grid_bookings', array( self::class, 'ajax_grid_bookings' ) );
		add_action( 'wp_ajax_litecal_grid_clients', array( self::class, 'ajax_grid_clients' ) );
			add_action( 'wp_ajax_litecal_customer_history', array( self::class, 'ajax_customer_history' ) );
			add_action( 'wp_ajax_litecal_customer_unlock_abuse', array( self::class, 'ajax_customer_unlock_abuse' ) );
			add_action( 'wp_ajax_litecal_customer_block_abuse', array( self::class, 'ajax_customer_block_abuse' ) );
			add_action( 'wp_ajax_litecal_customer_set_primary_contact', array( self::class, 'ajax_customer_set_primary_contact' ) );
			add_action( 'wp_ajax_litecal_customer_unlink_contact', array( self::class, 'ajax_customer_unlink_contact' ) );
			add_action( 'wp_ajax_litecal_customer_clear_deleted_history', array( self::class, 'ajax_customer_clear_deleted_history' ) );
			add_action( 'wp_ajax_litecal_customer_duplicates', array( self::class, 'ajax_customer_duplicates' ) );
			add_action( 'wp_ajax_litecal_grid_payments', array( self::class, 'ajax_grid_payments' ) );
			add_action( 'wp_ajax_litecal_admin_action_nonce', array( self::class, 'ajax_admin_action_nonce' ) );
			add_action( 'show_user_profile', array( self::class, 'profile_avatar_field' ) );
		add_action( 'edit_user_profile', array( self::class, 'profile_avatar_field' ) );
		add_action( 'show_user_profile', array( self::class, 'profile_title_field' ), 20 );
		add_action( 'edit_user_profile', array( self::class, 'profile_title_field' ), 20 );
		add_action( 'personal_options_update', array( self::class, 'save_profile_avatar_field' ) );
		add_action( 'edit_user_profile_update', array( self::class, 'save_profile_avatar_field' ) );
		add_action( 'admin_head', array( self::class, 'admin_menu_css' ) );
		add_filter( 'wp_mail_from', array( self::class, 'mail_from' ) );
		add_filter( 'wp_mail_from_name', array( self::class, 'mail_from_name' ) );
		add_filter( 'get_avatar_data', array( self::class, 'filter_wp_avatar_data' ), 10, 2 );
		add_filter( 'customize_nav_menu_available_item_types', array( self::class, 'customize_services_nav_menu_item_types' ) );
		add_filter( 'customize_nav_menu_available_items', array( self::class, 'customize_services_nav_menu_items' ), 10, 4 );
		add_action( 'phpmailer_init', array( self::class, 'configure_phpmailer' ), 5 );
		add_action( 'wp_mail_failed', array( self::class, 'mail_failed' ) );
	}

	private static function flash_notice( $message, $type = 'success' ) {
		$message = is_string( $message ) ? sanitize_text_field( $message ) : '';
		set_transient(
			'litecal_notice',
			array(
				'message' => $message,
				'type'    => $type,
			),
			30
		);
	}

	private static function render_notice() {
		$notice = get_transient( 'litecal_notice' );
		if ( ! $notice ) {
			return;
		}
		delete_transient( 'litecal_notice' );
		$type = $notice['type'] === 'error' ? 'error' : 'success';
		echo '<div class="lc-admin-notice-payload" data-lc-admin-notice="' . esc_attr( $type ) . '" data-lc-admin-notice-message="' . esc_attr( $notice['message'] ) . '" hidden></div>';
	}

	private static function schedule_summary( $schedule ) {
		$days = $schedule['days'] ?? array();
		if ( empty( $days ) ) {
			return __( 'Sin horarios definidos', 'agenda-lite' );
		}
		$start       = null;
		$end         = null;
		$active_days = array();
		foreach ( $days as $day => $ranges ) {
			if ( ! empty( $ranges[0]['start'] ) && ! empty( $ranges[0]['end'] ) ) {
				$active_days[] = (int) $day;
				if ( ! $start ) {
					$start = $ranges[0]['start'];
					$end   = $ranges[0]['end'];
				}
			}
		}
		$labels = array(
			1 => __( 'lun', 'agenda-lite' ),
			2 => __( 'mar', 'agenda-lite' ),
			3 => __( 'mie', 'agenda-lite' ),
			4 => __( 'jue', 'agenda-lite' ),
			5 => __( 'vie', 'agenda-lite' ),
			6 => __( 'sab', 'agenda-lite' ),
			7 => __( 'dom', 'agenda-lite' ),
		);
		$first  = $active_days ? $labels[ min( $active_days ) ] : __( 'lun', 'agenda-lite' );
		$last   = $active_days ? $labels[ max( $active_days ) ] : __( 'dom', 'agenda-lite' );
		return $first . ' - ' . $last . ', ' . $start . ' - ' . $end;
	}

	private static function schedule_has_assigned_hours( $schedule ) {
		$days = (array) ( $schedule['days'] ?? array() );
		foreach ( $days as $ranges ) {
			if ( ! is_array( $ranges ) ) {
				continue;
			}
			foreach ( $ranges as $range ) {
				$start = trim( (string) ( $range['start'] ?? '' ) );
				$end   = trim( (string) ( $range['end'] ?? '' ) );
				if ( $start !== '' && $end !== '' ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function schedule_preview_list( $schedule ) {
		$days       = $schedule['days'] ?? array();
		$modalities = is_array( $schedule['modalities'] ?? null ) ? $schedule['modalities'] : array();
		$mod_labels = array(
			'presencial' => __( 'Presencial', 'agenda-lite' ),
			'virtual'    => __( 'Virtual', 'agenda-lite' ),
			'mixto'      => __( 'Mixto', 'agenda-lite' ),
		);
		$labels = array(
			1 => __( 'lunes', 'agenda-lite' ),
			2 => __( 'martes', 'agenda-lite' ),
			3 => __( 'miercoles', 'agenda-lite' ),
			4 => __( 'jueves', 'agenda-lite' ),
			5 => __( 'viernes', 'agenda-lite' ),
			6 => __( 'sabado', 'agenda-lite' ),
			7 => __( 'domingo', 'agenda-lite' ),
		);
		$html   = '';
		foreach ( $labels as $day => $label ) {
			$range = $days[ $day ][0] ?? null;
			if ( $range && ! empty( $range['start'] ) && ! empty( $range['end'] ) ) {
				$mod_key  = sanitize_key( (string) ( $modalities[ $day ] ?? '' ) );
				$mod_html = isset( $mod_labels[ $mod_key ] ) ? ' <span class="lc-modality-badge lc-modality-' . esc_attr( $mod_key ) . '">' . esc_html( $mod_labels[ $mod_key ] ) . '</span>' : '';
				$html .= '<div class="lc-schedule-preview-item"><span class="lc-day-name">' . esc_html( $label ) . '</span><span>' . esc_html( $range['start'] ) . ' - ' . esc_html( $range['end'] ) . $mod_html . '</span></div>';
			} else {
				$html .= '<div class="lc-schedule-preview-item is-off"><span class="lc-day-name">' . esc_html( $label ) . '</span><span>' . esc_html__( 'Indisponible', 'agenda-lite' ) . '</span></div>';
			}
		}
		return $html;
	}

	private static function avatar_color( $name ) {
		$hash = abs( crc32( $name ?: 'team' ) );
		return 'lc-avatar-color-' . ( $hash % 8 );
	}

	public static function dashboard() {
		if ( ! self::can_access_staff_panel() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		self::shell_start( 'dashboard' );
		$scope_employee_id = self::current_user_employee_id();
		$employees         = Employees::all_booking_managers( true );
		if ( $scope_employee_id > 0 ) {
			$employees = array_values(
				array_filter(
					(array) $employees,
					static function ( $employee ) use ( $scope_employee_id ) {
						return (int) ( $employee->id ?? 0 ) === $scope_employee_id;
					}
				)
			);
		}
		$events = Events::all();
		if ( $scope_employee_id > 0 ) {
			$events = array_values(
				array_filter(
					(array) $events,
					static function ( $event ) use ( $scope_employee_id ) {
						$ids = array_map( 'intval', wp_list_pluck( Events::employees( (int) ( $event->id ?? 0 ) ), 'id' ) );
						return in_array( $scope_employee_id, $ids, true );
					}
				)
			);
		}
		$staff_scoped = $scope_employee_id > 0 && ! self::can_manage();
		$create_event_meta = array();
		foreach ( $events as $event_meta_item ) {
			$create_event_meta[ (int) ( $event_meta_item->id ?? 0 ) ] = self::create_booking_event_meta( $event_meta_item );
		}
		echo '<div class="lc-admin">';
		echo '<h1>' . esc_html__( 'Calendario', 'agenda-lite' ) . '</h1>';
		echo '<div class="lc-panel lc-calendar-app" data-lc-calendar-app>';
		echo '<section class="lc-cal-main">';
		echo '<div class="lc-cal-toolbar">';
		echo '<div class="lc-cal-nav">';
		echo '<button type="button" class="lc-cal-nav-btn" data-lc-cal-prev aria-label="' . esc_attr__( 'Anterior', 'agenda-lite' ) . '"><i class="ri-arrow-left-line"></i></button>';
		echo '<button type="button" class="lc-cal-nav-btn" data-lc-cal-next aria-label="' . esc_attr__( 'Siguiente', 'agenda-lite' ) . '"><i class="ri-arrow-right-line"></i></button>';
		echo '<span class="lc-cal-range" data-lc-cal-range></span>';
		echo '</div>';
		echo '<div class="lc-cal-views" data-lc-cal-views>';
		echo '<button type="button" class="is-active" data-lc-cal-view="month">' . esc_html__( 'Mes', 'agenda-lite' ) . '</button>';
		echo '<button type="button" data-lc-cal-view="week">' . esc_html__( 'Semana', 'agenda-lite' ) . '</button>';
		echo '<button type="button" data-lc-cal-view="day">' . esc_html__( 'Día', 'agenda-lite' ) . '</button>';
		echo '</div>';
		echo '<div class="lc-cal-drag-host" data-lc-cal-drag-host hidden>';
		echo '<span class="lc-cal-drag-label">' . esc_html__( 'Reagendar:', 'agenda-lite' ) . '</span>';
		echo '<button type="button" class="lc-cal-drag-chip" draggable="true" data-lc-cal-drag-chip></button>';
		echo '<button type="button" class="lc-cal-drag-cancel" data-lc-cal-drag-cancel>' . esc_html__( 'Cancelar', 'agenda-lite' ) . '</button>';
		echo '</div>';
		echo '<div class="lc-cal-actions">';
		echo '<button type="button" class="button button-primary" data-lc-cal-create-open' . ( empty( $events ) ? ' disabled' : '' ) . '><i class="ri-add-line"></i> ' . esc_html__( 'Nueva reserva', 'agenda-lite' ) . '</button>';
		echo '</div>';
		echo '</div>';

		echo '<div class="lc-cal-filters lc-cal-filters--inline">';
		echo '<div class="lc-cal-filter-item"><label>' . esc_html__( 'Estado', 'agenda-lite' ) . '</label>';
		echo '<select data-lc-cal-filter-status>';
		echo '<option value="">' . esc_html__( 'Todos', 'agenda-lite' ) . '</option>';
		foreach ( array( 'pending', 'confirmed', 'cancelled', 'rescheduled' ) as $status ) {
			echo '<option value="' . esc_attr( $status ) . '">' . esc_html( self::status_label( $status, 'booking' ) ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="lc-cal-filter-item"><label>' . esc_html__( 'Profesional', 'agenda-lite' ) . '</label>';
		echo '<select data-lc-cal-filter-employee>';
		if ( ! $staff_scoped ) {
			echo '<option value="">' . esc_html__( 'Todos (global)', 'agenda-lite' ) . '</option>';
		}
		foreach ( $employees as $employee ) {
			echo '<option value="' . esc_attr( (int) $employee->id ) . '"' . selected( $staff_scoped && (int) $employee->id === $scope_employee_id, true, false ) . '>' . esc_html( $employee->name ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="lc-cal-filter-item"><label>' . esc_html__( 'Servicio', 'agenda-lite' ) . '</label>';
		echo '<select data-lc-cal-filter-event>';
		echo '<option value="">' . esc_html__( 'Todos', 'agenda-lite' ) . '</option>';
		foreach ( $events as $event ) {
			echo '<option value="' . esc_attr( (int) $event->id ) . '">' . esc_html( $event->title ) . '</option>';
		}
		echo '</select></div>';
		echo '</div>';

		echo '<div class="lc-cal-stage" data-lc-cal-stage></div>';

		echo '</section>';

		echo '<div class="lc-cal-modal" data-lc-cal-create-modal hidden>';
		echo '<section class="lc-cal-detail-view lc-cal-detail-view--create">';
		echo '<div class="lc-cal-detail-head">';
		echo '<strong>' . esc_html__( 'Nueva reserva', 'agenda-lite' ) . '</strong>';
		echo '<button type="button" class="lc-cal-modal-close" data-lc-cal-create-close aria-label="' . esc_attr__( 'Cerrar', 'agenda-lite' ) . '"><i class="ri-close-line"></i></button>';
		echo '</div>';
		echo '<div class="lc-cal-detail-scroll">';
		echo '<form method="post" class="lc-calendar-form lc-calendar-form--create" data-lc-create-form action="' . esc_url( Helpers::admin_request_url( 'admin-post.php' ) ) . '" enctype="multipart/form-data">';
		wp_nonce_field( 'litecal_create_booking_full' );
		echo '<input type="hidden" name="action" value="litecal_create_booking_full" />';
		echo '<div class="lc-cal-create-flow">';
		echo '<div class="lc-cal-create-main">';
		echo '<div class="lc-cal-create-topbar">';
		echo '<div class="lc-cal-create-field"><label>' . esc_html__( 'Servicio', 'agenda-lite' ) . '</label>';
		echo '<select name="event_id" data-lc-create-event required>';
		echo '<option value="">' . esc_html__( 'Selecciona un servicio', 'agenda-lite' ) . '</option>';
		foreach ( $events as $event ) {
			$event_employee_ids = array_values(
				array_filter(
					array_map(
						static function ( $item ) {
							return (int) ( $item->id ?? 0 );
						},
						(array) Events::employees( (int) ( $event->id ?? 0 ) )
					)
				)
			);
			echo '<option value="' . esc_attr( (int) $event->id ) . '" data-employee-ids="' . esc_attr( implode( ',', $event_employee_ids ) ) . '">' . esc_html( $event->title ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="lc-cal-create-field"><label>' . esc_html__( 'Profesional', 'agenda-lite' ) . '</label>';
		echo '<select name="employee_id" data-lc-create-employee>';
		if ( ! $staff_scoped ) {
			echo '<option value="">' . esc_html__( 'Selecciona un profesional', 'agenda-lite' ) . '</option>';
		}
		foreach ( $employees as $employee ) {
			$employee_title  = sanitize_text_field( (string) ( $employee->title ?? '' ) );
			$employee_avatar = esc_url( (string) ( $employee->avatar_url ?? '' ) );
			echo '<option value="' . esc_attr( (int) $employee->id ) . '" data-title="' . esc_attr( $employee_title ) . '" data-avatar="' . esc_attr( $employee_avatar ) . '">' . esc_html( $employee->name ) . '</option>';
		}
		echo '</select></div>';
		echo '<div class="lc-cal-create-field"><label>' . esc_html__( 'Estado', 'agenda-lite' ) . '</label>';
		echo '<select name="status" data-lc-create-status>';
		echo '<option value="confirmed">' . esc_html__( 'Confirmada', 'agenda-lite' ) . '</option>';
		echo '<option value="pending">' . esc_html__( 'Pendiente', 'agenda-lite' ) . '</option>';
		echo '</select></div>';
		echo '</div>';
		echo '<div class="lc-card lc-cal-create-card">';
		echo '<aside class="lc-panel lc-panel-left lc-cal-create-summary" data-lc-create-summary></aside>';
		echo '<section class="lc-panel lc-panel-middle lc-cal-create-panel lc-cal-create-panel--calendar">';
		echo '<div class="lc-step">' . esc_html__( 'Paso 1 · Fecha', 'agenda-lite' ) . '</div>';
		echo '<div class="lc-calendar" data-lc-create-calendar></div>';
		echo '<input type="hidden" name="booking_date" data-lc-create-date required />';
		echo '</section>';
		echo '<section class="lc-panel lc-panel-right lc-cal-create-panel lc-cal-create-panel--slots">';
		echo '<div class="lc-stage lc-stage-select" data-lc-create-stage="select">';
		echo '<div class="lc-step">' . esc_html__( 'Paso 2 · Horarios', 'agenda-lite' ) . '</div>';
		echo '<div class="lc-slots-header">';
		echo '<div class="lc-slots-date" data-lc-create-slot-date>' . esc_html__( 'Selecciona un día', 'agenda-lite' ) . '</div>';
		echo '<div class="lc-time-toggle is-disabled" data-lc-create-time-toggle>';
		echo '<button type="button" class="lc-time-option is-active" data-lc-create-time-format="12h">12h</button>';
		echo '<button type="button" class="lc-time-option" data-lc-create-time-format="24h">24h</button>';
		echo '</div>';
		echo '</div>';
		echo '<div class="lc-slots lc-cal-slot-list lc-cal-slot-list--create" data-lc-create-slot-list><div class="lc-cal-slot-empty">' . esc_html__( 'Selecciona servicio, profesional y fecha para ver horarios.', 'agenda-lite' ) . '</div></div>';
		echo '<div class="lc-modality-chooser-wrap" data-lc-create-modality-wrap></div>';
		echo '<div class="lc-cal-create-slot-picked" data-lc-create-slot-picked>' . esc_html__( 'Sin horario seleccionado.', 'agenda-lite' ) . '</div>';
		echo '<div class="lc-form-actions lc-cal-create-actions"><button class="lc-btn lc-next" type="button" data-lc-create-next disabled>' . esc_html__( 'Siguiente', 'agenda-lite' ) . '</button></div>';
		echo '</div>';
		echo '<input type="hidden" name="booking_time" data-lc-create-time required />';
		echo '<input type="hidden" name="modality" data-lc-create-modality />';
		echo '<input type="hidden" name="slot_modality" data-lc-create-slot-modality />';
		echo '<div class="lc-stage lc-stage-form" data-lc-create-stage="form">';
		echo '<div class="lc-form-header"><button class="lc-link" type="button" data-lc-create-back>' . esc_html__( 'Volver', 'agenda-lite' ) . '</button><div class="lc-step">' . esc_html__( 'Paso 3 · Información', 'agenda-lite' ) . '</div></div>';
		echo '<div class="lc-form lc-cal-create-form">';
		echo '<div class="lc-cal-create-field"><label data-lc-create-label="first_name">' . esc_html__( 'Nombre', 'agenda-lite' ) . '</label><input name="first_name" data-lc-create-first-name required /></div>';
		echo '<div class="lc-cal-create-field"><label data-lc-create-label="last_name">' . esc_html__( 'Apellido', 'agenda-lite' ) . '</label><input name="last_name" data-lc-create-last-name required /></div>';
		echo '<div class="lc-cal-create-field"><label data-lc-create-label="email">' . esc_html__( 'Email', 'agenda-lite' ) . '</label><input name="email" type="email" data-lc-create-email required /></div>';
		echo '<div class="lc-cal-create-field"><label data-lc-create-label="phone">' . esc_html__( 'Teléfono', 'agenda-lite' ) . '</label><input name="phone" class="lc-phone-input lc-phone-field" data-lc-create-phone type="tel" /></div>';
		echo '<div class="lc-cal-create-custom-wrap" data-lc-create-custom-wrap></div>';
		echo '<div class="lc-cal-create-field is-full"><label>' . esc_html__( 'Nota interna', 'agenda-lite' ) . '</label><textarea name="message" data-lc-create-message></textarea></div>';
		echo '</div>';
		echo '<div class="lc-form-actions lc-cal-create-actions"><button class="lc-btn lc-next" type="submit">' . esc_html__( 'Crear reserva', 'agenda-lite' ) . '</button></div>';
		echo '</div>';
		echo '</section>';
		echo '</div>';
		echo '</div>';
		echo '</div>';
		echo '</form>';
		echo '<div class="lc-cal-create-custom-templates" data-lc-create-custom-templates hidden>';
		foreach ( $events as $event ) {
			echo '<template data-lc-create-custom-template="' . esc_attr( (int) $event->id ) . '">';
			echo self::render_create_booking_custom_fields_markup( $event ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Custom field markup is escaped at render time.
			echo '</template>';
		}
		echo '</div>';
		echo '<script type="application/json" data-lc-create-events-json>' . wp_json_encode( $create_event_meta ) . '</script>';
		echo '</div>';
		echo '</section>';
		echo '</div>';

		echo '<div class="lc-cal-modal" data-lc-cal-modal hidden>';
		echo '<section class="lc-cal-detail-view" data-lc-cal-detail-view>';
		echo '<div class="lc-cal-detail-head">';
		echo '<strong>' . esc_html__( 'Detalle de reserva', 'agenda-lite' ) . '</strong>';
		echo '<button type="button" class="lc-cal-modal-close" data-lc-cal-modal-close aria-label="' . esc_attr__( 'Cerrar', 'agenda-lite' ) . '"><i class="ri-close-line"></i></button>';
		echo '</div>';
		echo '<div class="lc-cal-detail-scroll">';
		echo '<div class="lc-calendar-booking-detail" data-lc-booking-detail></div>';
		echo '<form method="post" class="lc-calendar-form" data-lc-booking-form action="' . esc_url( Helpers::admin_request_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'litecal_update_booking_full' );
		echo '<input type="hidden" name="action" value="litecal_update_booking_full" />';
		echo '<input type="hidden" name="id" value="" data-lc-booking-id />';
		echo '<label>' . esc_html__( 'Estado', 'agenda-lite' ) . '</label>';
		echo '<select name="status" data-lc-booking-status>';
		foreach ( array( 'pending', 'confirmed', 'cancelled' ) as $status ) {
			echo '<option value="' . esc_attr( $status ) . '">' . esc_html( self::status_label( $status, 'booking' ) ) . '</option>';
		}
		echo '</select>';
		echo '<input type="hidden" name="attendance_status" value="unrecorded" data-lc-booking-attendance-status />';
		echo '<section class="lc-attendance-panel" data-lc-attendance-panel>';
		echo '<div class="lc-attendance-panel-head"><span><i class="ri-user-follow-line" aria-hidden="true"></i> ' . esc_html__( 'Asistencia', 'agenda-lite' ) . '</span><span class="lc-attendance-badge is-muted" data-lc-attendance-badge>' . esc_html__( 'Sin registro', 'agenda-lite' ) . '</span></div>';
		echo '<p>' . esc_html__( 'La confirmación del paciente es previa. El cierre real de atención se registra con Asistió o No asistió cuando la hora ya comenzó.', 'agenda-lite' ) . '</p>';
		echo '<div class="lc-attendance-panel-actions"><button type="button" class="button" data-lc-attendance-close="attended"><i class="ri-check-line" aria-hidden="true"></i> ' . esc_html__( 'Asistió', 'agenda-lite' ) . '</button><button type="button" class="button" data-lc-attendance-close="no_show"><i class="ri-close-line" aria-hidden="true"></i> ' . esc_html__( 'No asistió', 'agenda-lite' ) . '</button></div>';
		echo '</section>';
		echo '<input type="hidden" name="start_datetime" data-lc-booking-start />';
		echo '<input type="hidden" name="end_datetime" data-lc-booking-end />';
		echo '<label>' . esc_html__( 'Nombre', 'agenda-lite' ) . '</label><input name="name" data-lc-booking-name />';
		echo '<label>' . esc_html__( 'Email', 'agenda-lite' ) . '</label><input name="email" data-lc-booking-email />';
		echo '<label>' . esc_html__( 'Teléfono', 'agenda-lite' ) . '</label>';
		echo '<input name="phone" class="lc-phone-input lc-phone-field" data-lc-booking-phone type="tel" />';
		echo '<label>' . esc_html__( 'Nota interna', 'agenda-lite' ) . '</label><textarea name="message" data-lc-booking-message></textarea>';
		echo '<label>' . esc_html__( 'Profesional', 'agenda-lite' ) . '</label>';
		echo '<div class="lc-select" data-lc-select data-lc-select-name="employee_id">';
		echo '<input type="hidden" name="employee_id" value="" data-lc-select-input data-lc-booking-employee />';
		echo '<button type="button" class="lc-select-trigger" data-lc-select-trigger>';
		echo '<span class="lc-select-icon"><i class="ri-user-line"></i></span>';
		echo '<span class="lc-select-text">' . esc_html__( 'Sin asignar', 'agenda-lite' ) . '</span>';
		echo '<i class="ri-arrow-down-s-line"></i>';
		echo '</button>';
		echo '<div class="lc-select-menu">';
		if ( ! $staff_scoped ) {
			echo '<button type="button" class="lc-select-option" data-lc-select-option data-value="">';
			echo '<span class="lc-select-option-icon"><i class="ri-user-line"></i></span>';
			echo '<span class="lc-select-option-text">' . esc_html__( 'Sin asignar', 'agenda-lite' ) . '</span>';
			echo '<small>-</small>';
			echo '</button>';
		}
		foreach ( $employees as $employee ) {
			$parts       = preg_split( '/\s+/', trim( (string) $employee->name ) );
			$initials    = strtoupper( substr( $parts[0] ?? '', 0, 1 ) . substr( $parts[1] ?? '', 0, 1 ) );
			$color_class = self::avatar_color( (string) $employee->name );
			echo '<button type="button" class="lc-select-option" data-lc-select-option data-value="' . esc_attr( $employee->id ) . '">';
			echo '<span class="lc-select-option-icon">';
			if ( ! empty( $employee->avatar_url ) ) {
				echo '<img src="' . esc_url( $employee->avatar_url ) . '" alt="' . esc_attr( $employee->name ) . '" />';
			} else {
				echo '<span class="lc-avatar lc-avatar-sm lc-avatar-badge ' . esc_attr( $color_class ) . '">' . esc_html( $initials ?: '•' ) . '</span>';
			}
			echo '</span>';
			echo '<span class="lc-select-option-text">' . esc_html( $employee->name ) . '</span>';
			echo '<small>' . esc_html( $employee->email ?: '-' ) . '</small>';
			echo '</button>';
		}
		echo '</div>';
		echo '</div>';
		echo '<div class="lc-calendar-form-actions lc-calendar-form-actions--split">';
		echo '<button class="button button-primary">' . esc_html__( 'Actualizar', 'agenda-lite' ) . '</button>';
		echo '</div>';
		echo '</form>';
		echo '</div>';
		echo '</section>';
		echo '</div>';
		echo '<div class="lc-cal-slot-modal" data-lc-cal-slot-modal hidden>';
		echo '<section class="lc-cal-slot-picker">';
		echo '<div class="lc-cal-slot-head">';
		echo '<strong>' . esc_html__( 'Selecciona nueva hora', 'agenda-lite' ) . '</strong>';
		echo '<button type="button" class="lc-cal-modal-close" data-lc-cal-slot-close aria-label="' . esc_attr__( 'Cerrar', 'agenda-lite' ) . '"><i class="ri-close-line"></i></button>';
		echo '</div>';
		echo '<div class="lc-cal-slot-sub" data-lc-cal-slot-date></div>';
		echo '<div class="lc-cal-slot-list" data-lc-cal-slot-list></div>';
		echo '<div class="lc-cal-slot-actions">';
		echo '<button type="button" class="button" data-lc-cal-slot-cancel>' . esc_html__( 'Cancelar', 'agenda-lite' ) . '</button>';
		echo '<button type="button" class="button button-primary" data-lc-cal-slot-apply disabled>' . esc_html__( 'Confirmar horario', 'agenda-lite' ) . '</button>';
		echo '</div>';
		echo '</section>';
		echo '</div>';
		echo '<div class="lc-cal-popover" data-lc-cal-popover hidden></div>';
		echo '</div>';
		echo '</div>';
		self::shell_end();
	}



	private static function customer_name_parts_from_booking( $booking ) {
		return CustomerService::customer_name_parts_from_booking( $booking );
	}

	private static function customer_history_button_html( $email_key, $count, $client_id = 0 ) {
		return CustomerService::customer_history_button_html( $email_key, $count, $client_id );
	}

	private static function customer_abuse_status_meta( $email_key, $include_history = false ) {
		return CustomerService::customer_abuse_status_meta( $email_key, $include_history );
	}

	private static function customer_email_keys_by_abuse_filter( $filter, $scope_employee_id = 0 ) {
		return CustomerService::customer_email_keys_by_abuse_filter( $filter, $scope_employee_id );
	}

	private static function grid_customer_row( $customer, $trash_view = false ) {
		return CustomerService::grid_customer_row(
			$customer,
			$trash_view,
			array(
				'format_date_short'            => static function ( $datetime ) {
					return self::format_date_short( $datetime );
				},
				'format_time_short'            => static function ( $datetime ) {
					return self::format_time_short( $datetime );
				},
				'customer_history_button_html' => static function ( $email_key, $count, $client_id = 0 ) {
					return self::customer_history_button_html( $email_key, $count, $client_id );
				},
				'customer_abuse_status_meta'   => static function ( $email_key, $include_history ) {
					return self::customer_abuse_status_meta( $email_key, $include_history );
				},
				'can_manage'                   => self::can_manage(),
				'is_booking_manager_user'      => self::is_booking_manager_user(),
			)
		);
	}

	private static function customer_history_html( $email_key, $scope_employee_id = 0, $client_id = 0 ) {
		return CustomerService::customer_history_html(
			$email_key,
			$scope_employee_id,
			array(
				'customer_name_parts_from_booking' => static function ( $booking ) {
					return self::customer_name_parts_from_booking( $booking );
				},
				'customer_abuse_status_meta'       => static function ( $customer_email_key, $include_history ) {
					return self::customer_abuse_status_meta( $customer_email_key, $include_history );
				},
				'status_label'                     => static function ( $status, $type ) {
					return self::status_label( $status, $type );
				},
				'booking_status_dot_class'         => static function ( $status ) {
					return self::booking_status_dot_class( $status );
				},
				'format_date_short'                => static function ( $datetime ) {
					return self::format_date_short( $datetime );
				},
				'format_time_short'                => static function ( $datetime ) {
					return self::format_time_short( $datetime );
				},
				'is_customer_removed_email_key'    => static function ( $customer_email_key ) {
					return self::is_customer_removed_email_key( $customer_email_key );
				},
				'can_manage'                       => self::can_manage(),
				),
			$client_id
		);
	}

	private static function normalize_customer_email_keys( $ids ) {
		return CustomerService::normalize_customer_email_keys( $ids );
	}

	private static function customer_trash_email_keys() {
		return CustomerService::customer_trash_email_keys();
	}

	private static function store_customer_trash_email_keys( array $emails ) {
		CustomerService::store_customer_trash_email_keys( $emails );
	}

	private static function add_customer_emails_to_trash( array $emails ) {
		CustomerService::add_customer_emails_to_trash( $emails );
	}

	private static function remove_customer_emails_from_trash( array $emails ) {
		CustomerService::remove_customer_emails_from_trash( $emails );
	}

	private static function customer_removed_email_keys() {
		return CustomerService::customer_removed_email_keys();
	}

	private static function store_customer_removed_email_keys( array $emails ) {
		CustomerService::store_customer_removed_email_keys( $emails );
	}

	private static function add_customer_emails_to_removed( array $emails ) {
		CustomerService::add_customer_emails_to_removed( $emails );
	}

	private static function is_customer_removed_email_key( $email_key ) {
		return CustomerService::is_customer_removed_email_key( $email_key );
	}

	private static function filter_owned_customer_email_keys( array $emails ) {
		return CustomerService::filter_owned_customer_email_keys( $emails, self::can_manage(), self::current_user_employee_id() );
	}

	private static function trash_customer_email_keys( array $emails, $scope_employee_id = 0 ) {
		return CustomerService::trash_customer_email_keys( $emails, $scope_employee_id );
	}

	private static function restore_customer_email_keys( array $emails, $scope_employee_id = 0 ) {
		return CustomerService::restore_customer_email_keys( $emails, $scope_employee_id );
	}

	private static function delete_customer_email_keys_permanently( array $emails, $scope_employee_id = 0 ) {
		return CustomerService::delete_customer_email_keys_permanently( $emails, $scope_employee_id );
	}

	public static function appearance() {
		$appearance      = get_option( 'litecal_appearance', array() );
		$accent          = $appearance['accent'] ?? '#083a53';
		$accent_text     = $appearance['accent_text'] ?? '#ffffff';
		$show_powered_by = isset( $appearance['show_powered_by'] ) && ! empty( $appearance['show_powered_by'] );

		self::shell_start( 'appearance' );
		echo '<div class="lc-admin">';
		echo '<h1>Apariencia</h1>';
		echo '<div class="lc-card">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'litecal_save_appearance' );
		echo '<input type="hidden" name="action" value="litecal_save_appearance" />';
		echo '<label>Color principal</label>';
		echo '<div class="lc-color-row">';
		echo '<span class="lc-pickr-mount" data-lc-pickr-mount><button type="button" class="lc-pickr-trigger" data-lc-pickr-trigger aria-label="' . esc_attr__( 'Seleccionar color principal', 'agenda-lite' ) . '"></button><input class="lc-pickr-native" type="color" value="' . esc_attr( $accent ) . '" data-lc-pickr-native tabindex="-1" aria-hidden="true" /></span>';
		echo '<input class="lc-color-input lc-color-input--picker" type="text" name="accent" value="' . esc_attr( $accent ) . '" data-default-color="#083a53" data-lc-color-input />';
		echo '<span class="lc-color-value" data-lc-color-value>' . esc_html( $accent ) . '</span>';
		echo '</div>';
		echo '<label>Color de texto en botones</label>';
		echo '<div class="lc-color-row">';
		echo '<span class="lc-pickr-mount" data-lc-pickr-mount><button type="button" class="lc-pickr-trigger" data-lc-pickr-trigger aria-label="' . esc_attr__( 'Seleccionar color de texto en botones', 'agenda-lite' ) . '"></button><input class="lc-pickr-native" type="color" value="' . esc_attr( $accent_text ) . '" data-lc-pickr-native tabindex="-1" aria-hidden="true" /></span>';
		echo '<input class="lc-color-input lc-color-input--picker" type="text" name="accent_text" value="' . esc_attr( $accent_text ) . '" data-default-color="#ffffff" data-lc-color-input />';
		echo '<span class="lc-color-value" data-lc-color-value>' . esc_html( $accent_text ) . '</span>';
		echo '</div>';
		echo '<label class="lc-check-row">';
		echo '<input type="hidden" name="show_powered_by" value="0" />';
		echo '<input type="checkbox" name="show_powered_by" value="1" ' . checked( $show_powered_by, true, false ) . ' />';
		echo '<span>' . esc_html__( 'Mostrar “Desarrollado por” debajo del calendario', 'agenda-lite' ) . '</span>';
		echo '</label>';
		echo '<p class="description">' . esc_html__( 'Actívalo si deseas mostrar la marca en el frontend.', 'agenda-lite' ) . '</p>';
		echo '<button class="button button-primary">Guardar</button>';
		echo '</form>';
		echo '</div>';
		echo '</div>';
		self::shell_end();
	}

	public static function save_appearance() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_appearance' );
		$accent          = sanitize_hex_color( wp_unslash( $_POST['accent'] ?? '#083a53' ) );
		$accent_text     = sanitize_hex_color( wp_unslash( $_POST['accent_text'] ?? '#ffffff' ) );
		$show_powered_by = ! empty( $_POST['show_powered_by'] ) ? 1 : 0;
		update_option(
			'litecal_appearance',
			array(
				'accent'          => $accent ?: '#083a53',
				'accent_text'     => $accent_text ?: '#ffffff',
				'show_powered_by' => $show_powered_by,
			)
		);
		self::flash_notice( esc_html__( 'Apariencia guardada.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( Helpers::admin_url( 'settings' ) );
		exit;
	}

	public static function mail_from( $from ) {
		$settings = get_option( 'litecal_settings', array() );
		$email    = sanitize_email( $settings['email_from_email'] ?? '' );
		return $email ?: $from;
	}

	public static function mail_from_name( $name ) {
		$settings  = get_option( 'litecal_settings', array() );
		$from_name = sanitize_text_field( $settings['email_from_name'] ?? '' );
		return $from_name ?: $name;
	}

	public static function test_smtp() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_settings' );
		$host       = sanitize_text_field( wp_unslash( $_POST['smtp_host'] ?? '' ) );
		$port       = sanitize_text_field( wp_unslash( $_POST['smtp_port'] ?? '' ) );
		$user       = sanitize_text_field( wp_unslash( $_POST['smtp_user'] ?? '' ) );
		$pass       = (string) wp_unslash( $_POST['smtp_pass'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Password must be preserved in raw form.
		$enc        = sanitize_text_field( wp_unslash( $_POST['smtp_encryption'] ?? 'none' ) );
		$test_email = sanitize_email( wp_unslash( $_POST['smtp_test_email'] ?? get_option( 'admin_email' ) ) );

		add_action(
			'phpmailer_init',
			function ( $phpmailer ) use ( $host, $port, $user, $pass, $enc ) {
				$phpmailer->isSMTP();
				$phpmailer->Host     = $host;
				$phpmailer->SMTPAuth = ! empty( $user );
				$phpmailer->Username = $user;
				$phpmailer->Password = $pass;
				if ( ! empty( $port ) ) {
					$phpmailer->Port = (int) $port;
				}
				if ( $enc && $enc !== 'none' ) {
					$phpmailer->SMTPSecure = $enc;
				}
			}
		);

		$ok = wp_mail( $test_email, 'Agenda Lite - Prueba SMTP', 'Este es un correo de prueba de Agenda Lite.' );
		if ( $ok ) {
			self::flash_notice( esc_html__( 'Correo de prueba enviado correctamente.', 'agenda-lite' ), 'success' );
		} else {
			self::flash_notice( esc_html__( 'No se pudo enviar el correo de prueba. Revisa tus datos SMTP.', 'agenda-lite' ), 'error' );
		}
		$tab = sanitize_text_field( wp_unslash( $_POST['tab'] ?? 'smtp' ) );
		wp_safe_redirect( Helpers::admin_url( 'settings' ) . '&tab=' . $tab );
		exit;
	}

	public static function toggle_template() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_toggle_template' );
		$template = sanitize_text_field( wp_unslash( $_POST['template'] ?? '' ) );
		if ( $template ) {
			$statuses              = get_option( 'litecal_email_template_status', array() );
			$statuses[ $template ] = ! empty( $_POST['active'] ) ? 1 : 0;
			update_option( 'litecal_email_template_status', $statuses );
			self::flash_notice( esc_html__( 'Estado de plantilla actualizado.', 'agenda-lite' ), 'success' );
		}
		wp_safe_redirect( Helpers::admin_url( 'settings' ) . '&tab=templates' );
		exit;
	}

	public static function delete_template() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		$nonce = sanitize_text_field( (string) wp_unslash( $_POST['_wpnonce'] ?? ( $_GET['_wpnonce'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is validated immediately below.
		if ( $nonce === '' || ( ! wp_verify_nonce( $nonce, 'litecal_delete_template' ) && ! wp_verify_nonce( $nonce, 'litecal_toggle_template' ) ) ) {
			self::flash_notice( esc_html__( 'Solicitud no válida. Recarga la página e inténtalo nuevamente.', 'agenda-lite' ), 'error' );
			wp_safe_redirect( Helpers::admin_url( 'settings' ) . '&tab=templates' );
			exit;
		}
		self::flash_notice( esc_html__( 'Las plantillas son fijas. Puedes activarlas o desactivarlas con el interruptor.', 'agenda-lite' ), 'error' );
		wp_safe_redirect( Helpers::admin_url( 'settings' ) . '&tab=templates' );
		exit;
	}

	public static function save_availability() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_availability' );
		$scope    = sanitize_text_field( wp_unslash( $_POST['scope'] ?? 'global' ) );
		$scope_id = null;
		if ( $scope === 'event' ) {
			$scope_id = absint( wp_unslash( $_POST['scope_event_id'] ?? 0 ) );
		} elseif ( $scope === 'employee' ) {
			$scope_id = absint( wp_unslash( $_POST['scope_employee_id'] ?? 0 ) );
		}
		global $wpdb;
		$table = $wpdb->prefix . 'litecal_availability';
		$wpdb->delete(
			$table,
			array(
				'scope'    => $scope,
				'scope_id' => $scope_id,
			)
		);
		$now  = current_time( 'mysql' );
		$days = array_map( 'absint', (array) wp_unslash( $_POST['day'] ?? array() ) );
		foreach ( $days as $index => $day ) {
			$start = sanitize_text_field( wp_unslash( $_POST['start'][ $index ] ?? '' ) );
			$end   = sanitize_text_field( wp_unslash( $_POST['end'][ $index ] ?? '' ) );
			if ( ! $start || ! $end ) {
				continue;
			}
			$wpdb->insert(
				$table,
				array(
					'scope'       => $scope,
					'scope_id'    => $scope_id,
					'day_of_week' => (int) $day,
					'start_time'  => $start . ':00',
					'end_time'    => $end . ':00',
					'created_at'  => $now,
				)
			);
		}
		wp_safe_redirect( Helpers::admin_url( 'availability' ) );
		exit;
	}

	public static function save_schedule() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_schedule' );
		$schedule_id       = sanitize_text_field( wp_unslash( $_POST['schedule_id'] ?? 'default' ) );
		$name              = sanitize_text_field( wp_unslash( $_POST['schedule_name'] ?? 'Horas laborales' ) );
		$timezone          = \LiteCal\Core\Helpers::site_timezone_name();
		$schedules         = get_option( 'litecal_schedules', array() );
		$existing          = is_array( $schedules[ $schedule_id ] ?? null ) ? $schedules[ $schedule_id ] : array();
		$days              = array();
		$breaks            = array();
		$bounds            = array();
		$modalities        = array();
		$invalid_day_count = 0;
		$day_enabled_raw   = array();
		if ( isset( $_POST['day_enabled'] ) && is_array( $_POST['day_enabled'] ) ) {
			$day_enabled_raw = array_map( 'sanitize_text_field', wp_unslash( $_POST['day_enabled'] ) );
		}
		foreach ( range( 1, 7 ) as $day ) {
			$enabled_value = $day_enabled_raw[ $day ] ?? '';
			$enabled       = in_array( (string) $enabled_value, array( '1', 'on', 'true' ), true );
			$start         = sanitize_text_field( wp_unslash( $_POST['start'][ $day ] ?? '' ) );
			$end           = sanitize_text_field( wp_unslash( $_POST['end'][ $day ] ?? '' ) );
			if ( $enabled && $start && $end && preg_match( '/^\d{2}:\d{2}$/', $start ) && preg_match( '/^\d{2}:\d{2}$/', $end ) && $start < $end ) {
				$day_ranges        = array();
				$break_start       = sanitize_text_field( wp_unslash( $_POST['break_start'][ $day ] ?? '' ) );
				$break_end         = sanitize_text_field( wp_unslash( $_POST['break_end'][ $day ] ?? '' ) );
				$break_enabled_raw = absint( wp_unslash( $_POST['break_enabled'][ $day ] ?? 0 ) );
				$break_enabled     = ( $break_enabled_raw === 1 );
				if ( $break_enabled && ( $break_start === '' || $break_end === '' ) && ! empty( $existing['breaks'][ $day ] ) && is_array( $existing['breaks'][ $day ] ) ) {
					$existing_break_start = sanitize_text_field( (string) ( $existing['breaks'][ $day ]['start'] ?? '' ) );
					$existing_break_end   = sanitize_text_field( (string) ( $existing['breaks'][ $day ]['end'] ?? '' ) );
					if ( preg_match( '/^\d{2}:\d{2}$/', $existing_break_start ) && preg_match( '/^\d{2}:\d{2}$/', $existing_break_end ) ) {
						$break_start = $existing_break_start;
						$break_end   = $existing_break_end;
					}
				}
				$valid_break       = $break_enabled
					&& preg_match( '/^\d{2}:\d{2}$/', $break_start )
					&& preg_match( '/^\d{2}:\d{2}$/', $break_end )
					&& $start < $break_start
					&& $break_start < $break_end
					&& $break_end < $end;

				if ( $valid_break ) {
					$day_ranges[]   = array(
						'start' => $start,
						'end'   => $break_start,
					);
					$day_ranges[]   = array(
						'start' => $break_end,
						'end'   => $end,
					);
					$breaks[ $day ] = array(
						'start' => $break_start,
						'end'   => $break_end,
					);
				} else {
					$day_ranges[] = array(
						'start' => $start,
						'end'   => $end,
					);
				}
				$days[ $day ]   = $day_ranges;
				$bounds[ $day ] = array(
					'start' => $start,
					'end'   => $end,
				);
				$raw_modality = sanitize_key( wp_unslash( $_POST['modality'][ $day ] ?? '' ) );
				$allowed_modalities = array( 'presencial', 'virtual', 'mixto' );
				if ( in_array( $raw_modality, $allowed_modalities, true ) ) {
					$modalities[ $day ] = $raw_modality;
				}
			} elseif ( $enabled ) {
				++$invalid_day_count;
			}
		}
		if ( ! empty( $day_enabled_raw ) && empty( $days ) && $invalid_day_count > 0 ) {
			if ( ! empty( $existing['days'] ) && is_array( $existing['days'] ) ) {
				$days = $existing['days'];
			}
			if ( ! empty( $existing['breaks'] ) && is_array( $existing['breaks'] ) ) {
				$breaks = $existing['breaks'];
			}
			if ( ! empty( $existing['bounds'] ) && is_array( $existing['bounds'] ) ) {
				$bounds = $existing['bounds'];
			}
			if ( ! empty( $existing['modalities'] ) && is_array( $existing['modalities'] ) ) {
				$modalities = $existing['modalities'];
			}
			self::flash_notice( esc_html__( 'No se guardaron cambios porque hay horarios inválidos. Revisa horas de inicio y término.', 'agenda-lite' ), 'error' );
		}
		$schedules[ $schedule_id ] = array(
			'id'         => $schedule_id,
			'name'       => $name !== '' ? $name : ( (string) ( $existing['name'] ?? 'Horas laborales' ) ),
			'timezone'   => $timezone,
			'days'       => $days,
			'breaks'     => $breaks,
			'bounds'     => $bounds,
			'modalities' => $modalities,
		);
		update_option( 'litecal_schedules', $schedules );
		if ( ! get_option( 'litecal_default_schedule' ) ) {
			update_option( 'litecal_default_schedule', $schedule_id );
		}
		if ( empty( $day_enabled_raw ) || $invalid_day_count === 0 || ! empty( $days ) ) {
			self::flash_notice( esc_html__( 'Horario guardado.', 'agenda-lite' ), 'success' );
		}
		wp_safe_redirect( Helpers::admin_url( 'availability' ) . '&schedule_id=' . $schedule_id );
		exit;
	}

	public static function new_schedule() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_new_schedule' );
		$id               = 'schedule_' . wp_rand( 1000, 9999 );
		$schedules        = get_option( 'litecal_schedules', array() );
		$had_any          = ! empty( $schedules );
		$schedules[ $id ] = array(
			'id'       => $id,
			'name'     => 'Nuevo horario',
			'timezone' => \LiteCal\Core\Helpers::site_timezone_name(),
			'days'     => array(),
		);
		update_option( 'litecal_schedules', $schedules );
		if ( ! $had_any ) {
			update_option( 'litecal_default_schedule', $id );
		}
		wp_safe_redirect( Helpers::admin_url( 'availability' ) . '&schedule_id=' . $id );
		exit;
	}

	public static function delete_schedule() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_delete_schedule' );
		$id        = sanitize_text_field( wp_unslash( $_POST['schedule_id'] ?? '' ) );
		$schedules = get_option( 'litecal_schedules', array() );
		if ( $id && isset( $schedules[ $id ] ) ) {
			unset( $schedules[ $id ] );
			update_option( 'litecal_schedules', $schedules );
			if ( get_option( 'litecal_default_schedule' ) === $id ) {
				$first = array_key_first( $schedules ) ?: 'default';
				update_option( 'litecal_default_schedule', $first );
			}
			self::flash_notice( esc_html__( 'Horario eliminado.', 'agenda-lite' ), 'success' );
		}
		wp_safe_redirect( Helpers::admin_url( 'availability' ) );
		exit;
	}

	public static function set_default_schedule() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_set_default_schedule' );
		$id = sanitize_text_field( wp_unslash( $_POST['schedule_id'] ?? '' ) );
		if ( $id && ! empty( $_POST['is_default'] ) ) {
			update_option( 'litecal_default_schedule', $id );
			self::flash_notice( esc_html__( 'Horario predeterminado actualizado.', 'agenda-lite' ), 'success' );
		}
		wp_safe_redirect( Helpers::admin_url( 'availability' ) . '&schedule_id=' . $id );
		exit;
	}

	public static function currency_flag( $currency ) {
		return FinanceService::currency_flag( $currency );
	}

	public static function currency_options() {
		return FinanceService::currency_options();
	}

	public static function supported_currency_codes() {
		return FinanceService::supported_currency_codes();
	}

	public static function tax_settings( $settings = null ) {
		return FinanceService::tax_settings( $settings );
	}

	public static function calculate_tax_totals( $amount, $settings = null ) {
		return FinanceService::calculate_tax_totals( $amount, $settings );
	}

	public static function secondary_currency_enabled( $settings = null ) {
		return FinanceService::secondary_currency_enabled( $settings );
	}

	public static function secondary_currency_rates( $settings = null ) {
		return FinanceService::secondary_currency_rates( $settings );
	}

	public static function active_payment_provider_keys( $integrations = null ) {
		return FinanceService::active_payment_provider_keys( $integrations );
	}

	public static function provider_base_currency( $provider ) {
		return FinanceService::provider_base_currency( $provider );
	}

	public static function secondary_currency_provider_rates( $settings = null ) {
		return FinanceService::secondary_currency_provider_rates( $settings );
	}

	public static function payment_provider_currency( $provider, $global_currency, $settings = null ) {
		return FinanceService::payment_provider_currency( $provider, $global_currency, $settings );
	}

	public static function convert_from_global( $amount, $global_currency, $target_currency, $settings = null ) {
		return FinanceService::convert_from_global( $amount, $global_currency, $target_currency, $settings );
	}

	public static function convert_from_global_for_provider( $amount, $global_currency, $provider, $settings = null ) {
		return FinanceService::convert_from_global_for_provider( $amount, $global_currency, $provider, $settings );
	}

	public static function payment_methods_for_event( $global_currency, array $event_options = array(), $amount_global = null ) {
		return FinanceService::payment_methods_for_event( $global_currency, $event_options, $amount_global );
	}

	public static function currency_meta( $currency ) {
		return FinanceService::currency_meta( $currency );
	}

	public static function parse_money( $value, $currency ) {
		return FinanceService::parse_money( $value, $currency );
	}

	/**
	 * Filter: inject modality data into schedule option before it is written to DB.
	 * Fires whenever any code (Free or Pro) calls update_option( 'litecal_schedules', ... ).
	 *
	 * @param mixed $new_value New value about to be saved.
	 * @param mixed $old_value Previous value.
	 * @return mixed Modified value with modality injected.
	 */
	public static function inject_schedule_modality( $new_value, $old_value ) {
		if ( ! is_admin() ) {
			return $new_value;
		}
		$action = sanitize_key( wp_unslash( $_POST['action'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $action !== 'litecal_save_schedule' ) {
			return $new_value;
		}
		$posted_modalities = array();
		if ( isset( $_POST['modality'] ) && is_array( $_POST['modality'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$posted_modalities = array_map( 'sanitize_key', wp_unslash( $_POST['modality'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( empty( $posted_modalities ) ) {
			return $new_value;
		}
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'litecal_save_schedule' ) ) {
			return $new_value;
		}
		if ( ! is_array( $new_value ) ) {
			return $new_value;
		}
		$schedule_id = sanitize_text_field( wp_unslash( $_POST['schedule_id'] ?? '' ) );
		if ( ! $schedule_id || ! isset( $new_value[ $schedule_id ] ) ) {
			return $new_value;
		}
		$allowed    = array( 'presencial', 'virtual', 'mixto' );
		$modalities = array();
		foreach ( $posted_modalities as $day => $mod ) {
			$day = absint( $day );
			$mod = sanitize_key( (string) $mod );
			if ( $day >= 1 && $day <= 7 && in_array( $mod, $allowed, true ) ) {
				$modalities[ $day ] = $mod;
			}
		}
		$new_value[ $schedule_id ]['modalities'] = $modalities;
		return $new_value;
	}

	private static function is_virtual_location( $location ) {
		$location = sanitize_key( (string) $location );
		return in_array( $location, array( 'google_meet', 'zoom', 'online', 'virtual' ), true );
	}

	public static function format_money( $value, $currency ) {
		return FinanceService::format_money( $value, $currency );
	}

	public static function format_money_label( $value, $currency ) {
		return FinanceService::format_money_label( $value, $currency );
	}

	public static function admin_menu_css() {
		$handle = 'litecal-admin-menu-icons';
		if ( ! wp_style_is( $handle, 'registered' ) ) {
			wp_register_style( $handle, '', array(), LITECAL_VERSION );
		}
		wp_enqueue_style( $handle );
		wp_add_inline_style(
			$handle,
			'#toplevel_page_litecal-dashboard .wp-menu-image:before{display:none !important;}'
			. '#toplevel_page_litecal-dashboard .wp-menu-image{display:flex;align-items:center;justify-content:center;}'
			. '#toplevel_page_litecal-dashboard .wp-menu-image img{opacity:1 !important;filter:none !important;width:20px !important;height:20px !important;max-width:20px !important;max-height:20px !important;padding:0px 0 0 !important;margin:0 auto !important;display:block !important;transition:none !important;transform:none !important;}'
		);
	}
}
