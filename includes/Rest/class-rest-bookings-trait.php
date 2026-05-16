<?php
/**
 * Booking creation handler extracted from Rest.
 *
 * @package LiteCal
 */

namespace LiteCal\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.

use LiteCal\Core\Availability;
use LiteCal\Core\Bookings;
use LiteCal\Core\Clients;
use LiteCal\Core\Consent;
use LiteCal\Core\Employees;
use LiteCal\Core\Events;
use LiteCal\Core\Helpers;

trait RestBookingsTrait {
	public static function create_booking( $request ) {
		$payload = $request->get_json_params();
		if ( empty( $payload ) || ! is_array( $payload ) ) {
			$payload = $request->get_params();
		}
		return self::create_booking_from_payload( (array) $payload );
	}

	public static function create_booking_from_admin( array $payload = array() ) {
		return self::create_booking_from_payload(
			$payload,
			array(
				'admin_manual'                 => true,
				'skip_rate_limit'              => true,
				'skip_recaptcha'               => true,
				'skip_abuse_guard'             => true,
				'allow_payment'                => false,
				'allow_multiple_event_employees' => true,
			)
		);
	}

	private static function create_booking_from_payload( array $payload, array $context = array() ) {
		$context = wp_parse_args(
			$context,
			array(
				'admin_manual'                   => false,
				'skip_rate_limit'                => false,
				'skip_recaptcha'                 => false,
				'skip_abuse_guard'               => false,
				'allow_payment'                  => true,
				'allow_multiple_event_employees' => false,
			)
		);
		$event_id     = (int) ( $payload['event_id'] ?? 0 );
		if ( empty( $context['skip_rate_limit'] ) ) {
			$global_limit = self::rate_limit( 'create_booking_global', 15, 60 );
			if ( is_wp_error( $global_limit ) ) {
				return $global_limit;
			}
			$limit = self::rate_limit( "create_booking:{$event_id}", 5, 60 );
			if ( is_wp_error( $limit ) ) {
				return $limit;
			}
		}
		if ( empty( $context['skip_recaptcha'] ) ) {
			$recaptcha_token = sanitize_text_field( (string) ( $payload['recaptcha_token'] ?? '' ) );
			if ( ! self::verify_recaptcha( $recaptcha_token ) ) {
				return self::rest_error( 'recaptcha', 'Validación de seguridad fallida.', array( 'status' => 400 ) );
			}
			$security_validation = apply_filters( 'litecal_validate_booking_security', true, $payload, $context );
			if ( is_wp_error( $security_validation ) ) {
				return $security_validation;
			}
			if ( false === $security_validation ) {
				return self::rest_error( 'security_validation_failed', 'Validación de seguridad fallida.', array( 'status' => 400 ) );
			}
		}
		$employee_id = (int) ( $payload['employee_id'] ?? 0 );
		$start       = sanitize_text_field( $payload['start'] ?? '' );
		$end         = sanitize_text_field( $payload['end'] ?? '' );
		$manual_status = sanitize_key( (string) ( $payload['status'] ?? 'confirmed' ) );
		if ( ! in_array( $manual_status, array( 'confirmed', 'pending' ), true ) ) {
			$manual_status = 'confirmed';
		}
		$event       = Events::get( $event_id );
		if ( ! $event || empty( $start ) || empty( $end ) ) {
			return self::rest_error( 'invalid', 'Datos inválidos', array( 'status' => 400 ) );
		}
		$event_employees    = Events::employees( $event_id );
		$event_employee_ids = array_values(
			array_filter(
				array_map(
					static function ( $item ) {
						return (int) ( $item->id ?? 0 );
					},
					(array) $event_employees
				)
			)
		);
		if ( ! empty( $event_employee_ids ) && empty( $context['allow_multiple_event_employees'] ) ) {
			$event_employee_ids = array( (int) reset( $event_employee_ids ) );
		}
		if ( $employee_id <= 0 ) {
			if ( count( $event_employee_ids ) === 1 ) {
				$employee_id = (int) $event_employee_ids[0];
			} elseif ( count( $event_employee_ids ) > 1 ) {
				return self::rest_error( 'employee_required', 'Selecciona un profesional.', array( 'status' => 400 ) );
			}
		} elseif ( ! empty( $event_employee_ids ) && ! in_array( $employee_id, $event_employee_ids, true ) ) {
			return self::rest_error( 'invalid_employee', 'Profesional inválido para este servicio.', array( 'status' => 400 ) );
		}
		$slot_resource  = $employee_id > 0 ? ( 'employee:' . $employee_id ) : ( 'event:' . $event_id );
		$slot_start_raw = preg_replace( '/\s+/', ' ', (string) $start );
		$slot_end_raw   = preg_replace( '/\s+/', ' ', (string) $end );
		$slot_start     = trim( is_string( $slot_start_raw ) ? $slot_start_raw : (string) $start );
		$slot_end       = trim( is_string( $slot_end_raw ) ? $slot_end_raw : (string) $end );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}/', $slot_start, $slot_match_start ) ) {
			$slot_start = substr( (string) $slot_match_start[0], 0, 16 );
		}
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}/', $slot_end, $slot_match_end ) ) {
			$slot_end = substr( (string) $slot_match_end[0], 0, 16 );
		}
		if ( $slot_start === '' || $slot_end === '' ) {
			$slot_start = md5( (string) $start );
			$slot_end   = md5( (string) $end );
		}
		$slot_lock_date = preg_match( '/^\d{4}-\d{2}-\d{2}/', $slot_start, $slot_date_match ) ? (string) $slot_date_match[0] : $slot_start;
		$slot_lock_key  = 'booking_slot|' . $slot_resource . '|' . $slot_lock_date;
		if ( ! self::acquire_lock( $slot_lock_key, 20 ) ) {
			return self::rest_error( 'slot_locked', 'Este horario se está reservando. Intenta nuevamente.', array( 'status' => 409 ) );
		}
		try {

			$email = sanitize_email( $payload['email'] ?? '' );
			if ( empty( $email ) || ! filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
				return self::rest_error( 'invalid_email', 'Email inválido.', array( 'status' => 400 ) );
			}
			$client_phone_raw  = sanitize_text_field( (string) ( $payload['phone'] ?? '' ) );
			$client_device_id  = sanitize_text_field( (string) ( $payload['client_device_id'] ?? '' ) );
			$raw_modality      = sanitize_key( (string) ( $payload['modality'] ?? '' ) );
			$booking_modality  = in_array( $raw_modality, array( 'presencial', 'virtual' ), true ) ? $raw_modality : '';
			$client_ip         = self::client_ip();
			$client_user_agent = self::client_user_agent();
			$client_ip_prefix  = self::booking_abuse_ip_prefix( $client_ip );
			$client_ua_key     = self::booking_abuse_ua_key( $client_user_agent );
			$client_network    = ( $client_ip_prefix !== '' && $client_ua_key !== '' )
				? hash( 'sha256', 'ip:' . $client_ip_prefix . '|ua:' . $client_ua_key )
				: '';
			$abuse_signals     = self::booking_abuse_signals( $email, $client_phone_raw, $client_device_id, $client_ip_prefix, $client_user_agent );
			$consent_validation = Consent::validate_booking_payload(
				$payload,
				array(
					'admin_manual' => ! empty( $context['admin_manual'] ),
				)
			);
			if ( empty( $consent_validation['valid'] ) ) {
				return self::rest_error(
					'consent_required',
					(string) ( $consent_validation['message'] ?? __( 'Debes aceptar el consentimiento para continuar con tu reserva.', 'agenda-lite' ) ),
					array( 'status' => 400 )
				);
			}
				$first_name = sanitize_text_field( $payload['first_name'] ?? '' );
			$last_name  = sanitize_text_field( $payload['last_name'] ?? '' );
			$full_name  = trim( $first_name . ' ' . $last_name );
			if ( ! $full_name ) {
				$full_name = sanitize_text_field( $payload['name'] ?? '' );
			}
			$consent_evidence = Consent::build_booking_evidence(
				$payload,
				array(
					'admin_manual'   => ! empty( $context['admin_manual'] ),
					'source'         => ! empty( $context['admin_manual'] ) ? 'admin_manual' : 'booking_form',
					'ip_prefix'      => $client_ip_prefix,
					'user_agent_key' => $client_ua_key,
				)
			);
			$consent_accepted_at = ! empty( $consent_evidence['accepted_at'] ) ? sanitize_text_field( (string) $consent_evidence['accepted_at'] ) : null;
			$custom_fields         = array();
			$custom_fields_def_raw = json_decode( $event->custom_fields ?: '[]', true );
			if ( ! is_array( $custom_fields_def_raw ) ) {
				$custom_fields_def_raw = array();
			}
			$custom_fields_def    = array();
			$custom_fields_schema = array();
			foreach ( $custom_fields_def_raw as $field_def ) {
				if ( ! is_array( $field_def ) ) {
					continue;
				}
				$enabled = ! isset( $field_def['enabled'] ) || ! empty( $field_def['enabled'] );
				if ( ! $enabled ) {
					continue;
				}
				$field_key = sanitize_key( (string) ( $field_def['key'] ?? '' ) );
				if ( $field_key === '' ) {
					continue;
				}
				$field_type = sanitize_key( (string) ( $field_def['type'] ?? 'short_text' ) );
				if ( $field_type === '' ) {
					$field_type = 'short_text';
				}
				if ( ! array_key_exists( $field_type, \LiteCal\Admin\Admin::custom_field_type_labels() ) ) {
					$field_type = 'short_text';
				}
				$normalized_field_def                        = $field_def;
				$normalized_field_def['key']                 = $field_key;
				$normalized_field_def['type']                = $field_type;
				$normalized_field_def['label']               = sanitize_text_field( (string) ( $field_def['label'] ?? $field_key ) );
				$normalized_field_def['required']            = self::custom_field_is_structural( $field_type ) ? false : ! empty( $field_def['required'] );
				$normalized_field_def['conditional_enabled'] = ! empty( $field_def['conditional_enabled'] );
				if ( ! empty( $normalized_field_def['conditional_enabled'] ) ) {
					$cond_source = sanitize_key( (string) ( $field_def['conditional_source_key'] ?? '' ) );
					$cond_value  = sanitize_text_field( (string) ( $field_def['conditional_value'] ?? '' ) );
					$cond_op     = sanitize_key( (string) ( $field_def['conditional_operator'] ?? 'eq' ) );
					if ( ! in_array( $cond_op, array( 'eq', 'contains' ), true ) ) {
						$cond_op = 'eq';
					}
					$cond_action = sanitize_key( (string) ( $field_def['conditional_action'] ?? 'show' ) );
					if ( ! in_array( $cond_action, array( 'show', 'hide', 'required' ), true ) ) {
						$cond_action = 'show';
					}
					if ( $cond_source !== '' && $cond_value !== '' ) {
						$normalized_field_def['conditional_source_key'] = $cond_source;
						$normalized_field_def['conditional_value']      = $cond_value;
						$normalized_field_def['conditional_operator']   = $cond_op;
						$normalized_field_def['conditional_action']     = $cond_action;
					} else {
						$normalized_field_def['conditional_enabled'] = false;
					}
				}
				if ( ! empty( $field_def['options'] ) && is_array( $field_def['options'] ) ) {
					$normalized_field_def['options'] = array_values(
						array_filter(
							array_map(
								static function ( $option_value ) {
									return sanitize_text_field( (string) $option_value );
								},
								(array) $field_def['options']
							),
							static function ( $option_value ) {
								return $option_value !== '';
							}
						)
					);
				} else {
					$normalized_field_def['options'] = array();
				}
				if ( $field_type === 'number' ) {
					$has_min = isset( $field_def['min_value'] ) && $field_def['min_value'] !== '';
					$has_max = isset( $field_def['max_value'] ) && $field_def['max_value'] !== '';
					if ( $has_min ) {
						$normalized_field_def['min_value'] = (float) $field_def['min_value'];
					}
					if ( $has_max ) {
						$normalized_field_def['max_value'] = (float) $field_def['max_value'];
					}
					if ( $has_min && $has_max && (float) $normalized_field_def['min_value'] > (float) $normalized_field_def['max_value'] ) {
						$tmp                               = $normalized_field_def['min_value'];
						$normalized_field_def['min_value'] = $normalized_field_def['max_value'];
						$normalized_field_def['max_value'] = $tmp;
					}
					$normalized_field_def['validation_message'] = sanitize_text_field( (string) ( $field_def['validation_message'] ?? '' ) );
				}
				$custom_fields_def[] = $normalized_field_def;
				if ( ! self::custom_field_is_structural( $field_type ) ) {
					$custom_fields_schema[ $field_key ] = $normalized_field_def;
				}
			}
			if ( ! empty( $payload['custom_fields'] ) && is_string( $payload['custom_fields'] ) ) {
				$decoded = json_decode( $payload['custom_fields'], true );
				if ( is_array( $decoded ) ) {
					$payload['custom_fields'] = $decoded;
				}
			}
			$custom_fields_input = array();
			if ( ! empty( $payload['custom_fields'] ) && is_array( $payload['custom_fields'] ) ) {
				foreach ( $payload['custom_fields'] as $key => $value ) {
					$field_key = sanitize_key( (string) $key );
					if ( $field_key === '' || ! array_key_exists( $field_key, $custom_fields_schema ) ) {
						continue;
					}
					if ( is_array( $value ) ) {
						$custom_fields_input[ $field_key ] = array_values(
							array_filter(
								array_map(
									static function ( $item ) {
										return sanitize_text_field( (string) $item );
									},
									$value
								),
								static function ( $item ) {
									return $item !== '';
								}
							)
						);
					} else {
						$custom_fields_input[ $field_key ] = sanitize_text_field( (string) $value );
					}
				}
			}
			$custom_field_context = array(
				'first_name' => $first_name,
				'last_name'  => $last_name,
				'email'      => $email,
				'phone'      => $client_phone_raw,
			);
			foreach ( $custom_fields_input as $context_key => $context_value ) {
				$custom_field_context[ $context_key ] = $context_value;
			}
			$custom_field_runtime = array();
			foreach ( $custom_fields_schema as $field_key => $field_def ) {
				$field_label                        = sanitize_text_field( (string) ( $field_def['label'] ?? $field_key ) );
				$field_type                         = sanitize_key( (string) ( $field_def['type'] ?? 'short_text' ) );
				$state                              = self::custom_field_condition_state( $field_def, $custom_field_context );
				$visible                            = ! empty( $state['visible'] );
				$required                           = ! empty( $state['required'] );
				$custom_field_runtime[ $field_key ] = array(
					'visible'  => $visible,
					'required' => $required,
					'type'     => $field_type,
				);
				if ( ! $visible ) {
					continue;
				}
				$raw_value = $custom_fields_input[ $field_key ] ?? null;
				$value     = null;
				if ( in_array( $field_type, array( 'multiselect', 'checkbox_group' ), true ) ) {
					$value   = is_array( $raw_value ) ? $raw_value : array();
					$options = array_values( array_map( 'sanitize_text_field', (array) ( $field_def['options'] ?? array() ) ) );
					if ( ! empty( $options ) ) {
						$value = array_values(
							array_filter(
								$value,
								static function ( $item ) use ( $options ) {
									return in_array( $item, $options, true );
								}
							)
						);
					}
				} elseif ( $field_type === 'checkbox' ) {
					if ( is_array( $raw_value ) ) {
						$value = empty( $raw_value ) ? '' : 'true';
					} else {
						$normalized_bool = strtolower( trim( (string) $raw_value ) );
						$value           = in_array( $normalized_bool, array( '1', 'true', 'yes', 'on' ), true ) ? 'true' : '';
					}
				} elseif ( in_array( $field_type, array( 'radio_group', 'select' ), true ) ) {
					$value   = is_array( $raw_value ) ? sanitize_text_field( (string) ( $raw_value[0] ?? '' ) ) : sanitize_text_field( (string) $raw_value );
					$options = array_values( array_map( 'sanitize_text_field', (array) ( $field_def['options'] ?? array() ) ) );
					if ( ! empty( $options ) && ! in_array( $value, $options, true ) ) {
						$value = '';
					}
				} elseif ( $field_type === 'number' ) {
					$number_raw = is_array( $raw_value ) ? (string) ( $raw_value[0] ?? '' ) : (string) $raw_value;
					$number_raw = trim( $number_raw );
					if ( $number_raw === '' ) {
						$value = '';
					} elseif ( ! is_numeric( $number_raw ) ) {
						return self::rest_error( 'invalid_custom_field', sprintf( 'El campo "%s" debe ser numérico.', $field_label ), array( 'status' => 400 ) );
					} else {
						$number_value = (float) $number_raw;
						if ( isset( $field_def['min_value'] ) && $field_def['min_value'] !== '' && $number_value < (float) $field_def['min_value'] ) {
							$message = sanitize_text_field( (string) ( $field_def['validation_message'] ?? '' ) );
							if ( $message === '' ) {
								$message = sprintf( 'El campo "%s" está fuera del rango permitido.', $field_label );
							}
							return self::rest_error( 'invalid_custom_field', $message, array( 'status' => 400 ) );
						}
						if ( isset( $field_def['max_value'] ) && $field_def['max_value'] !== '' && $number_value > (float) $field_def['max_value'] ) {
							$message = sanitize_text_field( (string) ( $field_def['validation_message'] ?? '' ) );
							if ( $message === '' ) {
								$message = sprintf( 'El campo "%s" está fuera del rango permitido.', $field_label );
							}
							return self::rest_error( 'invalid_custom_field', $message, array( 'status' => 400 ) );
						}
						$value = ( abs( $number_value - (int) $number_value ) < 0.000001 ) ? (string) (int) $number_value : (string) $number_value;
					}
				} else {
					$value = is_array( $raw_value ) ? sanitize_text_field( (string) ( $raw_value[0] ?? '' ) ) : sanitize_text_field( (string) $raw_value );
				}
				$is_empty = false;
				if ( is_array( $value ) ) {
					$is_empty = empty( $value );
				} else {
					$is_empty = trim( (string) $value ) === '';
				}
				if ( $required && $is_empty ) {
					return self::rest_error( 'invalid_custom_field', sprintf( 'Completa el campo "%s".', $field_label ), array( 'status' => 400 ) );
				}
				if ( ! $is_empty ) {
					$custom_fields[ $field_key ] = $value;
				}
			}
			$client_id = Clients::resolve_or_create_from_booking(
				array(
					'name'              => $full_name,
					'first_name'        => $first_name,
					'last_name'         => $last_name,
					'email'             => $email,
					'phone'             => $client_phone_raw,
					'custom_fields'     => $custom_fields,
					'custom_field_defs' => $custom_fields_def,
					'last_booking_at'   => $start,
				)
			);
			$settings      = get_option( 'litecal_settings', array() );
			$currency      = $event->currency ?: ( $settings['currency'] ?? 'CLP' );
			$event_options = json_decode( $event->options ?: '[]', true );
			if ( ! is_array( $event_options ) ) {
				$event_options = array();
			}
			$raw_location_modes = isset( $event_options['location_modes'] ) && is_array( $event_options['location_modes'] )
				? $event_options['location_modes']
				: array( sanitize_key( (string) ( $event->location ?? 'presencial' ) ) );
			$slot_modality_context  = sanitize_key( (string) ( $payload['slot_modality'] ?? '' ) );
			$allowed_location_modes = array( 'presencial', 'google_meet', 'zoom' );
			$location_modes         = array_values(
				array_filter(
					array_map( 'sanitize_key', (array) $raw_location_modes ),
					static function ( $mode_key ) use ( $allowed_location_modes ) {
						return in_array( $mode_key, $allowed_location_modes, true );
					}
				)
			);
			$integrations           = get_option( 'litecal_integrations', array() );
			$google_meet_allowed    = (bool) apply_filters( 'litecal_google_meet_location_available', false, $event );
			$zoom_allowed           = defined( 'LITECAL_PRO_PATH' )
				&& ! empty( $integrations['zoom'] )
				&& ( ! function_exists( 'litecal_pro_feature_enabled' ) || litecal_pro_feature_enabled( 'video_zoom' ) );
			$location_modes         = array_values(
				array_filter(
					$location_modes,
					static function ( $mode_key ) use ( $google_meet_allowed, $zoom_allowed ) {
						if ( 'google_meet' === $mode_key ) {
							return $google_meet_allowed;
						}
						if ( 'zoom' === $mode_key ) {
							return $zoom_allowed;
						}
						return true;
					}
				)
			);
			if ( empty( $location_modes ) ) {
				$location_modes = array( 'presencial' );
			}
			$virtual_location_modes = array_values(
				array_filter(
					$location_modes,
					static function ( $mode_key ) {
						return in_array( $mode_key, array( 'google_meet', 'zoom' ), true );
					}
				)
			);
			$event_location_key = sanitize_key( (string) ( $event->location ?? '' ) );
			if ( $event_location_key === '' ) {
				$event_location_key = $location_modes[0];
			}
			$has_valid_raw_location     = in_array( $raw_modality, $allowed_location_modes, true ) && in_array( $raw_modality, $location_modes, true );
			$has_valid_default_location = in_array( $event_location_key, $allowed_location_modes, true ) && in_array( $event_location_key, $location_modes, true );
			if ( 'mixto' === $slot_modality_context && ! $has_valid_raw_location && ! $has_valid_default_location ) {
				return self::rest_error( 'modality_required', 'Debes seleccionar cómo prefieres tu cita.', array( 'status' => 400 ) );
			}
			if ( 'virtual' === $slot_modality_context && count( $virtual_location_modes ) > 1 && ! ( in_array( $raw_modality, $allowed_location_modes, true ) && in_array( $raw_modality, $virtual_location_modes, true ) ) && ! in_array( $event_location_key, $virtual_location_modes, true ) ) {
				return self::rest_error( 'modality_required', 'Debes seleccionar cómo prefieres tu cita.', array( 'status' => 400 ) );
			}
			$selected_location_mode = '';
			if ( in_array( $raw_modality, $allowed_location_modes, true ) && in_array( $raw_modality, $location_modes, true ) ) {
				$selected_location_mode = $raw_modality;
			} elseif ( $booking_modality === 'presencial' && in_array( 'presencial', $location_modes, true ) ) {
				$selected_location_mode = 'presencial';
			} elseif ( $booking_modality === 'virtual' ) {
				if ( in_array( $event_location_key, $virtual_location_modes, true ) ) {
					$selected_location_mode = $event_location_key;
				} elseif ( count( $virtual_location_modes ) === 1 ) {
					$selected_location_mode = $virtual_location_modes[0];
				} elseif ( ! empty( $virtual_location_modes[0] ) ) {
					$selected_location_mode = $virtual_location_modes[0];
				}
			}
			if ( $selected_location_mode === '' ) {
				$selected_location_mode = $event_location_key;
			}
			if ( ! in_array( $selected_location_mode, $allowed_location_modes, true ) ) {
				$selected_location_mode = $location_modes[0];
			}
			$booking_modality = 'presencial' === $selected_location_mode ? 'presencial' : ( in_array( $selected_location_mode, $virtual_location_modes, true ) ? 'virtual' : $booking_modality );
			$notice_hours               = max( 0, (int) ( $event_options['notice_hours'] ?? 0 ) );
			$base_price                 = max( 0, (float) $event->price );
			$base_duration_minutes      = max( 1, (int) ( $event->duration ?? 0 ) );
			$effective_duration_minutes = $base_duration_minutes;

			$tz       = Availability::resolve_timezone( $event, $employee_id );
			$start_dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $start, $tz );
			if ( ! $start_dt ) {
				$start_dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $start, $tz );
			}
			$end_dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $end, $tz );
			if ( ! $end_dt ) {
				$end_dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $end, $tz );
			}
			if ( ! $start_dt || ! $end_dt ) {
				return self::rest_error( 'invalid_datetime', 'Fecha u hora inválida.', array( 'status' => 400 ) );
			}
			$start_ts = $start_dt->getTimestamp();
			$end_ts   = $start_ts + ( max( 1, $effective_duration_minutes ) * 60 );
			$end      = wp_date( 'Y-m-d H:i:s', $end_ts, $tz );
			if ( $notice_hours > 0 ) {
				$now_ts = ( new \DateTimeImmutable( 'now', $tz ) )->getTimestamp();
				$min_ts = $now_ts + ( $notice_hours * 3600 );
				if ( $start_ts < $min_ts ) {
					return self::rest_error( 'notice', 'La reserva requiere mayor anticipación.', array( 'status' => 400 ) );
				}
			}
			$start_date = wp_date( 'Y-m-d', $start_ts, $tz );
			$start_hm   = wp_date( 'H:i', $start_ts, $tz );
			$end_hm     = wp_date( 'H:i', $end_ts, $tz );

			// Server-side slot validation to prevent bypassing buffer/notice/availability rules.
			$matched_slot = self::available_slot_for_duration(
				$event,
				$employee_id,
				$start_date,
				$start_hm,
				$effective_duration_minutes
			);
			if ( ! $matched_slot ) {
				self::log_create_slot_unavailable(
					'availability_recheck',
					$event,
					$event_id,
					$employee_id,
					$start_date,
					$start_hm,
					$effective_duration_minutes
				);
				return self::rest_error( 'slot_unavailable', 'El horario seleccionado ya no está disponible.', array( 'status' => 409 ) );
			}
			$matched_end_hm = self::sanitize_hm( $matched_slot['end'] ?? '' );
			if ( '' !== $matched_end_hm ) {
				$end_hm     = $matched_end_hm;
				$end_string = $start_date . ' ' . $matched_end_hm . ':00';
				$end_dt     = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $end_string, $tz );
				if ( $end_dt ) {
					if ( $end_dt->getTimestamp() <= $start_ts ) {
						$end_dt = $end_dt->modify( '+1 day' );
					}
					$end_ts = $end_dt->getTimestamp();
					$end    = $end_dt->format( 'Y-m-d H:i:s' );
				}
			}

			if ( Bookings::has_reschedule_overlap( $employee_id, $event_id, $start, $end ) ) {
				self::log_create_slot_unavailable(
					'overlap_recheck',
					$event,
					$event_id,
					$employee_id,
					$start_date,
					$start_hm,
					$effective_duration_minutes
				);
				return self::rest_error( 'slot_unavailable', 'El horario seleccionado ya no está disponible.', array( 'status' => 409 ) );
			}

			$price_mode           = $event_options['price_mode'] ?? 'total';
			$partial_percent      = (int) ( $event_options['partial_percent'] ?? 30 );
			$partial_fixed_amount = (float) ( $event_options['partial_fixed_amount'] ?? 0 );
			$price_regular        = $event_options['price_regular'] ?? ( $event->price ?? 0 );
			$price_sale           = $event_options['price_sale'] ?? '';
			if ( ! in_array( $partial_percent, array( 10, 20, 30, 40, 50, 60, 70, 80, 90 ), true ) ) {
				$partial_percent = 30;
			}

			$service_base_total = round( $base_price, 2 );
			$tax_settings       = \LiteCal\Admin\Admin::tax_settings( $settings );
			$tax_totals         = \LiteCal\Admin\Admin::calculate_tax_totals( $service_base_total, $tax_settings );
			$service_subtotal   = (float) ( $tax_totals['subtotal'] ?? $service_base_total );
			$tax_amount         = (float) ( $tax_totals['tax_amount'] ?? 0 );
			$service_total      = (float) ( $tax_totals['total'] ?? $service_base_total );

			$charge_amount = $service_total;
			if ( $price_mode === 'partial_percent' ) {
				$charge_amount = round( $service_total * ( $partial_percent / 100 ), 2 );
			}
			if ( $price_mode === 'partial_fixed' && $partial_fixed_amount > 0 ) {
				$partial_base_total = round( $partial_fixed_amount, 2 );
				$partial_tax_totals = \LiteCal\Admin\Admin::calculate_tax_totals( $partial_base_total, $tax_settings );
				$partial_total      = (float) ( $partial_tax_totals['total'] ?? $partial_base_total );
				$charge_amount      = min( $service_total, round( $partial_total, 2 ) );
			}
			if ( $price_mode === 'free' ) {
				$charge_amount = 0;
			}
			$charge_amount    = max( 0, (float) $charge_amount );
			$requires_payment = ! empty( $context['allow_payment'] ) && ! empty( $event->require_payment ) && $price_mode !== 'onsite' && (float) $charge_amount > 0;
				if ( empty( $context['skip_abuse_guard'] ) ) {
					$abuse_guard = self::enforce_booking_abuse_guard(
						$event,
					$email,
					$client_phone_raw,
					$client_device_id,
					$client_ip,
					$client_user_agent,
					$price_mode,
					(float) $charge_amount,
					$payload['abuse_code'] ?? ''
				);
				if ( is_wp_error( $abuse_guard ) ) {
						return $abuse_guard;
					}
				}

				$payment_url        = '';
				$payment_provider   = '';
				$payment_reference  = '';
				$payment_currency   = strtoupper( (string) $currency );
				$amount             = (float) $charge_amount;
				$requested_provider = '';
				$payment            = array();
				$is_manual_transfer = false;
				$transfer_details   = array();
				$provider_key       = '';
				$provider_currency  = strtoupper( (string) $currency );
				$provider_amount    = (float) $charge_amount;
				if ( ! empty( $context['allow_payment'] ) && $requires_payment ) {
					$integrations       = get_option( 'litecal_integrations', array() );
					$requested_provider = sanitize_text_field( $payload['payment_provider'] ?? '' );
					$available_methods  = \LiteCal\Admin\Admin::payment_methods_for_event( $currency, $event_options, $charge_amount );
					$available_map      = array();
					foreach ( $available_methods as $method ) {
						if ( empty( $method['key'] ) ) {
							continue;
						}
						$available_map[ $method['key'] ] = $method;
					}
					if ( $requested_provider !== '' && isset( $available_map[ $requested_provider ] ) ) {
						$provider_key = $requested_provider;
					} elseif ( ! empty( $available_methods ) ) {
						$provider_key = (string) ( $available_methods[0]['key'] ?? '' );
					}
					if ( $provider_key === '' || empty( $available_map[ $provider_key ] ) ) {
						return self::rest_error( 'payment_error', 'No hay medios de pago disponibles para esta moneda.', array( 'status' => 400 ) );
					}
					if ( $provider_key !== 'transfer' && ! self::provider_feature_enabled( $provider_key ) ) {
						return self::rest_error( 'payment_error', 'Medio de pago no disponible.', array( 'status' => 400 ) );
					}
					$provider_currency = strtoupper( (string) ( $available_map[ $provider_key ]['charge_currency'] ?? $currency ) );
					$provider_amount   = (float) ( $available_map[ $provider_key ]['charge_amount'] ?? \LiteCal\Admin\Admin::convert_from_global_for_provider( $charge_amount, $currency, $provider_key ) );
					if ( $provider_amount <= 0 ) {
						return self::rest_error( 'payment_error', 'No se pudo calcular el monto para el medio de pago seleccionado.', array( 'status' => 400 ) );
					}

					if ( $provider_key === 'transfer' ) {
						$is_manual_transfer = true;
						$amount             = $provider_amount;
						$payment_provider   = 'transfer';
						$payment_currency   = $provider_currency;
						$payment_reference  = strtoupper( 'TR-' . wp_generate_password( 10, false, false ) );
						$transfer_details   = self::transfer_details_from_options( $integrations, $provider_currency );
					}
				}

				$employee = $employee_id ? Employees::get( $employee_id ) : null;
				$snapshot = array(
				'event'             => array(
					'id'                            => (int) $event->id,
					'title'                         => $event->title ?? '',
					'slug'                          => $event->slug ?? '',
					'description'                   => wp_strip_all_tags( $event->description ?? '' ),
					'price'                         => $base_price,
					'service_subtotal'              => $service_subtotal,
					'tax_amount'                    => $tax_amount,
					'service_total'                 => $service_total,
					'currency'                      => $currency,
					'price_mode'                    => $price_mode,
					'price_regular'                 => $price_regular,
					'price_sale'                    => $price_sale,
					'partial_percent'               => $partial_percent,
					'partial_fixed_amount'          => $partial_fixed_amount,
					'location'                      => $selected_location_mode,
					'location_details'              => $event->location_details ?? '',
					'location_modes'                => $location_modes,
					'duration'                      => (int) $event->duration,
					'gap_between_bookings'          => Availability::resolve_gap_minutes( $event, $event_options ),
					'buffer_before'                 => 0,
					'buffer_after'                  => 0,
					'timezone'                      => \LiteCal\Core\Helpers::site_timezone_name(),
					'base_field_labels'             => \LiteCal\Admin\Admin::event_base_field_labels( $event_options ),
					'base_fields_insert_index'      => isset( $event_options['base_fields_insert_index'] ) ? (int) $event_options['base_fields_insert_index'] : -1,
					'base_fields_insert_before_key' => sanitize_key( (string) ( $event_options['base_fields_insert_before_key'] ?? '' ) ),
					'tax'                           => array(
						'enabled'        => ! empty( $tax_settings['enabled'] ) ? 1 : 0,
						'label'          => sanitize_text_field( (string) ( $tax_settings['label'] ?? '' ) ),
						'rate'           => (float) ( $tax_settings['rate'] ?? 0 ),
						'prices_include' => ! empty( $tax_settings['prices_include'] ) ? 1 : 0,
						'show_breakdown' => ! empty( $tax_settings['show_breakdown'] ) ? 1 : 0,
					),
				),
				'employee'          => $employee ? array(
					'id'         => (int) $employee->id,
					'name'       => $employee->name,
					'email'      => $employee->email,
					'title'      => $employee->title ?? '',
					'avatar_url' => Helpers::avatar_url( (string) ( $employee->avatar_url ?? '' ), 'thumbnail' ),
				) : null,
				'custom_fields_def' => $custom_fields_def,
					'booking'           => array(
						'start'       => $start,
						'end'         => $end,
						'first_name'  => $first_name,
						'last_name'   => $last_name,
						'email'       => $email,
						'phone'       => $client_phone_raw,
						'client_id'   => (int) $client_id,
						'device_id'   => $client_device_id,
						'ip_prefix'   => $client_ip_prefix,
						'ua_key'      => $client_ua_key,
						'network_key' => $client_network,
						'modality'    => $booking_modality,
						'location_mode' => $selected_location_mode,
						'consent'     => array(
							'enabled'     => ! empty( $consent_evidence['enabled'] ) ? 1 : 0,
							'required'    => ! empty( $consent_evidence['required'] ) ? 1 : 0,
							'accepted'    => ! empty( $consent_evidence['accepted'] ) ? 1 : 0,
							'accepted_at' => $consent_accepted_at,
							'version'     => sanitize_text_field( (string) ( $consent_evidence['consent_version'] ?? '' ) ),
						),
						'created_at'  => current_time( 'mysql' ),
					),
					);
				if ( $transfer_details ) {
					$snapshot['transfer'] = $transfer_details;
				}

				$final_status = ! empty( $context['admin_manual'] ) ? $manual_status : ( $requires_payment ? 'pending' : 'confirmed' );
					$booking_id    = Bookings::create(
					array(
						'event_id'          => $event_id,
						'employee_id'       => $employee_id ?: null,
						'client_id'         => $client_id > 0 ? $client_id : null,
						'start_datetime'    => $start,
						'end_datetime'      => $end,
						'name'              => $full_name,
						'email'             => $email,
						'phone'             => $client_phone_raw,
						'company'           => sanitize_text_field( $payload['company'] ?? '' ),
						'message'           => sanitize_textarea_field( $payload['message'] ?? '' ),
						'custom_fields'     => wp_json_encode( $custom_fields ),
						'consent_meta'      => wp_json_encode( $consent_evidence ),
						'consent_accepted_at' => $consent_accepted_at,
						'status'            => $final_status,
						'payment_status'    => 'unpaid',
					'payment_provider'  => null,
					'payment_reference' => null,
					'payment_amount'    => $requires_payment ? $charge_amount : 0,
					'payment_currency'  => $currency,
					'abuse_email_key'   => $abuse_signals['email'] ?? null,
					'abuse_phone_key'   => $abuse_signals['phone'] ?? null,
					'abuse_device_key'  => $abuse_signals['device'] ?? null,
					'abuse_ip_prefix'   => $abuse_signals['ip_prefix'] ?? null,
					'abuse_network_key' => $abuse_signals['network'] ?? null,
					'abuse_subject_key' => $abuse_signals['subject'] ?? null,
					'snapshot'          => wp_json_encode( $snapshot ),
				)
				);
				$booking_token = self::booking_access_token( $booking_id );

				if ( ! empty( $context['allow_payment'] ) && $requires_payment && $provider_key === 'transfer' ) {
						$payment_url          = add_query_arg(
							array(
								'agendalite_payment' => 'transfer',
							'booking_id'         => $booking_id,
							'booking_token'      => $booking_token,
							),
							home_url( '/' . trim( $event->slug, '/' ) )
						);
						global $wpdb;
						$table = $wpdb->prefix . 'litecal_bookings';
						$wpdb->update(
						$table,
						array(
							'snapshot' => Bookings::prepare_secret_field_for_storage(
								'snapshot',
								wp_json_encode( $snapshot ),
								array(
									'operation'  => 'booking_transfer_snapshot',
									'booking_id' => $booking_id,
								)
							),
						),
						array( 'id' => $booking_id )
					);
					Bookings::update_payment(
						$booking_id,
						array(
							'payment_status'    => 'pending',
							'payment_provider'  => 'transfer',
							'payment_reference' => $payment_reference,
							'payment_currency'  => $provider_currency,
							'payment_amount'    => $amount,
								'payment_error'     => '',
							)
						);
				}

				if ( ! empty( $context['allow_payment'] ) && $price_mode === 'onsite' && (float) $service_total > 0 ) {
				$amount           = (float) $service_total;
				$payment_provider = 'onsite';
				Bookings::update_payment(
					$booking_id,
					array(
						'payment_status'    => 'unpaid',
						'payment_provider'  => 'onsite',
						'payment_reference' => null,
						'payment_currency'  => $currency,
						'payment_amount'    => $amount,
						'payment_error'     => '',
					)
				);
			}

			$snapshot['event']['payment_currency'] = strtoupper( (string) ( $payment_currency ?: $currency ) );

			$payload['status']             = $final_status;
			$payload['payment_status']     = $requires_payment ? ( $payment_url ? 'pending' : 'unpaid' ) : 'unpaid';
			$payload['payment_provider']   = $requires_payment ? ( $payment_provider ?: $requested_provider ) : ( ! empty( $context['allow_payment'] ) && $price_mode === 'onsite' && (float) $service_total > 0 ? 'onsite' : '' );
			$payload['payment_amount']     = $requires_payment ? (float) $amount : ( ! empty( $context['allow_payment'] ) && $price_mode === 'onsite' && (float) $service_total > 0 ? (float) $service_total : 0.0 );
			$payload['payment_currency']   = $payment_currency;
			$payload['payment_reference']  = $requires_payment ? ( $payment_reference ?: '' ) : '';
			$payload['service_subtotal']   = (float) $service_subtotal;
			$payload['tax_amount']         = (float) $tax_amount;
			$payload['tax_label']          = sanitize_text_field( (string) ( $tax_settings['label'] ?? '' ) );
			$payload['tax_rate']           = (float) ( $tax_settings['rate'] ?? 0 );
			$payload['tax_enabled']        = ! empty( $tax_settings['enabled'] ) ? 1 : 0;
			$payload['tax_prices_include'] = ! empty( $tax_settings['prices_include'] ) ? 1 : 0;
			$payload['tax_show_breakdown'] = ! empty( $tax_settings['show_breakdown'] ) ? 1 : 0;
			$payload['service_total']      = (float) $service_total;
			if ( $employee ) {
				$payload['employee'] = array(
					'id'    => (int) $employee->id,
					'name'  => $employee->name,
					'email' => $employee->email,
				);
			}
			$payload['event_title'] = $snapshot['event']['title'] ?? ( $event->title ?? '' );
			$created_booking        = Bookings::get( $booking_id );
			if ( $created_booking ) {
				Bookings::remember_customer_from_booking( $created_booking );
			}
				if ( $requires_payment ) {
					if ( $is_manual_transfer ) {
						try {
							self::notify_booking_status( $booking_id, 'pending', true );
						} catch ( \Throwable $e ) {
							self::debug_log(
								'notify_booking_status_exception',
								array(
									'booking_id' => (string) $booking_id,
									'status'     => 'pending',
									'error'      => (string) $e->getMessage(),
								)
							);
						}
					}
				} else {
					try {
						self::notify_booking_status( $booking_id, $final_status, true );
					} catch ( \Throwable $e ) {
						self::debug_log(
							'notify_booking_status_exception',
							array(
								'booking_id' => (string) $booking_id,
								'status'     => (string) $final_status,
								'error'      => (string) $e->getMessage(),
							)
						);
					}
				}
			try {
				\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking(
					$booking_id,
					$requires_payment ? 'pending' : $final_status
				);
			} catch ( \Throwable $e ) {
				self::debug_log(
					'create_booking_sync_exception',
					array(
						'booking_id' => (string) $booking_id,
						'status'     => $requires_payment ? 'pending' : (string) $final_status,
						'error'      => (string) $e->getMessage(),
					)
				);
			}
			return self::rest_response(
				'booking_created',
				'Reserva creada correctamente.',
				$requires_payment ? 'pending' : $final_status,
				array(
					'booking_id'                 => $booking_id,
					'booking_token'              => $booking_token,
					'status'                     => $requires_payment ? 'pending' : $final_status,
					'payment_url'                => $payment_url,
					'payment_required'           => $requires_payment,
					'payment_error'              => ( ! empty( $payment['error'] ) ? sanitize_text_field( $payment['error'] ) : '' ),
					'payment_provider'           => $requires_payment ? ( $payment_provider ?: $requested_provider ) : '',
					'payment_reference'          => $requires_payment ? ( $payment_reference ?: '' ) : '',
					'payment_amount'             => $requires_payment ? (float) $amount : 0.0,
					'payment_currency'           => $payment_currency,
						'payment_expiration_minutes' => $is_manual_transfer ? 0 : 30,
					'transfer'                   => $is_manual_transfer ? ( $snapshot['transfer'] ?? array() ) : array(),
				)
			);
		} finally {
			self::release_lock( $slot_lock_key );
		}
	}

	private static function log_create_slot_unavailable( $reason, $event, $event_id, $employee_id, $date, $start_hm, $duration_minutes ) {
		$nearby_slots = array();
		$open_slots   = array();
		$day_bookings = array();

		try {
			$public_step = max( 1, (int) ( $event->duration ?? $duration_minutes ) );
			$slots       = Availability::get_slots( self::event_with_duration( $event, $duration_minutes ), (int) $employee_id, (string) $date, 0, $public_step );
			foreach ( (array) $slots as $slot ) {
				$slot_start  = self::sanitize_hm( $slot['start'] ?? '' );
				$slot_status = sanitize_key( (string) ( $slot['status'] ?? '' ) );
				if ( '' === $slot_start ) {
					continue;
				}
				if ( count( $nearby_slots ) < 24 ) {
					$nearby_slots[] = $slot_start . ':' . ( $slot_status ?: 'unknown' );
				}
				if ( 'available' === $slot_status && count( $open_slots ) < 16 ) {
					$open_slots[] = $slot_start . '-' . self::sanitize_hm( $slot['end'] ?? '' );
				}
			}

			foreach ( (array) Bookings::by_date( (int) $event_id, (int) $employee_id, (string) $date ) as $booking ) {
				if ( count( $day_bookings ) >= 16 ) {
					break;
				}
				$day_bookings[] = implode(
					':',
					array(
						sanitize_key( (string) ( $booking->status ?? '' ) ),
						sanitize_text_field( (string) ( $booking->start_datetime ?? '' ) ),
						sanitize_text_field( (string) ( $booking->end_datetime ?? '' ) ),
					)
				);
			}
		} catch ( \Throwable $e ) {
			$nearby_slots[] = 'diagnostic_error:' . sanitize_text_field( $e->getMessage() );
		}

		self::debug_log(
			'slot_unavailable_create',
			array(
				'reason'       => sanitize_key( (string) $reason ),
				'event_id'     => (string) (int) $event_id,
				'employee_id'  => (string) (int) $employee_id,
				'date'         => sanitize_text_field( (string) $date ),
				'start'        => self::sanitize_hm( $start_hm ),
				'duration'     => (string) max( 1, (int) $duration_minutes ),
				'nearby_slots' => implode( ',', $nearby_slots ),
				'open_slots'   => implode( ',', $open_slots ),
				'bookings'     => implode( '|', $day_bookings ),
			)
		);
	}
}
