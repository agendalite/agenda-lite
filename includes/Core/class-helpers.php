<?php
/**
 * Shared utility helpers used across plugin modules.
 *
 * @package LiteCal
 */

namespace LiteCal\Core;

// phpcs:disable Squiz.Commenting,WordPress.NamingConventions.ValidVariableName -- Project style preference: keep concise docs and legacy variable names without functional impact.

// phpcs:disable WordPress.PHP.YodaConditions.NotYoda,Universal.Operators.DisallowShortTernary.Found -- Project style preference; no functional impact.

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uses trusted $wpdb->prefix table names for internal plugin tables.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Internal read from plugin tables.

class Helpers {

	public static function firewall_compatibility_warnings() {
		$warnings = array();
		$salt_fingerprint = hash(
			'sha256',
			(string) wp_salt( 'auth' ) . '|' . (string) wp_salt( 'secure_auth' ) . '|' . (string) wp_salt( 'logged_in' ) . '|' . (string) wp_salt( 'nonce' )
		);
		$salt_state = get_option( 'litecal_wp_salt_fingerprint', array() );
		if ( ! is_array( $salt_state ) ) {
			$salt_state = array();
		}
		$previous_fingerprint = sanitize_text_field( (string) ( $salt_state['hash'] ?? '' ) );
		$changed_at           = (int) ( $salt_state['changed_at'] ?? 0 );
		if ( $previous_fingerprint === '' ) {
			update_option( 'litecal_wp_salt_fingerprint', array( 'hash' => $salt_fingerprint, 'changed_at' => 0 ), false );
		} elseif ( ! hash_equals( $previous_fingerprint, $salt_fingerprint ) ) {
			$changed_at = time();
			update_option( 'litecal_wp_salt_fingerprint', array( 'hash' => $salt_fingerprint, 'changed_at' => $changed_at ), false );
		}
		if ( $changed_at > 0 && ( time() - $changed_at ) < WEEK_IN_SECONDS ) {
			$warnings[] = __( 'Las claves de sesión/salts de WordPress cambiaron recientemente. Esto puede invalidar cookies y nonces temporalmente; si ocurre repetidamente, revisa plugins de seguridad que roten salts o alteren cookies de sesión.', 'agenda-lite' );
		}

		$options  = array(
			get_option( 'aio_wp_security_configs', array() ),
			get_option( 'aiowps_options', array() ),
			get_option( 'aiowps_settings', array() ),
		);

		$find_truthy = null;
		$find_truthy = static function ( $value, $key ) use ( &$find_truthy ) {
			if ( is_object( $value ) ) {
				$value = get_object_vars( $value );
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $child_key => $child_value ) {
					if ( (string) $child_key === (string) $key && in_array( (string) $child_value, array( '1', 'true', 'on', 'yes' ), true ) ) {
						return true;
					}
					if ( is_array( $child_value ) || is_object( $child_value ) ) {
						if ( $find_truthy( $child_value, $key ) ) {
							return true;
						}
					}
				}
			}
			return false;
		};

		foreach ( $options as $option ) {
			if ( $find_truthy( $option, 'aiowps_enable_salt_postfix' ) ) {
				$warnings[] = __( 'AIOS tiene activo "salt postfix". Esta opción puede invalidar cookies y nonces de WordPress durante acciones internas como crear reservas. Recomendación: mantenerla desactivada si usas Agenda Lite.', 'agenda-lite' );
				break;
			}
		}

