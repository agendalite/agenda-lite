<?php
/**
 * Plugin Name: Agenda Lite
 * Plugin URI: https://www.agendalite.com
 * Description: Plataforma profesional de reservas online para WordPress: agenda, pagos, automatizaciones e integraciones.
 * Version: 1.0.1
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Hostnauta
 * Author URI: https://www.hostnauta.com
 * Text Domain: agenda-lite
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package LiteCal
 */

// phpcs:disable Squiz.Commenting,WordPress.NamingConventions.ValidVariableName -- Project style preference: keep concise docs and legacy variable names without functional impact.

// phpcs:disable WordPress.PHP.YodaConditions.NotYoda,Universal.Operators.DisallowShortTernary.Found -- Project style preference; no functional impact.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LITECAL_VERSION', '1.0.1' );
define( 'LITECAL_PATH', plugin_dir_path( __FILE__ ) );
define( 'LITECAL_URL', plugin_dir_url( __FILE__ ) );
define( 'LITECAL_TEXTDOMAIN', 'agenda-lite' );
define( 'LITECAL_BOOKING_MANAGER_ROLE', 'litecal_booking_manager' );
define( 'LITECAL_IS_FREE', true );

litecal_autoload();
add_filter( 'cron_schedules', array( 'LiteCal\\Core\\Plugin', 'register_cron_schedules' ), 1 );

function litecal_autoload() {
	spl_autoload_register(
		function ( $class ) {
			if ( strpos( $class, 'LiteCal\\' ) !== 0 ) {
				return;
			}
			$relative_path = str_replace( 'LiteCal\\', '', $class );
			$relative_path = str_replace( '\\', '/', $relative_path );
				$parts         = explode( '/', $relative_path );
				$class_name    = array_pop( $parts );
				$folder        = implode( '/', $parts );
				$paths         = array(
					LITECAL_PATH . 'includes/' . ( $folder ? $folder . '/' : '' ) . 'class-' . strtolower( (string) $class_name ) . '.php',
					LITECAL_PATH . 'includes/' . $relative_path . '.php',
				);
				if ( $folder === 'Frontend' || strpos( $folder, 'Frontend/' ) === 0 ) {
					$legacy_folder = 'Public' . substr( $folder, strlen( 'Frontend' ) );
					array_unshift(
						$paths,
						LITECAL_PATH . 'includes/' . $legacy_folder . '/class-' . strtolower( (string) $class_name ) . '.php',
						LITECAL_PATH . 'includes/' . str_replace( 'Frontend', 'Public', $relative_path ) . '.php'
					);
				}
				foreach ( $paths as $path ) {
				if ( file_exists( $path ) ) {
					require_once $path;
					return;
				}
			}
		}
	);
}

function litecal_pro_plugin_loaded() {
	return defined( 'LITECAL_PRO_FILE' );
}

function litecal_pro_is_active() {
	if ( ! litecal_pro_plugin_loaded() ) {
		return false;
	}
	return (bool) apply_filters( 'litecal_pro_is_active', false );
}

function litecal_pro_feature_enabled( $feature ) {
	$feature = sanitize_key( (string) $feature );
	if ( $feature === '' ) {
		return false;
	}
	if ( ! litecal_pro_is_active() ) {
		return false;
	}
	return (bool) apply_filters( 'litecal_pro_feature_enabled', false, $feature );
}

function litecal_pro_upgrade_url() {
	$default = 'https://www.agendalite.com/';
	$url     = (string) apply_filters( 'litecal_pro_upgrade_url', $default );
	if ( $url === '' ) {
		$url = $default;
	}
	return esc_url_raw( $url );
}

function litecal_register_module_compat() {
	if ( litecal_pro_plugin_loaded() ) {
		return;
	}
	$compat_file = LITECAL_PATH . 'includes/Compatibility/class-modulecompat.php';
	if ( ! file_exists( $compat_file ) ) {
		return;
	}
	require_once $compat_file;
	if ( class_exists( '\\LiteCal\\Compatibility\\ModuleCompat' ) ) {
		\LiteCal\Compatibility\ModuleCompat::register_aliases();
	}
}

function litecal_grant_caps() {
	litecal_sync_caps();
}

function litecal_default_role_caps() {
	return array( 'administrator' );
}

