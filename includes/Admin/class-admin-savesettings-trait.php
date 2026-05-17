<?php
/**
 * Admin save handlers extracted from Admin.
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
use LiteCal\Core\Helpers;

trait AdminSaveSettingsTrait {
	public static function save_event_settings() {
		if ( ! self::can_manage_events() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_event_settings' );
		$allowed_desc = wp_kses_allowed_html( 'post' );
		$id           = absint( wp_unslash( $_POST['id'] ?? 0 ) );
		$tab          = sanitize_text_field( wp_unslash( $_POST['tab'] ?? 'config' ) );
		if ( $tab === 'availability' ) {
			$tab = 'config';
		}
		if ( ! $id ) {
			wp_safe_redirect( Helpers::admin_url( 'events' ) );
			exit;
		}

		$event = Events::get( $id );
		if ( ! $event ) {
			wp_safe_redirect( Helpers::admin_url( 'events' ) );
			exit;
		}

		$data = array(
			'title'                 => $event->title,
			'slug'                  => $event->slug,
			'description'           => $event->description,
			'duration'              => $event->duration,
			'buffer_before'         => 0,
			'buffer_after'          => 0,
			'location'              => $event->location,
			'location_details'      => $event->location_details,
			'availability_override' => $event->availability_override,
			'status'                => $event->status,
			'require_payment'       => $event->require_payment,
		);

		$options = json_decode( $event->options ?: '[]', true );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		$selected_employees = null;
		if ( ! array_key_exists( 'gap_between_bookings', $options ) ) {
			$options['gap_between_bookings'] = max( 0, (int) $event->buffer_before, (int) $event->buffer_after );
		}

		if ( $tab === 'config' ) {
			$settings      = get_option( 'litecal_settings', array() );
			$currency      = $settings['currency'] ?? 'USD';
			$data['title'] = sanitize_text_field( wp_unslash( $_POST['title'] ?? $event->title ) );
			$data['slug']  = sanitize_title( wp_unslash( $_POST['slug'] ?? $event->slug ) );
			if ( empty( $data['slug'] ) && ! empty( $data['title'] ) ) {
				$data['slug'] = sanitize_title( $data['title'] );
			}
			$data['description'] = wp_kses( wp_unslash( $_POST['description'] ?? $event->description ), $allowed_desc );
			$data['duration']    = absint( wp_unslash( $_POST['duration'] ?? $event->duration ) );
			$data['currency']    = $currency;
			$price_mode          = sanitize_text_field( wp_unslash( $_POST['price_mode'] ?? ( $options['price_mode'] ?? 'free' ) ) );
			if ( ! in_array( $price_mode, array( 'free', 'total', 'partial_percent', 'partial_fixed', 'onsite' ), true ) ) {
				$price_mode = 'free';
			}
			// Location modes (multi-select cards).
			$raw_modes      = wp_unslash( $_POST['location_modes'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( ! is_array( $raw_modes ) ) {
				$raw_modes = array( sanitize_key( (string) $raw_modes ) );
			}
				$allowed_mode_keys = defined( 'LITECAL_PRO_PATH' )
					? array( 'presencial', 'google_meet', 'zoom' )
					: array( 'presencial' );
			$location_modes    = array_values(
				array_filter(
					array_map( 'sanitize_key', $raw_modes ),
					function ( $k ) use ( $allowed_mode_keys ) {
						return in_array( $k, $allowed_mode_keys, true );
					}
				)
			);
			if ( empty( $location_modes ) ) {
				$location_modes = array( 'presencial' );
			}
			if ( 'onsite' === $price_mode ) {
				$location_modes = array( 'presencial' );
			}
			$options['location_modes']           = $location_modes;
			$data['location']                    = $location_modes[0];
			$data['location_details']            = sanitize_text_field( wp_unslash( $_POST['location_details'] ?? $event->location_details ) );
			$options['location_details_virtual'] = sanitize_text_field( wp_unslash( $_POST['location_details_virtual'] ?? '' ) );
			$has_presencial                      = in_array( 'presencial', $location_modes, true );
			if ( $has_presencial && self::event_draft_requires_presential_address( $event, $data, $options ) ) {
				self::reject_event_settings_validation(
					esc_html__( 'Debes ingresar la dirección cuando Presencial está activo.', 'agenda-lite' ),
					$event,
					$tab,
					$data,
					$options
				);
			}
			if ( ! $has_presencial ) {
				$data['location_details'] = '';
			}
			$data['require_payment'] = in_array( $price_mode, array( 'total', 'partial_percent', 'partial_fixed' ), true ) ? 1 : 0;
			$price_regular_raw       = sanitize_text_field( wp_unslash( $_POST['price_regular'] ?? '' ) );
			$price_sale_raw          = sanitize_text_field( wp_unslash( $_POST['price_sale'] ?? '' ) );
			$price_regular           = self::parse_money( $price_regular_raw, $currency );
			$price_sale              = self::parse_money( $price_sale_raw, $currency );
			if ( $price_sale_raw !== '' && $price_sale > $price_regular ) {
				self::flash_notice( esc_html__( 'El precio de oferta no puede ser mayor al precio normal.', 'agenda-lite' ), 'error' );
				self::redirect_event_settings_validation_error( $event, $tab, $data, $options );
			}
			if ( $price_sale > 0 && $price_sale < $price_regular ) {
				$data['price']         = $price_sale;
				$options['price_sale'] = $price_sale;
			} else {
				$data['price']         = $price_regular;
				$options['price_sale'] = '';
			}
			$options['price_regular'] = $price_regular;
			$options['price_mode']    = $price_mode;
			$partial_percent          = absint( wp_unslash( $_POST['partial_percent'] ?? ( $options['partial_percent'] ?? 30 ) ) );
			if ( ! in_array( $partial_percent, array( 10, 20, 30, 40, 50, 60, 70, 80, 90 ), true ) ) {
				$partial_percent = 30;
			}
			$options['partial_percent']      = $partial_percent;
			$partial_fixed_amount            = self::parse_money( sanitize_text_field( wp_unslash( $_POST['partial_fixed_amount'] ?? '' ) ), $currency );
			$options['partial_fixed_amount'] = $partial_fixed_amount;
			$payment_providers               = wp_unslash( $_POST['payment_providers'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized and whitelisted below.
			if ( ! is_array( $payment_providers ) ) {
				$payment_providers = array_filter( array_map( 'trim', explode( ',', (string) $payment_providers ) ) );
			}
			$payment_providers            = array_values( array_unique( array_map( 'sanitize_key', $payment_providers ) ) );
				$available_method_keys        = array_map(
					function ( $method ) {
						return sanitize_key( (string) ( $method['key'] ?? '' ) );
					},
					self::payment_methods_for_event( $currency, array(), null )
				);
			$options['payment_providers'] = array_values(
				array_filter(
					$payment_providers,
					function ( $provider ) use ( $available_method_keys ) {
						return in_array( $provider, $available_method_keys, true );
					}
				)
			);

			$all_employees      = Employees::all_booking_managers( true );
			$selected_employees = array_map( 'intval', wp_unslash( $_POST['employees'] ?? array() ) );
			$selected_employees = array_values( array_filter( $selected_employees ) );
			$employee_order_raw = sanitize_text_field( wp_unslash( $_POST['employee_order'] ?? '' ) );
			$employee_order     = array_values(
				array_filter(
					array_map(
						'intval',
						array_map( 'trim', explode( ',', $employee_order_raw ) )
					)
				)
			);
			if ( ! empty( $employee_order ) && ! empty( $selected_employees ) ) {
				$selected_lookup = array_fill_keys( $selected_employees, true );
				$ordered_ids     = array();
				foreach ( $employee_order as $ordered_id ) {
					if ( isset( $selected_lookup[ $ordered_id ] ) ) {
						$ordered_ids[] = (int) $ordered_id;
						unset( $selected_lookup[ $ordered_id ] );
					}
				}
				foreach ( $selected_employees as $employee_id ) {
					if ( isset( $selected_lookup[ $employee_id ] ) ) {
						$ordered_ids[] = (int) $employee_id;
					}
				}
				$selected_employees = $ordered_ids;
			}
			if ( ! empty( $selected_employees ) ) {
				$selected_employees = array( (int) reset( $selected_employees ) );
			}
			if ( empty( $all_employees ) ) {
				self::flash_notice( esc_html__( 'Debes tener al menos un usuario con rol Gestor de reservas antes de guardar.', 'agenda-lite' ), 'error' );
				self::redirect_event_settings_validation_error( $event, $tab, $data, $options, $selected_employees );
			}
			if ( empty( $selected_employees ) ) {
				self::flash_notice( esc_html__( 'Debes seleccionar un profesional.', 'agenda-lite' ), 'error' );
				self::redirect_event_settings_validation_error( $event, $tab, $data, $options, $selected_employees );
			}
			if ( in_array( $price_mode, array( 'total', 'partial_percent', 'partial_fixed' ), true ) && empty( $options['payment_providers'] ) ) {
				self::flash_notice( esc_html__( 'Debes asignar un medio de pago para usar pagos.', 'agenda-lite' ), 'error' );
				self::redirect_event_settings_validation_error( $event, $tab, $data, $options, $selected_employees );
			}
		}

		if ( $tab === 'limits' ) {
			$data['buffer_before'] = 0;
			$data['buffer_after']  = 0;
		}

		if ( $tab === 'availability' ) {
			$data['availability_override'] = ! empty( $_POST['availability_override'] ) ? 1 : 0;
		}

		$manual_status = null;
		if ( isset( $_POST['status_toggle'] ) ) {
			$data['status'] = ! empty( $_POST['status_toggle'] ) ? 'active' : 'draft';
			$manual_status  = $data['status'];
		} else {
			$data['status'] = $event->status;
		}

		if ( $tab === 'advanced' ) {
			$options['base_field_labels']    = array(
				'first_name' => sanitize_text_field( (string) wp_unslash( $_POST['base_label_first_name'] ?? '' ) ),
				'last_name'  => sanitize_text_field( (string) wp_unslash( $_POST['base_label_last_name'] ?? '' ) ),
				'email'      => sanitize_text_field( (string) wp_unslash( $_POST['base_label_email'] ?? '' ) ),
				'phone'      => sanitize_text_field( (string) wp_unslash( $_POST['base_label_phone'] ?? '' ) ),
			);
				$posted_base_insert_index    = max( 0, absint( wp_unslash( $_POST['base_fields_insert_index'] ?? 0 ) ) );
				$posted_base_insert_key      = sanitize_key( (string) wp_unslash( $_POST['base_fields_insert_before_key'] ?? '' ) );
				$posted_base_insert_after    = sanitize_key( (string) wp_unslash( $_POST['base_fields_insert_after_key'] ?? '' ) );
				$posted_base_before_keys     = array();
				$posted_base_before_keys_raw = sanitize_text_field( (string) wp_unslash( $_POST['base_fields_before_keys'] ?? '' ) );
			if ( $posted_base_before_keys_raw !== '' ) {
				$posted_base_before_keys = array_values(
					array_filter(
						array_map(
							'sanitize_key',
							array_map( 'trim', explode( ',', $posted_base_before_keys_raw ) )
						)
					)
				);
			}
					$raw = wp_unslash( $_POST['custom_fields_json'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Raw JSON is decoded and each field is sanitized below.
				$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$clean                    = array();
				$anchor_base_insert_index = null;
				$valid_types              = array_keys( self::custom_field_type_labels() );
				$options_types            = array( 'select', 'multiselect', 'checkbox_group', 'radio_group' );
				$numeric_types            = array( 'number' );
				foreach ( $decoded as $field ) {
					if ( is_array( $field ) && ! empty( $field['lc_base_anchor'] ) ) {
						$anchor_base_insert_index = count( $clean );
						continue;
					}
					if ( empty( $field['key'] ) || empty( $field['label'] ) ) {
						continue;
					}
					$field_type = sanitize_key( (string) ( $field['type'] ?? 'short_text' ) );
					if ( ! in_array( $field_type, $valid_types, true ) ) {
						$field_type = 'short_text';
					}
						$field_options = array();
					if ( in_array( $field_type, $options_types, true ) && ! empty( $field['options'] ) && is_array( $field['options'] ) ) {
						foreach ( $field['options'] as $opt ) {
							$opt = trim( sanitize_text_field( $opt ) );
							if ( $opt !== '' ) {
								$field_options[] = $opt;
							}
						}
					}
					$item       = array(
						'key'      => sanitize_key( $field['key'] ),
						'label'    => sanitize_text_field( $field['label'] ),
						'type'     => $field_type,
						'required' => self::is_structural_custom_field_type( $field_type ) ? false : ! empty( $field['required'] ),
						'enabled'  => isset( $field['enabled'] ) ? (bool) $field['enabled'] : true,
						'options'  => $field_options,
					);
					$field_zone = sanitize_key( (string) ( $field['lc_zone'] ?? '' ) );
					if ( in_array( $field_zone, array( 'before_base', 'after_base' ), true ) ) {
						$item['lc_zone'] = $field_zone;
					}
					$conditional_enabled = ! empty( $field['conditional_enabled'] );
					$conditional_source  = sanitize_key( (string) ( $field['conditional_source_key'] ?? '' ) );
					$conditional_value   = sanitize_text_field( (string) ( $field['conditional_value'] ?? '' ) );
					$conditional_op      = sanitize_key( (string) ( $field['conditional_operator'] ?? 'eq' ) );
					if ( ! in_array( $conditional_op, array( 'eq', 'contains' ), true ) ) {
						$conditional_op = 'eq';
					}
					$conditional_action = sanitize_key( (string) ( $field['conditional_action'] ?? 'show' ) );
					if ( ! in_array( $conditional_action, array( 'show', 'hide', 'required' ), true ) ) {
						$conditional_action = 'show';
					}
					if ( $conditional_enabled && $conditional_source !== '' && $conditional_value !== '' ) {
						$item['conditional_enabled']    = true;
						$item['conditional_source_key'] = $conditional_source;
						$item['conditional_operator']   = $conditional_op;
						$item['conditional_value']      = $conditional_value;
						$item['conditional_action']     = $conditional_action;
					}
					if ( in_array( $field_type, $numeric_types, true ) ) {
						$min_value = trim( (string) ( $field['min_value'] ?? '' ) );
						$max_value = trim( (string) ( $field['max_value'] ?? '' ) );
						if ( is_numeric( $min_value ) ) {
							$item['min_value'] = (float) $min_value;
						}
						if ( is_numeric( $max_value ) ) {
							$item['max_value'] = (float) $max_value;
						}
						if ( isset( $item['min_value'], $item['max_value'] ) && $item['min_value'] > $item['max_value'] ) {
							$swap              = $item['min_value'];
							$item['min_value'] = $item['max_value'];
							$item['max_value'] = $swap;
						}
						$validation_message = sanitize_text_field( (string) ( $field['validation_message'] ?? '' ) );
						if ( $validation_message !== '' ) {
							$item['validation_message'] = $validation_message;
						}
					}
						$clean[] = $item;
				}
				$base_insert_index = min( count( $clean ), $posted_base_insert_index );
				if ( null !== $anchor_base_insert_index ) {
					$base_insert_index = min( count( $clean ), max( 0, (int) $anchor_base_insert_index ) );
				} elseif ( ! empty( $posted_base_before_keys ) ) {
					$cursor_index = 0;
					$last_index   = -1;
					foreach ( $posted_base_before_keys as $before_key ) {
						for ( $i = $cursor_index; $i < count( $clean ); $i++ ) {
							$candidate_key = sanitize_key( (string) ( $clean[ $i ]['key'] ?? '' ) );
							if ( $candidate_key === $before_key ) {
								$last_index   = (int) $i;
								$cursor_index = (int) $i + 1;
								break;
							}
						}
					}
					$base_insert_index = max( 0, min( count( $clean ), $last_index + 1 ) );
				} elseif ( $posted_base_insert_after !== '' ) {
					$matched_indices = array();
					foreach ( $clean as $index => $clean_field ) {
						$clean_key = sanitize_key( (string) ( $clean_field['key'] ?? '' ) );
						if ( $clean_key === $posted_base_insert_after ) {
							$matched_indices[] = (int) $index;
						}
					}
					if ( ! empty( $matched_indices ) ) {
						$target_index      = max( 0, (int) $posted_base_insert_index - 1 );
						$matched_after_idx = (int) $matched_indices[0];
						foreach ( $matched_indices as $matched_index ) {
							if ( abs( (int) $matched_index - $target_index ) < abs( (int) $matched_after_idx - $target_index ) ) {
								$matched_after_idx = (int) $matched_index;
							}
						}
						$base_insert_index = min( count( $clean ), (int) $matched_after_idx + 1 );
					}
				} elseif ( $posted_base_insert_key !== '' ) {
					$matched_indices = array();
					foreach ( $clean as $index => $clean_field ) {
						$clean_key = sanitize_key( (string) ( $clean_field['key'] ?? '' ) );
						if ( $clean_key === $posted_base_insert_key ) {
							$matched_indices[] = (int) $index;
						}
					}
					if ( ! empty( $matched_indices ) ) {
						$target_index      = max( 0, (int) $posted_base_insert_index );
						$base_insert_index = (int) $matched_indices[0];
						foreach ( $matched_indices as $matched_index ) {
							if ( abs( (int) $matched_index - $target_index ) < abs( (int) $base_insert_index - $target_index ) ) {
								$base_insert_index = (int) $matched_index;
							}
						}
					}
				}
				$clean_before = array();
				$clean_after  = array();
				foreach ( $clean as $index => $clean_item ) {
					if ( ! is_array( $clean_item ) ) {
						continue;
					}
					$clean_type = sanitize_key( (string) ( $clean_item['type'] ?? 'short_text' ) );
					$clean_zone = sanitize_key( (string) ( $clean_item['lc_zone'] ?? '' ) );
					if ( ! in_array( $clean_zone, array( 'before_base', 'after_base' ), true ) ) {
						$clean_zone = ( (int) $index < $base_insert_index ) ? 'before_base' : 'after_base';
					}
					if ( $clean_zone === 'before_base' && ! self::is_structural_custom_field_type( $clean_type ) ) {
						$clean_zone = 'after_base';
					}
					$clean_item['lc_zone'] = $clean_zone;
					if ( $clean_zone === 'before_base' ) {
						$clean_before[] = $clean_item;
					} else {
						$clean_after[] = $clean_item;
					}
				}
				$clean                                    = array_merge( $clean_before, $clean_after );
				$base_insert_index                        = count( $clean_before );
				$options['base_fields_insert_index']      = (int) $base_insert_index;
				$options['base_fields_insert_before_key'] = ( $base_insert_index < count( $clean ) && isset( $clean[ $base_insert_index ]['key'] ) )
					? sanitize_key( (string) $clean[ $base_insert_index ]['key'] )
					: '';
				$options['base_fields_insert_after_key']  = ( $base_insert_index > 0 && isset( $clean[ $base_insert_index - 1 ]['key'] ) )
					? sanitize_key( (string) $clean[ $base_insert_index - 1 ]['key'] )
					: '';
				$before_keys_to_store                     = array();
				for ( $i = 0; $i < $base_insert_index; $i++ ) {
					$before_key_candidate = sanitize_key( (string) ( $clean[ $i ]['key'] ?? '' ) );
					if ( $before_key_candidate !== '' ) {
						$before_keys_to_store[] = $before_key_candidate;
					}
				}
				$options['base_fields_before_keys'] = $before_keys_to_store;
				$data['custom_fields']              = wp_json_encode( $clean );
			} else {
				$options['base_fields_insert_index']      = (int) ( $options['base_fields_insert_index'] ?? 0 );
				$options['base_fields_insert_before_key'] = sanitize_key( (string) ( $options['base_fields_insert_before_key'] ?? '' ) );
				$options['base_fields_insert_after_key']  = sanitize_key( (string) ( $options['base_fields_insert_after_key'] ?? '' ) );
				$options['base_fields_before_keys']       = isset( $options['base_fields_before_keys'] ) && is_array( $options['base_fields_before_keys'] )
					? array_values(
						array_filter(
							array_map(
								'sanitize_key',
								(array) $options['base_fields_before_keys']
							)
						)
					)
					: array();
				$data['custom_fields']                    = $event->custom_fields;
			}
		} else {
			$data['custom_fields'] = $event->custom_fields;
		}

		if ( $tab === 'limits' ) {
			$legacy_gap                      = max( 0, (int) $event->buffer_before, (int) $event->buffer_after );
			$options['gap_between_bookings'] = max(
				0,
				absint( wp_unslash( $_POST['gap_between_bookings'] ?? ( $options['gap_between_bookings'] ?? $legacy_gap ) ) )
			);
			$options['notice_hours']         = absint( wp_unslash( $_POST['notice_hours'] ?? ( $options['notice_hours'] ?? 2 ) ) );
		}
			if ( $tab === 'availability' ) {
			$options['schedule_id'] = sanitize_text_field( wp_unslash( $_POST['schedule_id'] ?? ( $options['schedule_id'] ?? 'default' ) ) );
		}
		$data['options'] = wp_json_encode( $options );

		if ( $manual_status === 'active' && self::event_draft_requires_presential_address( $event, $data, $options ) ) {
			$data['status'] = 'draft';
			self::reject_event_settings_validation(
				esc_html__( 'Debes ingresar la dirección cuando Presencial está activo.', 'agenda-lite' ),
				$event,
				$tab,
				$data,
				$options,
				$selected_employees
			);
		}

		if ( $tab === 'config' && ! empty( $data['slug'] ) ) {
			$existing = Events::get_by_slug( $data['slug'] );
			if ( $existing && (int) $existing->id !== $id ) {
				self::flash_notice( esc_html__( 'El slug ya existe. Usa otro.', 'agenda-lite' ), 'error' );
				self::redirect_event_settings_validation_error( $event, $tab, $data, $options, $selected_employees );
			}
		}

		Events::update( $id, $data );

		if ( $tab === 'config' ) {
			Events::set_employees( $id, $selected_employees );
			if ( $manual_status === 'active' && ! self::event_has_active_employee( $id ) ) {
				Events::update( $id, array( 'status' => 'draft' ) );
				self::reject_event_settings_validation(
					esc_html__( 'Para activar el servicio debes asignar un profesional activo.', 'agenda-lite' ),
					$event,
					$tab,
					$data,
					$options,
					$selected_employees
				);
			}
			self::refresh_all_event_statuses();
		}

		if ( $tab === 'availability' && ! empty( $_POST['availability_override'] ) ) {
			global $wpdb;
			$table = $wpdb->prefix . 'litecal_availability';
			$wpdb->delete(
				$table,
				array(
					'scope'    => 'event',
					'scope_id' => $id,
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
						'scope'       => 'event',
						'scope_id'    => $id,
						'day_of_week' => (int) $day,
						'start_time'  => $start . ':00',
						'end_time'    => $end . ':00',
						'created_at'  => $now,
					)
				);
			}
		}

		self::clear_event_settings_draft( $id );
		self::flash_notice( esc_html__( 'Cambios guardados.', 'agenda-lite' ), 'success' );
		wp_safe_redirect( Helpers::admin_url( 'event' ) . '&event_id=' . $id . '&tab=' . $tab );
		exit;
	}

	private static function event_settings_draft_key( $event_id ) {
		return 'litecal_event_settings_draft_' . get_current_user_id() . '_' . (int) $event_id;
	}

	private static function is_event_settings_ajax_request() {
		$requested_with = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '' ) );
		return strtolower( $requested_with ) === 'xmlhttprequest';
	}

	private static function event_draft_requires_presential_address( $event, array $data = array(), array $options = array() ) {
		if ( ! $event ) {
			return false;
		}

		$event_options = json_decode( (string) ( $event->options ?? '[]' ), true );
		if ( ! is_array( $event_options ) ) {
			$event_options = array();
		}

		$location_modes = isset( $options['location_modes'] ) && is_array( $options['location_modes'] )
			? array_values( array_filter( array_map( 'sanitize_key', $options['location_modes'] ) ) )
			: array();

		if ( empty( $location_modes ) ) {
			$location_modes = isset( $event_options['location_modes'] ) && is_array( $event_options['location_modes'] )
				? array_values( array_filter( array_map( 'sanitize_key', $event_options['location_modes'] ) ) )
				: array();
		}

		if ( empty( $location_modes ) ) {
			$legacy_location = sanitize_key( (string) ( $data['location'] ?? $event->location ?? '' ) );
			$location_modes  = $legacy_location !== '' ? array( $legacy_location ) : array( 'presencial' );
		}

		$location_details = array_key_exists( 'location_details', $data )
			? (string) $data['location_details']
			: (string) ( $event->location_details ?? '' );

		return in_array( 'presencial', $location_modes, true ) && trim( $location_details ) === '';
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- This helper only runs inside save_event_settings() after check_admin_referer().
	private static function store_event_settings_draft( $event, $tab, array $data = array(), array $options = array(), ?array $selected_employees = null ) {
		if ( $tab !== 'config' || empty( $event->id ) ) {
			return;
		}

		$allowed_desc = wp_kses_allowed_html( 'post' );
		$settings     = get_option( 'litecal_settings', array() );
		$currency     = $settings['currency'] ?? 'USD';
		$price_mode   = sanitize_text_field( wp_unslash( $_POST['price_mode'] ?? ( $options['price_mode'] ?? 'free' ) ) );
		if ( ! in_array( $price_mode, array( 'free', 'total', 'partial_percent', 'partial_fixed', 'onsite' ), true ) ) {
			$price_mode = 'free';
		}

		$raw_modes = wp_unslash( $_POST['location_modes'] ?? ( $options['location_modes'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized below.
		if ( ! is_array( $raw_modes ) ) {
			$raw_modes = array( sanitize_key( (string) $raw_modes ) );
		}
		$location_modes = array_values(
			array_filter(
				array_map( 'sanitize_key', $raw_modes ),
				static function ( $mode ) {
					return in_array( $mode, array( 'presencial' ), true );
				}
			)
		);
		if ( empty( $location_modes ) ) {
			$location_modes = array( 'presencial' );
		}
		if ( 'onsite' === $price_mode ) {
			$location_modes = array( 'presencial' );
		}
		$price_regular_raw = sanitize_text_field( wp_unslash( $_POST['price_regular'] ?? '' ) );
		$price_sale_raw    = sanitize_text_field( wp_unslash( $_POST['price_sale'] ?? '' ) );
		$employee_ids      = $selected_employees;
		if ( null === $employee_ids ) {
			$employee_ids = array_map( 'intval', (array) wp_unslash( $_POST['employees'] ?? array() ) );
		}
		$employee_ids = array_values( array_filter( array_map( 'intval', (array) $employee_ids ) ) );
		$employee_order_raw = sanitize_text_field( wp_unslash( $_POST['employee_order'] ?? '' ) );
		$employee_order     = array_values(
			array_filter(
				array_map(
					'intval',
					array_map( 'trim', explode( ',', $employee_order_raw ) )
				)
			)
		);
		if ( ! empty( $employee_order ) && ! empty( $employee_ids ) ) {
			$selected_lookup = array_fill_keys( $employee_ids, true );
			$ordered_ids     = array();
			foreach ( $employee_order as $ordered_id ) {
				if ( isset( $selected_lookup[ $ordered_id ] ) ) {
					$ordered_ids[] = (int) $ordered_id;
					unset( $selected_lookup[ $ordered_id ] );
				}
			}
			foreach ( $employee_ids as $employee_id ) {
				if ( isset( $selected_lookup[ $employee_id ] ) ) {
					$ordered_ids[] = (int) $employee_id;
				}
			}
			$employee_ids = $ordered_ids;
		}
		if ( ! empty( $employee_ids ) ) {
			$employee_ids = array( (int) reset( $employee_ids ) );
		}

		$payment_providers = wp_unslash( $_POST['payment_providers'] ?? ( $options['payment_providers'] ?? array() ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized and whitelisted below.
		if ( ! is_array( $payment_providers ) ) {
			$payment_providers = array_filter( array_map( 'trim', explode( ',', (string) $payment_providers ) ) );
		}
		$payment_providers     = array_values( array_unique( array_map( 'sanitize_key', $payment_providers ) ) );
		$available_method_keys = array_map(
			static function ( $method ) {
				return sanitize_key( (string) ( $method['key'] ?? '' ) );
			},
			self::payment_methods_for_event( $currency, array(), null )
		);
		$payment_providers     = array_values(
			array_filter(
				$payment_providers,
				static function ( $provider ) use ( $available_method_keys ) {
					return in_array( $provider, $available_method_keys, true );
				}
			)
		);

		$draft_data = array_merge(
			$data,
			array(
				'title'            => sanitize_text_field( wp_unslash( $_POST['title'] ?? ( $data['title'] ?? $event->title ) ) ),
				'slug'             => sanitize_title( wp_unslash( $_POST['slug'] ?? ( $data['slug'] ?? $event->slug ) ) ),
				'description'      => wp_kses( wp_unslash( $_POST['description'] ?? ( $data['description'] ?? $event->description ) ), $allowed_desc ),
				'duration'         => absint( wp_unslash( $_POST['duration'] ?? ( $data['duration'] ?? $event->duration ) ) ),
				'location'         => $location_modes[0],
				'location_details' => sanitize_text_field( wp_unslash( $_POST['location_details'] ?? ( $data['location_details'] ?? $event->location_details ) ) ),
				'status'           => isset( $_POST['status_toggle'] ) && ! empty( $_POST['status_toggle'] ) ? 'active' : ( $data['status'] ?? $event->status ),
			)
		);

		$draft_options = array_merge(
			$options,
			array(
				'location_modes'      => $location_modes,
				'price_mode'          => $price_mode,
				'price_regular'       => $price_regular_raw !== '' ? self::parse_money( $price_regular_raw, $currency ) : ( $options['price_regular'] ?? 0 ),
				'price_sale'          => $price_sale_raw !== '' ? self::parse_money( $price_sale_raw, $currency ) : '',
				'partial_percent'     => absint( wp_unslash( $_POST['partial_percent'] ?? ( $options['partial_percent'] ?? 30 ) ) ),
				'partial_fixed_amount' => self::parse_money( sanitize_text_field( wp_unslash( $_POST['partial_fixed_amount'] ?? '' ) ), $currency ),
				'payment_providers'   => $payment_providers,
			)
		);

		set_transient(
			self::event_settings_draft_key( $event->id ),
			array(
				'tab'                        => 'config',
				'data'                       => $draft_data,
				'options'                    => $draft_options,
				'selected_employees'         => $employee_ids,
				'selected_employees_explicit'=> array_key_exists( 'employees', $_POST ),
			),
			15 * MINUTE_IN_SECONDS
			);
	}
	// phpcs:enable WordPress.Security.NonceVerification.Missing -- Nonce is validated by the parent save flow.

	private static function take_event_settings_draft( $event_id, $tab ) {
		if ( $tab !== 'config' ) {
			return array();
		}
		$key   = self::event_settings_draft_key( $event_id );
		$draft = get_transient( $key );
		if ( ! is_array( $draft ) || ( $draft['tab'] ?? '' ) !== 'config' ) {
			return array();
		}
		delete_transient( $key );
		return $draft;
	}

	private static function clear_event_settings_draft( $event_id ) {
		delete_transient( self::event_settings_draft_key( $event_id ) );
	}

	private static function redirect_event_settings_validation_error( $event, $tab, array $data = array(), array $options = array(), ?array $selected_employees = null ) {
		self::store_event_settings_draft( $event, $tab, $data, $options, $selected_employees );
		wp_safe_redirect( Helpers::admin_url( 'event' ) . '&event_id=' . (int) $event->id . '&tab=' . $tab );
		exit;
	}

	private static function reject_event_settings_validation( $message, $event, $tab, array $data = array(), array $options = array(), ?array $selected_employees = null ) {
		self::flash_notice( $message, 'error' );
		if ( self::is_event_settings_ajax_request() ) {
			self::store_event_settings_draft( $event, $tab, $data, $options, $selected_employees );
			wp_send_json_error(
				array(
					'message' => sanitize_text_field( (string) $message ),
				),
				422
			);
		}
		self::redirect_event_settings_validation_error( $event, $tab, $data, $options, $selected_employees );
	}

	public static function save_settings() {
		if ( ! self::can_manage() ) {
			wp_die( esc_html__( 'Unauthorized', 'agenda-lite' ) );
		}
		check_admin_referer( 'litecal_save_settings' );

		$tab = sanitize_text_field( wp_unslash( $_POST['tab'] ?? 'settings' ) );
		if ( $tab === 'public_page' ) {
			$tab = 'seo';
		}
		if ( $tab === 'integrations' ) {
			$current_options           = get_option( 'litecal_integrations', array() );
			$scope                     = sanitize_key( wp_unslash( $_POST['integration_scope'] ?? '' ) );
			$is_scoped                 = $scope !== '';
			$redirect_integrations_url = Helpers::admin_url( 'integrations' ) . ( $is_scoped ? '&integration=' . rawurlencode( $scope ) : '' );
				$scope_checkbox_map        = array(
					'recaptcha'          => 'recaptcha_enabled',
					'google_tag_manager' => 'gtm_enabled',
					'google_analytics'   => 'ga_enabled',
					'google_ads'         => 'gads_enabled',
				'meta_pixel'         => 'meta_pixel_enabled',
				'payments_transfer'  => 'payments_transfer',
			);
			if ( $is_scoped && ! array_key_exists( $scope, $scope_checkbox_map ) ) {
				wp_safe_redirect( Helpers::admin_url( 'integrations' ) );
				exit;
			}
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce already validated in this request flow.
				$posted_value    = function ( $key, $default = '' ) use ( $current_options ) {
					if ( array_key_exists( $key, $_POST ) ) {
						return wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller sanitizes per-field.
					}
					return $current_options[ $key ] ?? $default;
				};
				$posted_bool     = function ( $key, $default = 0 ) use ( $current_options, $is_scoped, $scope, $scope_checkbox_map ) {
					if ( array_key_exists( $key, $_POST ) ) {
						return ! empty( wp_unslash( $_POST[ $key ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Boolean check only.
					}
					if ( $is_scoped && ( ( $scope_checkbox_map[ $scope ] ?? '' ) === $key ) ) {
						return false;
					}
					return ! empty( $current_options[ $key ] ?? $default );
				};
			// phpcs:enable WordPress.Security.NonceVerification.Missing
			$scope_matches = function ( ...$keys ) use ( $is_scoped, $scope ) {
				if ( ! $is_scoped ) {
					return true;
				}
				return in_array( $scope, $keys, true );
			};

			$transfer_enabled            = $posted_bool( 'payments_transfer', (int) ( $current_options['payments_transfer'] ?? 0 ) );
			$transfer_holder             = trim( sanitize_text_field( (string) $posted_value( 'transfer_holder', '' ) ) );
			$transfer_bank               = trim( sanitize_text_field( (string) $posted_value( 'transfer_bank', '' ) ) );
			$transfer_country            = trim( sanitize_text_field( (string) $posted_value( 'transfer_country', '' ) ) );
			$transfer_currency           = strtoupper( trim( sanitize_text_field( (string) $posted_value( 'transfer_currency', '' ) ) ) );
			$transfer_account_number     = trim( sanitize_text_field( (string) $posted_value( 'transfer_account_number', '' ) ) );
			$transfer_account_type       = trim( sanitize_text_field( (string) $posted_value( 'transfer_account_type', '' ) ) );
			$transfer_confirmation_email = trim( sanitize_email( (string) $posted_value( 'transfer_confirmation_email', '' ) ) );
			$transfer_extra_fields       = trim( sanitize_textarea_field( (string) $posted_value( 'transfer_extra_fields', '' ) ) );
			$transfer_instructions       = trim( sanitize_textarea_field( (string) $posted_value( 'transfer_instructions', '' ) ) );
			$gtm_enabled           = $posted_bool( 'gtm_enabled', (int) ( $current_options['gtm_enabled'] ?? 0 ) );
			$gtm_container_id      = strtoupper( trim( sanitize_text_field( (string) $posted_value( 'gtm_container_id', '' ) ) ) );
			$ga_enabled            = $posted_bool( 'ga_enabled', (int) ( $current_options['ga_enabled'] ?? 0 ) );
			$ga_measurement_id     = strtoupper( trim( sanitize_text_field( (string) $posted_value( 'ga_measurement_id', '' ) ) ) );
			$gads_enabled          = $posted_bool( 'gads_enabled', (int) ( $current_options['gads_enabled'] ?? 0 ) );
			$gads_tag_id           = strtoupper( trim( sanitize_text_field( (string) $posted_value( 'gads_tag_id', '' ) ) ) );
			$meta_pixel_enabled    = $posted_bool( 'meta_pixel_enabled', (int) ( $current_options['meta_pixel_enabled'] ?? 0 ) );
			$meta_pixel_input      = trim( (string) $posted_value( 'meta_pixel_input', (string) ( $current_options['meta_pixel_input'] ?? ( $current_options['meta_pixel_id'] ?? '' ) ) ) );
			$meta_pixel_id         = self::extract_meta_pixel_id( $meta_pixel_input );
				$recaptcha_enabled     = $posted_bool( 'recaptcha_enabled', (int) ( $current_options['recaptcha_enabled'] ?? 0 ) );
				$recaptcha_site_key    = trim( sanitize_text_field( (string) $posted_value( 'recaptcha_site_key', '' ) ) );
				$recaptcha_secret_key  = trim( sanitize_text_field( (string) $posted_value( 'recaptcha_secret_key', '' ) ) );
				if ( $scope_matches( 'payments_transfer' ) && $transfer_enabled && ( $transfer_holder === '' || $transfer_bank === '' || $transfer_account_number === '' ) ) {
					self::flash_notice( esc_html__( 'Transferencia: debes ingresar titular, banco y número de cuenta para activar la integración.', 'agenda-lite' ), 'error' );
					wp_safe_redirect( $redirect_integrations_url );
					exit;
				}
				if ( $scope_matches( 'recaptcha' ) && $recaptcha_enabled && ( $recaptcha_site_key === '' || $recaptcha_secret_key === '' ) ) {
					self::flash_notice( esc_html__( 'reCAPTCHA v3: debes ingresar Site Key y Secret Key.', 'agenda-lite' ), 'error' );
					wp_safe_redirect( $redirect_integrations_url );
					exit;
				}
				if ( $scope_matches( 'google_tag_manager' ) && $gtm_enabled && ( $gtm_container_id === '' || ! preg_match( '/^GTM-[A-Z0-9]+$/', $gtm_container_id ) ) ) {
					self::flash_notice( esc_html__( 'Google Tag Manager: el ID debe tener formato válido, por ejemplo GTM-ABC1234.', 'agenda-lite' ), 'error' );
					wp_safe_redirect( $redirect_integrations_url );
				exit;
			}
			if ( $scope_matches( 'google_analytics' ) && $ga_enabled && ( $ga_measurement_id === '' || ! preg_match( '/^G-[A-Z0-9]+$/', $ga_measurement_id ) ) ) {
				self::flash_notice( esc_html__( 'Google Analytics: el Measurement ID debe tener formato válido, por ejemplo G-ABC123XYZ.', 'agenda-lite' ), 'error' );
				wp_safe_redirect( $redirect_integrations_url );
				exit;
			}
			if ( $scope_matches( 'google_ads' ) && $gads_enabled && ( $gads_tag_id === '' || ! preg_match( '/^AW-[A-Z0-9-]+$/', $gads_tag_id ) ) ) {
				self::flash_notice( esc_html__( 'Google Ads: el Tag ID debe tener formato válido, por ejemplo AW-123456789.', 'agenda-lite' ), 'error' );
				wp_safe_redirect( $redirect_integrations_url );
				exit;
			}
			if ( $scope_matches( 'meta_pixel' ) && $meta_pixel_enabled && ( $meta_pixel_id === '' || ! preg_match( '/^[0-9]{6,20}$/', $meta_pixel_id ) ) ) {
				self::flash_notice( esc_html__( 'Meta Pixel: el Pixel ID debe ser numérico (6 a 20 dígitos).', 'agenda-lite' ), 'error' );
				wp_safe_redirect( $redirect_integrations_url );
				exit;
			}
			$options = array(
				'payments_transfer'            => $transfer_enabled ? 1 : 0,
				'gtm_enabled'                  => $gtm_enabled ? 1 : 0,
				'gtm_container_id'             => $gtm_container_id,
				'ga_enabled'                   => $ga_enabled ? 1 : 0,
				'ga_measurement_id'            => $ga_measurement_id,
				'gads_enabled'                 => $gads_enabled ? 1 : 0,
				'gads_tag_id'                  => $gads_tag_id,
				'meta_pixel_enabled'           => $meta_pixel_enabled ? 1 : 0,
				'meta_pixel_id'                => $meta_pixel_id,
				'meta_pixel_input'             => $meta_pixel_input,
					'recaptcha_enabled'            => $recaptcha_enabled ? 1 : 0,
					'recaptcha_site_key'           => $recaptcha_site_key,
					'recaptcha_secret_key'         => $recaptcha_secret_key,
					'transfer_holder'              => $transfer_holder,
				'transfer_bank'                => $transfer_bank,
				'transfer_country'             => $transfer_country,
				'transfer_currency'            => $transfer_currency,
				'transfer_account_number'      => $transfer_account_number,
				'transfer_account_type'        => $transfer_account_type,
				'transfer_confirmation_email'  => $transfer_confirmation_email,
				'transfer_extra_fields'        => $transfer_extra_fields,
				'transfer_instructions'        => $transfer_instructions,
			);
			$options = array_merge( is_array( $current_options ) ? $current_options : array(), $options );
			update_option( 'litecal_integrations', $options );
			self::flash_notice( esc_html__( 'Integraciones guardadas.', 'agenda-lite' ), 'success' );
			wp_safe_redirect( $redirect_integrations_url );
			exit;
		}

		$current_settings = get_option( 'litecal_settings', array() );
		if ( $tab === 'general' ) {
			$currency = strtoupper( sanitize_text_field( wp_unslash( $_POST['currency'] ?? 'USD' ) ) );
			if ( ! in_array( $currency, self::supported_currency_codes(), true ) ) {
				$currency = 'USD';
			}
			$time_format = sanitize_text_field( wp_unslash( $_POST['time_format'] ?? '12h' ) );
			if ( ! in_array( $time_format, array( '12h', '24h' ), true ) ) {
				$time_format = '12h';
			}
			$tax_enabled_input = sanitize_text_field( (string) wp_unslash( $_POST['tax_enabled'] ?? '0' ) );
			$tax_enabled       = '1' === $tax_enabled_input ? 1 : 0;
			$tax_label         = sanitize_text_field( wp_unslash( $_POST['tax_label'] ?? '' ) );
			if ( $tax_label === '' ) {
				$tax_label = __( 'Impuesto', 'agenda-lite' );
			}
			$tax_rate_input = sanitize_text_field( (string) wp_unslash( $_POST['tax_rate'] ?? '0' ) );
			$tax_rate_raw   = str_replace( ',', '.', $tax_rate_input );
			$tax_rate       = (float) $tax_rate_raw;
			if ( $tax_rate < 0 ) {
				$tax_rate = 0;
			}
			if ( $tax_rate > 100 ) {
				$tax_rate = 100;
			}
			$tax_prices_include_input = sanitize_text_field( (string) wp_unslash( $_POST['tax_prices_include'] ?? '0' ) );
			$tax_show_breakdown_input = sanitize_text_field( (string) wp_unslash( $_POST['tax_show_breakdown'] ?? '0' ) );
			$tax_prices_include       = '1' === $tax_prices_include_input ? 1 : 0;
			$tax_show_breakdown       = '1' === $tax_show_breakdown_input ? 1 : 0;
			$tax_hint_include         = sanitize_text_field( (string) wp_unslash( $_POST['tax_hint_include'] ?? '' ) );
			$tax_hint_exclude         = sanitize_text_field( (string) wp_unslash( $_POST['tax_hint_exclude'] ?? '' ) );
			if ( $tax_hint_include === '' ) {
				$tax_hint_include = trim( $tax_label . ' ' . __( 'incluido', 'agenda-lite' ) );
			}
			if ( $tax_hint_exclude === '' ) {
				$tax_hint_exclude = '+ ' . $tax_label;
			}
			$booking_consent_enabled = ! empty( $_POST['booking_consent_enabled'] ) ? 1 : 0;
			$booking_consent_required = ! empty( $_POST['booking_consent_required'] ) ? 1 : 0;
			if ( ! $booking_consent_enabled ) {
				$booking_consent_required = 0;
			}
			$booking_consent_text = sanitize_text_field( (string) wp_unslash( $_POST['booking_consent_text'] ?? '' ) );
			if ( $booking_consent_text === '' ) {
				$booking_consent_text = __( 'Acepto los {terms} y la {policy}.', 'agenda-lite' );
			}
			$booking_consent_privacy_page_id = absint( wp_unslash( $_POST['booking_consent_privacy_page_id'] ?? 0 ) );
			$booking_consent_terms_page_id   = absint( wp_unslash( $_POST['booking_consent_terms_page_id'] ?? 0 ) );
			$booking_consent_privacy_url     = '';
			$booking_consent_terms_url       = '';
			if ( $booking_consent_privacy_page_id > 0 ) {
				$privacy_permalink = get_permalink( $booking_consent_privacy_page_id );
				$booking_consent_privacy_url = is_string( $privacy_permalink ) ? esc_url_raw( $privacy_permalink ) : '';
			}
			if ( $booking_consent_terms_page_id > 0 ) {
				$terms_permalink = get_permalink( $booking_consent_terms_page_id );
				$booking_consent_terms_url = is_string( $terms_permalink ) ? esc_url_raw( $terms_permalink ) : '';
			}
			if ( $booking_consent_privacy_url === '' ) {
				$booking_consent_privacy_url = esc_url_raw( (string) wp_unslash( $_POST['booking_consent_privacy_url'] ?? '' ) );
			}
			if ( $booking_consent_terms_url === '' ) {
				$booking_consent_terms_url = esc_url_raw( (string) wp_unslash( $_POST['booking_consent_terms_url'] ?? '' ) );
			}
			$current_settings['currency']           = $currency;
			$current_settings['time_format']        = $time_format;
			$current_settings['tax_enabled']        = $tax_enabled;
			$current_settings['tax_label']          = $tax_label;
			$current_settings['tax_rate']           = round( $tax_rate, 4 );
			$current_settings['tax_prices_include'] = $tax_prices_include;
			$current_settings['tax_show_breakdown'] = $tax_show_breakdown;
			$current_settings['tax_hint_include']   = $tax_hint_include;
			$current_settings['tax_hint_exclude']   = $tax_hint_exclude;
			$current_settings['booking_consent_enabled']      = $booking_consent_enabled;
			$current_settings['booking_consent_required']     = $booking_consent_required;
			$current_settings['booking_consent_text']         = $booking_consent_text;
			$current_settings['booking_consent_privacy_page_id'] = $booking_consent_privacy_page_id;
			$current_settings['booking_consent_terms_page_id']   = $booking_consent_terms_page_id;
			$current_settings['booking_consent_privacy_url']  = $booking_consent_privacy_url;
			$current_settings['booking_consent_terms_url']    = $booking_consent_terms_url;
			update_option( 'litecal_settings', $current_settings );
			$appearance_current = get_option( 'litecal_appearance', array() );
			$accent             = sanitize_hex_color( wp_unslash( $_POST['accent'] ?? '#083a53' ) );
			$accent_text        = sanitize_hex_color( wp_unslash( $_POST['accent_text'] ?? '#ffffff' ) );
			update_option(
				'litecal_appearance',
				array(
					'accent'          => $accent ?: '#083a53',
					'accent_text'     => $accent_text ?: '#ffffff',
					'show_powered_by' => ! empty( $_POST['show_powered_by'] ) ? 1 : 0,
				)
			);
			// Sync currency to existing events so front reflects the global setting.
			$events = Events::all();
			foreach ( $events as $evt ) {
				$evt_options = json_decode( $evt->options ?: '[]', true );
				if ( ! is_array( $evt_options ) ) {
					$evt_options = array();
				}
				Events::update(
					$evt->id,
					array(
						'currency' => $currency,
						'options'  => wp_json_encode( $evt_options ),
					)
				);
			}
		} elseif ( $tab === 'seo' ) {
			$current_settings['seo_brand']                = sanitize_text_field( wp_unslash( $_POST['seo_brand'] ?? get_bloginfo( 'name' ) ) );
			$current_settings['seo_fallback_description'] = sanitize_textarea_field( wp_unslash( $_POST['seo_fallback_description'] ?? '' ) );
				$current_settings['seo_default_image']    = esc_url_raw( wp_unslash( $_POST['seo_default_image'] ?? '' ) );
			update_option( 'litecal_settings', $current_settings );
		} elseif ( $tab === 'advanced' ) {
			$asset_mode = sanitize_key( (string) ( $_POST['asset_mode'] ?? 'cdn_fallback' ) );
			if ( ! in_array( $asset_mode, array( 'cdn_fallback', 'local_only' ), true ) ) {
				$asset_mode = 'cdn_fallback';
			}
			$trust_cloudflare_proxy    = ! empty( $_POST['trust_cloudflare_proxy'] ) ? 1 : 0;
			$revoke_caps_on_deactivate = ! empty( $_POST['revoke_caps_on_deactivate'] ) ? 1 : 0;

			$current_settings['asset_mode']                = $asset_mode;
			$current_settings['trust_cloudflare_proxy']    = $trust_cloudflare_proxy;
			$current_settings['roles_allowed']             = array( 'administrator' );
			$current_settings['revoke_caps_on_deactivate'] = $revoke_caps_on_deactivate;
			update_option( 'litecal_settings', $current_settings );
			if ( function_exists( 'litecal_sync_caps' ) ) {
				litecal_sync_caps( array( 'administrator' ) );
			}
		} elseif ( $tab === 'smtp' ) {
			$current_settings['smtp_host']        = sanitize_text_field( wp_unslash( $_POST['smtp_host'] ?? '' ) );
			$current_settings['smtp_port']        = sanitize_text_field( wp_unslash( $_POST['smtp_port'] ?? '' ) );
			$current_settings['smtp_user']        = sanitize_text_field( wp_unslash( $_POST['smtp_user'] ?? '' ) );
			$current_settings['smtp_pass']        = (string) wp_unslash( $_POST['smtp_pass'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Password must be preserved in raw form.
			$current_settings['smtp_encryption']  = sanitize_text_field( wp_unslash( $_POST['smtp_encryption'] ?? 'none' ) );
			$current_settings['email_from_name']  = sanitize_text_field( wp_unslash( $_POST['email_from_name'] ?? get_bloginfo( 'name' ) ) );
			$current_settings['email_from_email'] = sanitize_email( wp_unslash( $_POST['email_from_email'] ?? get_option( 'admin_email' ) ) );
			update_option( 'litecal_settings', $current_settings );
		} elseif ( $tab === 'appearance' ) {
			$appearance_current = get_option( 'litecal_appearance', array() );
			$accent             = sanitize_hex_color( wp_unslash( $_POST['accent'] ?? '#083a53' ) );
			$accent_text        = sanitize_hex_color( wp_unslash( $_POST['accent_text'] ?? '#ffffff' ) );
			update_option(
				'litecal_appearance',
				array(
					'accent'          => $accent ?: '#083a53',
					'accent_text'     => $accent_text ?: '#ffffff',
					'show_powered_by' => ! empty( $_POST['show_powered_by'] ) ? 1 : 0,
				)
			);
		}
		if ( ! empty( $_POST['templates'] ) && is_array( $_POST['templates'] ) ) {
				$raw       = wp_unslash( $_POST['templates'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized per key/value below.
			$map           = array();
			$template_keys = array( 'confirmed', 'cancelled', 'rescheduled', 'updated', 'payment_expired' );
			foreach ( $template_keys as $key ) {
				$entry = $raw[ $key ] ?? array();
				if ( isset( $entry['client_subject'] ) || isset( $entry['client_body'] ) ) {
					$map[ $key . '_client_subject' ] = sanitize_text_field( $entry['client_subject'] ?? '' );
					$map[ $key . '_client_body' ]    = sanitize_textarea_field( $entry['client_body'] ?? '' );
				}
				if ( isset( $entry['team_subject'] ) || isset( $entry['team_body'] ) ) {
					$map[ $key . '_team_subject' ] = sanitize_text_field( $entry['team_subject'] ?? '' );
					$map[ $key . '_team_body' ]    = sanitize_textarea_field( $entry['team_body'] ?? '' );
				}
			}
			$current = get_option( 'litecal_email_templates', array() );
			foreach ( array( 'created', 'payment_failed' ) as $legacy_key ) {
				unset(
					$current[ $legacy_key . '_client_subject' ],
					$current[ $legacy_key . '_client_body' ],
					$current[ $legacy_key . '_team_subject' ],
					$current[ $legacy_key . '_team_body' ],
					$current[ $legacy_key . '_admin_subject' ],
					$current[ $legacy_key . '_admin_body' ]
				);
			}
				unset(
					$current['reminder_client_subject'],
					$current['reminder_client_body'],
					$current['reminder_team_subject'],
					$current['reminder_team_body']
				);
			if ( $map ) {
				$current = array_merge( $current, $map );
			}
			update_option( 'litecal_email_templates', $current );
			$status_flags = get_option( 'litecal_email_template_status', array() );
			unset(
				$status_flags['created_client'],
				$status_flags['created_team'],
				$status_flags['payment_failed_client'],
				$status_flags['payment_failed_team']
			);
			update_option( 'litecal_email_template_status', $status_flags );
		}
		self::flash_notice( esc_html__( 'Ajustes guardados.', 'agenda-lite' ), 'success' );
		$tab = sanitize_text_field( wp_unslash( $_POST['tab'] ?? 'smtp' ) );
		wp_safe_redirect( Helpers::admin_url( 'settings' ) . '&tab=' . $tab );
		exit;
	}
}