		return apply_filters( 'litecal_firewall_compatibility_warnings', $warnings );
	}

	public static function site_timezone_name() {
		$timezone = trim( (string) get_option( 'timezone_string' ) );
		if ( $timezone !== '' ) {
			return $timezone;
		}
		$fallback = trim( (string) wp_timezone_string() );
		if ( $fallback !== '' && strtoupper( $fallback ) !== 'UTC' ) {
			return $fallback;
		}
		return 'UTC';
	}

	public static function resolve_schedule_timezone_name( $timezone = '' ) {
		$site_timezone = self::site_timezone_name();
		if ( $site_timezone !== '' && strtoupper( $site_timezone ) !== 'UTC' ) {
			return $site_timezone;
		}
		$timezone = trim( (string) $timezone );
		if ( $timezone === '' ) {
			return 'UTC';
		}
		return $timezone;
	}

	public static function option( $key, $default = null ) {
		$options = get_option( 'litecal_settings', array() );
		return $options[ $key ] ?? $default;
	}

	public static function admin_url( $tab ) {
		return self::preserve_current_admin_host_url( admin_url( 'admin.php?page=litecal-' . $tab ) );
	}

	public static function admin_request_url( $path ) {
		$path = ltrim( (string) $path, '/' );
		return self::preserve_current_admin_host_url( admin_url( $path ) );
	}

	private static function preserve_current_admin_host_url( $url ) {
		if ( ! is_admin() ) {
			return $url;
		}

		$current_host = strtolower( trim( sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ) ) );
		if ( $current_host === '' ) {
			return $url;
		}

		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return $url;
		}

		$target_host = strtolower( (string) $parsed['host'] );
		if ( $current_host === $target_host ) {
			return $url;
		}

		$normalize_host = static function ( $host ) {
			return preg_replace( '/^www\./i', '', strtolower( (string) $host ) );
		};

		if ( $normalize_host( $current_host ) !== $normalize_host( $target_host ) ) {
			return $url;
		}

		$port     = isset( $parsed['port'] ) ? ':' . (int) $parsed['port'] : '';
		$path     = (string) ( $parsed['path'] ?? '' );
		$query    = isset( $parsed['query'] ) && $parsed['query'] !== '' ? '?' . (string) $parsed['query'] : '';
		$fragment = isset( $parsed['fragment'] ) && $parsed['fragment'] !== '' ? '#' . (string) $parsed['fragment'] : '';

		return (string) $parsed['scheme'] . '://' . $current_host . $port . $path . $query . $fragment;
	}

	public static function esc( $value ) {
		return esc_html( $value );
	}

	public static function avatar_url( $url, $size = 'thumbnail' ) {
		$url = esc_url_raw( (string) $url );
		if ( $url === '' ) {
			return '';
		}
		if ( ! function_exists( 'attachment_url_to_postid' ) || ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return $url;
		}
		$attachment_id = attachment_url_to_postid( $url );
		if ( $attachment_id <= 0 ) {
			return $url;
		}
		$sized = wp_get_attachment_image_url( $attachment_id, $size );
		return $sized ? esc_url_raw( $sized ) : $url;
	}

	public static function allowed_location_modes() {
		return array( 'presencial', 'google_meet', 'zoom' );
	}

	public static function service_location_modes( $event, $google_meet_allowed = true, $pro_enabled = null ) {
		$allowed_modes = self::allowed_location_modes();
		if ( ! is_object( $event ) ) {
			return array( 'presencial' );
		}
		$event_options = json_decode( (string) ( $event->options ?? '[]' ), true );
		if ( ! is_array( $event_options ) ) {
			$event_options = array();
		}
		$location_modes = isset( $event_options['location_modes'] ) && is_array( $event_options['location_modes'] )
			? $event_options['location_modes']
			: array( sanitize_key( (string) ( $event->location ?: 'presencial' ) ) );
		$location_modes = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_key', (array) $location_modes ),
					static function ( $mode ) use ( $allowed_modes ) {
						return in_array( $mode, $allowed_modes, true );
					}
				)
			)
		);
		if ( null === $pro_enabled ) {
			$pro_enabled = defined( 'LITECAL_PRO_PATH' );
		}
		if ( ! $pro_enabled ) {
			$location_modes = array_values(
				array_filter(
					$location_modes,
					static function ( $mode ) {
						return 'presencial' === $mode;
					}
				)
			);
		}
		if ( ! $google_meet_allowed ) {
			$location_modes = array_values(
				array_filter(
					$location_modes,
					static function ( $mode ) {
						return 'google_meet' !== $mode;
					}
				)
			);
		}
		$integrations = get_option( 'litecal_integrations', array() );
		$zoom_allowed = $pro_enabled
			&& ! empty( $integrations['zoom'] )
			&& ( ! function_exists( 'litecal_pro_feature_enabled' ) || litecal_pro_feature_enabled( 'video_zoom' ) );
		if ( ! $zoom_allowed ) {
			$location_modes = array_values(
				array_filter(
					$location_modes,
					static function ( $mode ) {
						return 'zoom' !== $mode;
					}
				)
			);
		}
		if ( empty( $location_modes ) ) {
			$location_modes = array( 'presencial' );
		}
		return $location_modes;
	}

	public static function resolve_schedule_context( $employee_item = null, $event = null ) {
		$schedules        = get_option( 'litecal_schedules', array() );
		$default_schedule = get_option( 'litecal_default_schedule', 'default' );
		$legacy_schedule  = '';
		if ( is_object( $event ) ) {
			$event_options = json_decode( (string) ( $event->options ?? '[]' ), true );
			if ( ! is_array( $event_options ) ) {
				$event_options = array();
			}
			$legacy_schedule = ! empty( $event->availability_override ) ? sanitize_text_field( (string) ( $event_options['schedule_id'] ?? '' ) ) : '';
		}

		$schedule_id = sanitize_text_field( (string) ( is_object( $employee_item ) ? ( $employee_item->schedule_id ?? '' ) : '' ) );
		if ( $schedule_id !== '' && isset( $schedules[ $schedule_id ] ) ) {
			$resolved_id = $schedule_id;
		} elseif ( $legacy_schedule !== '' && isset( $schedules[ $legacy_schedule ] ) ) {
			$resolved_id = $legacy_schedule;
		} elseif ( isset( $schedules[ $default_schedule ] ) ) {
			$resolved_id = $default_schedule;
		} else {
			$resolved_id = array_key_first( $schedules ) ?: $default_schedule;
		}

		$schedule       = is_array( $schedules[ $resolved_id ] ?? null ) ? $schedules[ $resolved_id ] : array();
		$days           = is_array( $schedule['days'] ?? null ) ? array_map( 'intval', array_keys( $schedule['days'] ) ) : array();
		$raw_modalities = is_array( $schedule['modalities'] ?? null ) ? $schedule['modalities'] : array();
		$modalities     = array();
		foreach ( $days as $day ) {
			$day = (int) $day;
			if ( $day < 1 || $day > 7 ) {
				continue;
			}
			$day_modality = sanitize_key( (string) ( $raw_modalities[ $day ] ?? '' ) );
			if ( ! in_array( $day_modality, array( 'presencial', 'virtual', 'mixto' ), true ) ) {
				$day_modality = 'presencial';
			}
			$modalities[ $day ] = $day_modality;
		}
		$timezone   = self::resolve_schedule_timezone_name( $schedule['timezone'] ?? '' );
		if ( $timezone === '' ) {
			$timezone = self::site_timezone_name();
		}

		return array(
			'schedule_id'         => $resolved_id,
			'schedule_days'       => $days,
			'schedule_modalities' => $modalities,
			'schedule_timezone'   => $timezone,
		);
	}

	public static function filter_location_modes_by_schedule( array $service_modes, $schedule_modalities, $schedule_days = array() ) {
		$allowed_modes = self::allowed_location_modes();
		$service_modes = array_values(
			array_filter(
				array_map( 'sanitize_key', $service_modes ),
				static function ( $mode ) use ( $allowed_modes ) {
					return in_array( $mode, $allowed_modes, true );
				}
			)
		);
		if ( empty( $service_modes ) ) {
			return array();
		}

		$schedule_modalities = is_array( $schedule_modalities ) ? $schedule_modalities : array();
		$schedule_days       = array_values(
			array_filter(
				array_map( 'intval', (array) $schedule_days ),
				static function ( $day ) {
					return $day >= 1 && $day <= 7;
				}
			)
		);
		if ( empty( $schedule_days ) ) {
			$schedule_days = array_values(
				array_filter(
					array_map( 'intval', array_keys( $schedule_modalities ) ),
					static function ( $day ) {
						return $day >= 1 && $day <= 7;
					}
				)
			);
		}

		$virtual_service_modes = array_values(
			array_filter(
				$service_modes,
				static function ( $mode ) {
					return 'presencial' !== $mode;
				}
			)
		);
		$matched_modes         = array();
		$has_explicit_modality = false;
		foreach ( $schedule_days as $day ) {
			$day_modality = sanitize_key( (string) ( $schedule_modalities[ $day ] ?? '' ) );
			if ( '' === $day_modality ) {
				continue;
			}
			$has_explicit_modality = true;
			if ( 'mixto' === $day_modality ) {
				$matched_modes = array_merge( $matched_modes, $service_modes );
				continue;
			}
			if ( 'virtual' === $day_modality ) {
				$matched_modes = array_merge( $matched_modes, $virtual_service_modes );
				continue;
			}
			if ( 'presencial' === $day_modality && in_array( 'presencial', $service_modes, true ) ) {
				$matched_modes[] = 'presencial';
			}
		}

		$matched_modes = array_values( array_unique( array_map( 'sanitize_key', $matched_modes ) ) );
		return $has_explicit_modality ? $matched_modes : $service_modes;
	}

	public static function effective_event_location_modes( $event, array $employees = array(), $google_meet_allowed = true, $pro_enabled = null ) {
		$service_modes = self::service_location_modes( $event, $google_meet_allowed, $pro_enabled );
		if ( empty( $employees ) ) {
			return $service_modes;
		}

		$effective_modes = array();
		foreach ( $employees as $employee_item ) {
			if ( ! is_object( $employee_item ) ) {
				continue;
			}
			$schedule_context = self::resolve_schedule_context( $employee_item, $event );
			$employee_modes   = self::filter_location_modes_by_schedule(
				$service_modes,
				$schedule_context['schedule_modalities'] ?? array(),
				$schedule_context['schedule_days'] ?? array()
			);
			if ( ! empty( $employee_modes ) ) {
				$effective_modes = array_values( array_unique( array_merge( $effective_modes, $employee_modes ) ) );
			}
		}

		return ! empty( $effective_modes ) ? $effective_modes : $service_modes;
	}
}