function litecal_allowed_role_caps() {
	$roles        = litecal_default_role_caps();
	$booking_role = defined( 'LITECAL_BOOKING_MANAGER_ROLE' ) ? sanitize_key( (string) LITECAL_BOOKING_MANAGER_ROLE ) : 'litecal_booking_manager';
	$valid_roles  = array();
	if ( function_exists( 'wp_roles' ) && wp_roles() instanceof \WP_Roles ) {
		$valid_roles = array_keys( (array) wp_roles()->roles );
	}
	$roles = array_values(
		array_filter(
			array_map( 'sanitize_key', (array) $roles ),
			static function ( $slug ) use ( $valid_roles, $booking_role ) {
				if ( $slug === '' ) {
					return false;
				}
				if ( $slug === $booking_role ) {
					return false;
				}
				if ( empty( $valid_roles ) ) {
					return true;
				}
				return in_array( $slug, $valid_roles, true );
			}
		)
	);
	if ( ! in_array( 'administrator', $roles, true ) ) {
		$roles[] = 'administrator';
	}
	return array_values( array_unique( $roles ) );
}

function litecal_sync_caps( $allowed_roles = null ) {
	$allowed_roles = is_array( $allowed_roles ) ? $allowed_roles : litecal_allowed_role_caps();
	$booking_role  = defined( 'LITECAL_BOOKING_MANAGER_ROLE' ) ? sanitize_key( (string) LITECAL_BOOKING_MANAGER_ROLE ) : 'litecal_booking_manager';
	if ( ! in_array( 'administrator', $allowed_roles, true ) ) {
		$allowed_roles[] = 'administrator';
	}
	$all_roles = array();
	if ( function_exists( 'wp_roles' ) && wp_roles() instanceof \WP_Roles ) {
		$all_roles = array_keys( (array) wp_roles()->roles );
	} else {
		$all_roles = litecal_default_role_caps();
	}
	foreach ( $all_roles as $slug ) {
		$role = get_role( $slug );
		if ( ! $role ) {
			continue;
		}
		if ( $slug === $booking_role ) {
			if ( $role->has_cap( 'manage_agendalite' ) ) {
				$role->remove_cap( 'manage_agendalite' );
			}
			continue;
		}
		if ( in_array( $slug, $allowed_roles, true ) ) {
			if ( ! $role->has_cap( 'manage_agendalite' ) ) {
				$role->add_cap( 'manage_agendalite' );
			}
		} elseif ( $role->has_cap( 'manage_agendalite' ) ) {
			$role->remove_cap( 'manage_agendalite' );
		}
	}
}

function litecal_revoke_caps() {
	$all_roles = array();
	if ( function_exists( 'wp_roles' ) && wp_roles() instanceof \WP_Roles ) {
		$all_roles = array_keys( (array) wp_roles()->roles );
	} else {
		$all_roles = litecal_default_role_caps();
	}
	foreach ( $all_roles as $slug ) {
		$role = get_role( $slug );
		if ( $role && $role->has_cap( 'manage_agendalite' ) ) {
			$role->remove_cap( 'manage_agendalite' );
		}
	}
}

function litecal_add_free_plugin_action_links( $links ) {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( isset( get_plugins( '/agenda-lite-pro' )['agenda-lite-pro.php'] ) ) {
		return $links;
	}
	$url     = esc_url( admin_url( 'admin.php?page=litecal-upgrade' ) );
	$title   = esc_attr__( 'Conoce funciones adicionales para Agenda Lite', 'agenda-lite' );
	$label   = esc_html__( 'Funciones adicionales', 'agenda-lite' );
	$links[] = '<a class="lc-plugin-row-pro-link" href="' . $url . '" title="' . $title . '"><span class="lc-plugin-row-pro-label"><i class="ri-vip-crown-line" aria-hidden="true"></i><span>' . $label . '</span></span></a>';
	return $links;
}

function litecal_enqueue_plugin_row_pro_assets( $hook_suffix ) {
	if ( $hook_suffix !== 'plugins.php' ) {
		return;
	}
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( isset( get_plugins( '/agenda-lite-pro' )['agenda-lite-pro.php'] ) ) {
		return;
	}
	wp_enqueue_style(
		'litecal-remixicon-admin',
		LITECAL_URL . 'assets/vendor/remixicon/remixicon.css',
		array(),
		LITECAL_VERSION
	);
	wp_add_inline_style(
		'litecal-remixicon-admin',
		'.lc-plugin-row-pro-label{display:inline-flex;align-items:center;gap:6px;font-weight:600}.lc-plugin-row-pro-label .ri-vip-crown-line{font-size:15px;line-height:1;color:#c07a00}'
	);
}

function litecal_activate( $network_wide = false ) {
	$activate_blog = static function () {
		litecal_register_booking_manager_role();
		\LiteCal\Core\DB::activate();
		litecal_grant_caps();
		\LiteCal\Core\Plugin::activate_cron();
	};
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites( array( 'fields' => 'ids' ) );
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			$activate_blog();
			restore_current_blog();
		}
		return;
	}
	$activate_blog();
}

function litecal_deactivate( $network_wide = false ) {
	$deactivate_blog = static function () {
		\LiteCal\Core\Plugin::deactivate_cron();
		\LiteCal\Core\DB::deactivate();
		$settings = get_option( 'litecal_settings', array() );
		if ( ! empty( $settings['revoke_caps_on_deactivate'] ) ) {
			litecal_revoke_caps();
		}
	};
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites( array( 'fields' => 'ids' ) );
		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			$deactivate_blog();
			restore_current_blog();
		}
		return;
	}
	$deactivate_blog();
}

register_activation_hook( __FILE__, 'litecal_activate' );
register_deactivation_hook( __FILE__, 'litecal_deactivate' );

function litecal_register_booking_manager_role() {
	$role_key = defined( 'LITECAL_BOOKING_MANAGER_ROLE' ) ? LITECAL_BOOKING_MANAGER_ROLE : 'litecal_booking_manager';
	$caps     = array(
		'read'         => true,
		'upload_files' => true,
		'edit_posts'   => true,
	);
	if ( ! get_role( $role_key ) ) {
		add_role( $role_key, __( 'Gestor de reservas', 'agenda-lite' ), $caps );
	} else {
		$role = get_role( $role_key );
		if ( $role ) {
			foreach ( $caps as $cap => $grant ) {
				if ( $grant && ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap );
				}
			}
		}
	}
}

add_action(
	'plugins_loaded',
	function () {
		LiteCal\Core\Plugin::get_instance();
	},
	20
);
add_action(
	'init',
	function () {
		litecal_register_booking_manager_role();
		litecal_grant_caps();
	},
	20
);
add_action( 'plugins_loaded', 'litecal_register_module_compat', 1 );
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'litecal_add_free_plugin_action_links' );
add_action( 'admin_enqueue_scripts', 'litecal_enqueue_plugin_row_pro_assets' );

// Guardado de modalidad — filtro directo en plugin-root.php para que funcione incluso cuando Pro reemplaza Admin.
add_filter( 'pre_update_option_litecal_schedules', 'litecal_free_inject_schedule_modality', 10, 2 );
function litecal_free_inject_schedule_modality( $new_value, $old_value ) {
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
	$schedule_id = sanitize_text_field( wp_unslash( $_POST['schedule_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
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

// Módulo de modalidad — prioridad 20 para ejecutarse siempre, incluso cuando Pro reemplaza Admin::assets().
add_action( 'admin_enqueue_scripts', 'litecal_free_enqueue_modality', 20 );
function litecal_free_enqueue_modality( $hook ) {
	if ( strpos( $hook, 'litecal-availability' ) === false ) {
		return;
	}
	if ( wp_script_is( 'litecal-admin-modality', 'enqueued' ) ) {
		return; // Ya encolado (Free corriendo sin Pro).
	}
	$mod_js  = LITECAL_PATH . 'assets/admin/admin-modality.js';
	$mod_css = LITECAL_PATH . 'assets/admin/admin-modality.css';
	if ( file_exists( $mod_js ) ) {
		wp_enqueue_script( 'litecal-admin-modality', LITECAL_URL . 'assets/admin/admin-modality.js', array(), (string) filemtime( $mod_js ), true );
		$schedule_id = sanitize_text_field( wp_unslash( $_GET['schedule_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$schedules   = get_option( 'litecal_schedules', array() );
		$schedule    = is_array( $schedules[ $schedule_id ] ?? null ) ? $schedules[ $schedule_id ] : array();
		$mod_data    = is_array( $schedule['modalities'] ?? null ) ? $schedule['modalities'] : array();
		wp_localize_script(
			'litecal-admin-modality',
			'lcAdminModality',
			array(
				'modalities' => $mod_data,
				'labels'     => array(
					'presencial' => __( 'Presencial', 'agenda-lite' ),
					'virtual'    => __( 'Virtual', 'agenda-lite' ),
					'mixto'      => __( 'Mixto (cliente elige)', 'agenda-lite' ),
				),
			)
		);
	}
	if ( file_exists( $mod_css ) ) {
		wp_enqueue_style( 'litecal-admin-modality', LITECAL_URL . 'assets/admin/admin-modality.css', array(), (string) filemtime( $mod_css ) );
	}
}
