<?php
/**
 * Availability calculations and slot resolution.
 *
 * @package LiteCal
 */

namespace LiteCal\Core;

// phpcs:disable Squiz.Commenting,WordPress.NamingConventions.ValidVariableName -- Project style preference: keep concise docs and legacy variable names without functional impact.

// phpcs:disable WordPress.PHP.YodaConditions.NotYoda,Universal.Operators.DisallowShortTernary.Found -- Project style preference; no functional impact.

use LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uses trusted $wpdb->prefix table names and prepares dynamic values where needed.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Availability lookups query internal plugin tables.

class Availability {

	private static function debug_log( $message, array $context = array() ) {
		$settings = get_option( 'litecal_settings', array() );
		$enabled  = ( is_array( $settings ) && ! empty( $settings['debug'] ) )
			|| ( defined( 'LITECAL_AVAILABILITY_DEBUG' ) && LITECAL_AVAILABILITY_DEBUG );
		$enabled  = (bool) apply_filters( 'litecal_debug_availability', $enabled, $message, $context );
		if ( ! $enabled || ! defined( 'WP_DEBUG_LOG' ) || ! WP_DEBUG_LOG || ! function_exists( 'error_log' ) ) {
			return;
		}
		$safe_context = array();
		foreach ( $context as $key => $value ) {
			if ( is_array( $value ) || is_object( $value ) ) {
				continue;
			}
			$safe_key = sanitize_key( (string) $key );
			if ( '' === $safe_key ) {
				continue;
			}
			$safe_context[ $safe_key ] = sanitize_text_field( (string) $value );
		}
		$line = '[AgendaLite][availability] ' . sanitize_text_field( (string) $message );
		if ( ! empty( $safe_context ) ) {
			$json = wp_json_encode( $safe_context );
			if ( is_string( $json ) && '' !== $json ) {
				$line .= ' ' . $json;
			}
		}
		error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Availability diagnostics are opt-in and sanitized.
	}

	public static function get_slots( $event, $employee_id, $date, $exclude_booking_id = 0, $step_override_minutes = 0 ) {
		$context = self::resolve_schedule_context( $event, $employee_id );
		$ranges  = self::get_ranges( $event, $employee_id, $date, $context );
		if ( ! $ranges ) {
			return array();
		}

		$options = json_decode( $event->options ?: '[]', true );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		$notice_hours         = max( 0, (int) ( $options['notice_hours'] ?? 0 ) );
		$gap_between_bookings = self::resolve_gap_minutes( $event, $options );

		$tz = $context['timezone'];

		$duration           = max( 1, (int) $event->duration );
		$default_step       = $duration + $gap_between_bookings;
		$step_override      = max( 0, (int) $step_override_minutes );
		$step               = $step_override > 0 ? $step_override : $default_step;
		$step               = max( 1, $step );
		$bookings           = Bookings::by_date( $event->id, $employee_id, $date, $exclude_booking_id );
		$event_employees    = Events::employees( (int) $event->id );
		$apply_google_busy  = self::should_apply_google_busy( $employee_id, $event_employees );
		$google_busy_ranges = array();
		if (
			$apply_google_busy
			&& class_exists( GoogleCalendarModule::class )
			&& is_callable( array( GoogleCalendarModule::class, 'get_busy_ranges_for_date' ) )
		) {
			$google_busy_ranges = GoogleCalendarModule::get_busy_ranges_for_date( $date, (int) $employee_id );
		}
		$now_ts             = ( new \DateTimeImmutable( 'now', $tz ) )->getTimestamp();
		$min_notice_ts      = $notice_hours > 0 ? ( $now_ts + ( $notice_hours * 3600 ) ) : $now_ts;
		$time_blocks        = self::time_blocks_for_date( $employee_id, $date, $tz );

		$limit_reached = false;
		$debug_reasons = array();

		$slots = array();
		foreach ( $ranges as $range ) {
			$range_modality = $range['modality'] ?? '';
			$start_dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $date . ' ' . $range['start'], $tz );
			$end_dt   = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $date . ' ' . $range['end'], $tz );
			if ( ! $start_dt || ! $end_dt ) {
				continue;
			}
			$start  = $start_dt->getTimestamp();
			$end    = $end_dt->getTimestamp();
			$cursor = $start;
			while ( true ) {
				$slot_start          = $cursor;
				$slot_end            = $slot_start + ( $duration * 60 );
				$slot_window_start   = $slot_start;
				$slot_window_end     = $slot_end;
				$slot_gap_window_end = $slot_end + ( $gap_between_bookings * 60 );
				if ( $slot_window_end > $end ) {
					break;
				}

				$status = 'available';
				if ( $limit_reached ) {
					$status = 'unavailable';
					$debug_reasons[] = wp_date( 'H:i', $slot_start, $tz ) . '=limit_reached';
				} elseif ( $slot_start < $min_notice_ts ) {
					$status = 'unavailable';
					$debug_reasons[] = wp_date( 'H:i', $slot_start, $tz ) . '=notice_window';
				} elseif ( self::overlaps_time_block( $slot_window_start, $slot_window_end, $time_blocks, $tz, $debug_reasons ) ) {
					$status = 'unavailable';
				}
				foreach ( $bookings as $booking ) {
					$b_start_dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', (string) $booking->start_datetime, $tz );
					$b_end_dt   = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', (string) $booking->end_datetime, $tz );
					if ( ! $b_start_dt || ! $b_end_dt ) {
						continue;
					}
					$b_start             = $b_start_dt->getTimestamp();
					$b_end               = $b_end_dt->getTimestamp();
					if ( $b_end <= $b_start ) {
						$b_end += DAY_IN_SECONDS;
					}
					$booking_gap_between = $gap_between_bookings;
					if ( ! empty( $booking->snapshot ) ) {
						$snapshot = Bookings::decode_snapshot( $booking );
						if ( is_array( $snapshot ) ) {
							if ( array_key_exists( 'gap_between_bookings', (array) ( $snapshot['event'] ?? array() ) ) ) {
								$booking_gap_between = max( 0, (int) ( $snapshot['event']['gap_between_bookings'] ?? 0 ) );
							} else {
								$booking_gap_between = max(
									0,
									(int) ( $snapshot['event']['buffer_before'] ?? 0 ),
									(int) ( $snapshot['event']['buffer_after'] ?? 0 )
								);
							}
						}
					}
					$b_window_start = $b_start;
					$b_window_end   = $b_end + ( $booking_gap_between * 60 );
					$overlap        = self::overlaps( $slot_window_start, $slot_gap_window_end, $b_window_start, $b_window_end );
					if ( $overlap ) {
						// Legacy cancelled aliases and expired/deleted rows must not keep slots blocked.
						if ( in_array( $booking->status, array( 'cancelled', 'canceled', 'deleted', 'expired' ), true ) ) {
							continue;
						}
						$status = 'unavailable';
						$debug_reasons[] = wp_date( 'H:i', $slot_start, $tz ) . '=booking:' . sanitize_key( (string) $booking->status ) . ':' . sanitize_text_field( (string) $booking->start_datetime ) . '->' . sanitize_text_field( (string) $booking->end_datetime );
						break;
					}
				}
				if ( $status === 'available' && ! empty( $google_busy_ranges ) ) {
					foreach ( $google_busy_ranges as $busy_range ) {
						$busy_start = (int) ( $busy_range['start'] ?? 0 );
						$busy_end   = (int) ( $busy_range['end'] ?? 0 );
						if ( $busy_end <= $busy_start ) {
							continue;
						}
						if ( self::overlaps( $slot_window_start, $slot_window_end, $busy_start, $busy_end ) ) {
							$status = 'unavailable';
							$debug_reasons[] = wp_date( 'H:i', $slot_start, $tz ) . '=google_busy:' . wp_date( 'H:i', $busy_start, $tz ) . '->' . wp_date( 'H:i', $busy_end, $tz );
							break;
						}
					}
				}
				$slot_entry = array(
					'start'  => wp_date( 'H:i', $slot_start, $tz ),
					'end'    => wp_date( 'H:i', $slot_end, $tz ),
					'status' => $status,
				);
				if ( $range_modality !== '' ) {
					$slot_entry['modality'] = $range_modality;
				}
				$slots[] = $slot_entry;

				$cursor += ( $step * 60 );
			}
		}

		$slot_debug_enabled = ( defined( 'LITECAL_SLOT_DIAGNOSTICS' ) && LITECAL_SLOT_DIAGNOSTICS );
		$slot_debug_enabled = (bool) apply_filters( 'litecal_slot_diagnostics_enabled', $slot_debug_enabled, $event, $employee_id, $date );
		if ( $slot_debug_enabled && ! empty( $debug_reasons ) ) {
			$debug_reasons = array_values( array_unique( array_filter( array_map( 'strval', $debug_reasons ) ) ) );
			self::debug_log(
				'slot_diagnostics',
				array(
					'eventid'      => (int) ( $event->id ?? 0 ),
					'employeeid'   => (int) $employee_id,
					'date'         => $date,
					'reasons'      => implode( ' | ', array_slice( $debug_reasons, 0, 18 ) ),
					'bookingcount' => count( (array) $bookings ),
					'googlebusy'   => count( (array) $google_busy_ranges ),
					'timeblocks'   => count( (array) $time_blocks ),
				)
			);
		}

		return self::filter_overlapping_available_slots( self::sort_slots_by_start( self::dedupe_slots( $slots ) ), $duration + $gap_between_bookings );
	}

	public static function resolve_gap_minutes( $event, $options = null ) {
		if ( ! is_array( $options ) ) {
			$options = json_decode( $event->options ?: '[]', true );
			if ( ! is_array( $options ) ) {
				$options = array();
			}
		}
		if ( array_key_exists( 'gap_between_bookings', $options ) ) {
			return max( 0, (int) $options['gap_between_bookings'] );
		}
		return max( 0, (int) ( $event->buffer_before ?? 0 ), (int) ( $event->buffer_after ?? 0 ) );
	}

	public static function resolve_timezone( $event, $employee_id = 0 ) {
		$context = self::resolve_schedule_context( $event, $employee_id );
		return $context['timezone'];
	}

	private static function get_ranges( $event, $employee_id, $date, $context = null ) {
		if ( ! is_array( $context ) ) {
			$context = self::resolve_schedule_context( $event, $employee_id );
		}
		$tz          = $context['timezone'];
		$date_obj    = \DateTimeImmutable::createFromFormat( 'Y-m-d', $date, $tz );
		$fallback_ts = strtotime( (string) $date );
		$day         = $date_obj ? (int) $date_obj->format( 'N' ) : (int) wp_date( 'N', $fallback_ts, $tz );
		$schedules   = $context['schedules'];
		$schedule_id = $context['schedule_id'];
		$schedule    = is_array( $schedules[ $schedule_id ] ?? null ) ? $schedules[ $schedule_id ] : array();
		$ranges      = array();
		$modalities  = is_array( $schedule['modalities'] ?? null ) ? $schedule['modalities'] : array();
		$day_modality = sanitize_key( (string) ( $modalities[ $day ] ?? '' ) );
		$service_modes = Helpers::service_location_modes( $event, true, defined( 'LITECAL_PRO_PATH' ) );
		$service_has_presencial = in_array( 'presencial', $service_modes, true );
		$service_has_virtual    = count(
			array_filter(
				$service_modes,
				static function ( $mode ) {
					return 'presencial' !== $mode;
				}
			)
		) > 0;

		$base_modality_allowed = true;
		if ( 'presencial' === $day_modality && ! $service_has_presencial ) {
			$base_modality_allowed = false;
		}
		if ( 'virtual' === $day_modality && ! $service_has_virtual ) {
			$base_modality_allowed = false;
		}

		if ( $base_modality_allowed && ! empty( $schedule['days'][ $day ] ) && is_array( $schedule['days'][ $day ] ) ) {
			foreach ( $schedule['days'][ $day ] as $range ) {
				$start = self::normalize_time_hhmm( $range['start'] ?? '' );
				$end   = self::normalize_time_hhmm( $range['end'] ?? '' );
				if ( $start === '' || $end === '' ) {
					continue;
				}
				if ( self::time_hhmm_to_minutes( $start ) >= self::time_hhmm_to_minutes( $end ) ) {
					continue;
				}
				$ranges[] = array(
					'start'    => $start,
					'end'      => $end,
					'modality' => $day_modality,
				);
			}
		}

		// Backward compatibility: when legacy schedules saved only bounds + breaks.
		if ( $base_modality_allowed && empty( $ranges ) && ! empty( $schedule['bounds'][ $day ] ) && is_array( $schedule['bounds'][ $day ] ) ) {
			$bound_start = self::normalize_time_hhmm( $schedule['bounds'][ $day ]['start'] ?? '' );
			$bound_end   = self::normalize_time_hhmm( $schedule['bounds'][ $day ]['end'] ?? '' );
			if ( $bound_start !== '' && $bound_end !== '' && self::time_hhmm_to_minutes( $bound_start ) < self::time_hhmm_to_minutes( $bound_end ) ) {
				$ranges[] = array(
					'start'    => $bound_start,
					'end'      => $bound_end,
					'modality' => $day_modality,
				);
			}
		}

		if ( $base_modality_allowed ) {
			$break_start = self::normalize_time_hhmm( $schedule['breaks'][ $day ]['start'] ?? '' );
			$break_end   = self::normalize_time_hhmm( $schedule['breaks'][ $day ]['end'] ?? '' );
			if ( $break_start !== '' && $break_end !== '' && self::time_hhmm_to_minutes( $break_start ) < self::time_hhmm_to_minutes( $break_end ) ) {
				$ranges = self::apply_break_to_ranges( $ranges, $break_start, $break_end );
			}
		}

		foreach ( self::extra_time_ranges_for_date( $employee_id, $date, max( 1, (int) ( $event->duration ?? 0 ) ), (int) ( $event->id ?? 0 ) ) as $extra_range ) {
			$extra_start = self::normalize_time_hhmm( $extra_range['start'] ?? '' );
			$extra_end   = self::normalize_time_hhmm( $extra_range['end'] ?? '' );
			if ( $extra_start === '' || $extra_end === '' || self::time_hhmm_to_minutes( $extra_start ) >= self::time_hhmm_to_minutes( $extra_end ) ) {
				continue;
			}
			$ranges[] = array(
				'start'    => $extra_start,
				'end'      => $extra_end,
				'modality' => $day_modality,
			);
		}

		if ( empty( $ranges ) ) {
			return array();
		}

		return array_map(
			function ( $range ) {
				$mapped = array(
					'start' => $range['start'] . ':00',
					'end'   => $range['end'] . ':00',
				);
				if ( ! empty( $range['modality'] ) ) {
					$mapped['modality'] = $range['modality'];
				}
				return $mapped;
			},
			$ranges
		);
	}

	private static function normalize_time_hhmm( $value ) {
		$value = trim( (string) $value );
		if ( '24:00' === $value || '24:00:00' === $value ) {
			return '24:00';
		}
		if ( preg_match( '/^\d{2}:\d{2}$/', $value ) ) {
			return $value;
		}
		if ( preg_match( '/^\d{2}:\d{2}:\d{2}$/', $value ) ) {
			return substr( $value, 0, 5 );
		}
		return '';
	}

	private static function time_hhmm_to_minutes( $value ) {
		$parts = explode( ':', (string) $value );
		if ( count( $parts ) < 2 ) {
			return -1;
		}
		$hours   = (int) $parts[0];
		$minutes = (int) $parts[1];
		if ( 24 === $hours && 0 === $minutes ) {
			return 1440;
		}
		if ( $hours < 0 || $hours > 23 || $minutes < 0 || $minutes > 59 ) {
			return -1;
		}
		return ( $hours * 60 ) + $minutes;
	}

	private static function apply_break_to_ranges( $ranges, $break_start, $break_end ) {
		$break_start_minutes = self::time_hhmm_to_minutes( $break_start );
		$break_end_minutes   = self::time_hhmm_to_minutes( $break_end );
		if ( $break_start_minutes < 0 || $break_end_minutes < 0 || $break_start_minutes >= $break_end_minutes ) {
			return (array) $ranges;
		}
		$result = array();
		foreach ( (array) $ranges as $range ) {
			$range_start = self::normalize_time_hhmm( $range['start'] ?? '' );
			$range_end   = self::normalize_time_hhmm( $range['end'] ?? '' );
			if ( $range_start === '' || $range_end === '' ) {
				continue;
			}
			$range_start_minutes = self::time_hhmm_to_minutes( $range_start );
			$range_end_minutes   = self::time_hhmm_to_minutes( $range_end );
			if ( $range_start_minutes < 0 || $range_end_minutes < 0 || $range_start_minutes >= $range_end_minutes ) {
				continue;
			}

			$range_modality = $range['modality'] ?? '';

			// No overlap with break: keep original range.
			if ( $break_end_minutes <= $range_start_minutes || $break_start_minutes >= $range_end_minutes ) {
				$kept = array(
					'start' => $range_start,
					'end'   => $range_end,
				);
				if ( $range_modality !== '' ) {
					$kept['modality'] = $range_modality;
				}
				$result[] = $kept;
				continue;
			}

			if ( $range_start_minutes < $break_start_minutes ) {
				$before = array(
					'start' => $range_start,
					'end'   => $break_start,
				);
				if ( $range_modality !== '' ) {
					$before['modality'] = $range_modality;
				}
				$result[] = $before;
			}
			if ( $break_end_minutes < $range_end_minutes ) {
				$after = array(
					'start' => $break_end,
					'end'   => $range_end,
				);
				if ( $range_modality !== '' ) {
					$after['modality'] = $range_modality;
				}
				$result[] = $after;
			}
		}
		return $result;
	}

	private static function resolve_schedule_context( $event, $employee_id = 0 ) {
		$schedules   = get_option( 'litecal_schedules', array() );
		$default_id  = (string) get_option( 'litecal_default_schedule', 'default' );
		$schedule_id = $default_id;
		$options     = json_decode( $event->options ?: '[]', true );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		$employee_schedule_id = '';
		if ( (int) $employee_id > 0 ) {
			$employee = Employees::get( (int) $employee_id );
			if ( $employee ) {
				$employee_schedule_id = sanitize_text_field( (string) ( $employee->schedule_id ?? '' ) );
			}
		}
		$legacy_schedule_id = '';
		if ( ! empty( $event->availability_override ) ) {
			$legacy_schedule_id = sanitize_text_field( (string) ( $options['schedule_id'] ?? '' ) );
		}
		if ( $employee_schedule_id !== '' && isset( $schedules[ $employee_schedule_id ] ) ) {
			$schedule_id = $employee_schedule_id;
		} elseif ( $legacy_schedule_id !== '' && isset( $schedules[ $legacy_schedule_id ] ) ) {
			$schedule_id = $legacy_schedule_id;
		} elseif ( ! isset( $schedules[ $schedule_id ] ) ) {
			$schedule_id = array_key_first( $schedules ) ?: $default_id;
		}
		$tz      = wp_timezone();
		$tz_name = Helpers::resolve_schedule_timezone_name( $schedules[ $schedule_id ]['timezone'] ?? '' );
		if ( $tz_name !== '' ) {
			try {
				$tz = new \DateTimeZone( $tz_name );
			} catch ( \Throwable $e ) {
				$tz = wp_timezone();
			}
		}

		return array(
			'schedule_id' => $schedule_id,
			'schedules'   => is_array( $schedules ) ? $schedules : array(),
			'timezone'    => $tz,
			'legacy_id'   => $legacy_schedule_id,
		);
	}

	private static function time_blocks_for_date( $employee_id, $date, $tz ) {
		global $wpdb;
		$table = $wpdb->prefix . 'litecal_time_blocks';
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT block_date, start_time, end_time
				FROM {$table}
				WHERE ((scope = 'employee' AND scope_id = %d) OR scope = 'global')
				  AND block_date = %s
				  AND type = 'bloqueo'
				ORDER BY start_time ASC, end_time ASC",
				(int) $employee_id,
				$date
			)
		);

		$blocks = array();
		foreach ( (array) $rows as $row ) {
			$start_time = self::normalize_time_hhmm( (string) ( $row->start_time ?? '' ) );
			$end_time   = self::normalize_time_hhmm( (string) ( $row->end_time ?? '' ) );
			if ( $start_time === '' || $end_time === '' ) {
				continue;
			}
			$start_dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $date . ' ' . $start_time . ':00', $tz );
			$end_dt   = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $date . ' ' . $end_time . ':00', $tz );
			if ( ! $start_dt || ! $end_dt ) {
				continue;
			}
			$start_ts = $start_dt->getTimestamp();
			$end_ts   = $end_dt->getTimestamp();
			if ( $end_ts <= $start_ts ) {
				continue;
			}
			$blocks[] = array(
				'start'      => $start_ts,
				'end'        => $end_ts,
				'start_hhmm' => $start_time,
				'end_hhmm'   => $end_time,
			);
		}

		return $blocks;
	}

	private static function extra_time_ranges_for_date( $employee_id, $date, $duration_minutes = 0, $event_id = 0 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'litecal_time_blocks';
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT start_time, end_time, event_id
				FROM {$table}
				WHERE ((scope = 'employee' AND scope_id = %d) OR scope = 'global')
				  AND block_date = %s
				  AND type = 'sobrecupo'
				  AND (event_id IS NULL OR event_id = %d)
				ORDER BY start_time ASC, end_time ASC",
				(int) $employee_id,
				$date,
				(int) $event_id
			)
		);

		$ranges = array();
		foreach ( (array) $rows as $row ) {
			$start_time    = self::normalize_time_hhmm( (string) ( $row->start_time ?? '' ) );
			$end_time      = self::normalize_time_hhmm( (string) ( $row->end_time ?? '' ) );
			$row_event_id  = (int) ( $row->event_id ?? 0 );
			$start_minutes = self::time_hhmm_to_minutes( $start_time );
			$end_minutes   = self::time_hhmm_to_minutes( $end_time );
			if ( $start_time === '' || $end_time === '' || $start_minutes < 0 || $end_minutes < 0 || $start_minutes >= $end_minutes ) {
				continue;
			}
			$required_end_minutes = $start_minutes + max( 1, (int) $duration_minutes );
			if ( $row_event_id > 0 ) {
				if ( $required_end_minutes > 1440 ) {
					continue;
				}
				$end_minutes = $required_end_minutes;
				$end_time    = $end_minutes >= 1440 ? '24:00' : sprintf( '%02d:%02d', (int) floor( $end_minutes / 60 ), (int) ( $end_minutes % 60 ) );
			} elseif ( $required_end_minutes > $end_minutes ) {
				if ( $required_end_minutes > 1440 ) {
					continue;
				}
				$end_minutes = $required_end_minutes;
				$end_time    = $end_minutes >= 1440 ? '24:00' : sprintf( '%02d:%02d', (int) floor( $end_minutes / 60 ), (int) ( $end_minutes % 60 ) );
			}
			$ranges[] = array(
				'start' => $start_time,
				'end'   => $end_time,
			);
		}
		return $ranges;
	}

	private static function overlaps_time_block( $slot_start, $slot_end, array $time_blocks, $tz, array &$debug_reasons ) {
		foreach ( $time_blocks as $block ) {
			$block_start = (int) ( $block['start'] ?? 0 );
			$block_end   = (int) ( $block['end'] ?? 0 );
			if ( $block_end <= $block_start ) {
				continue;
			}
			if ( self::overlaps( $slot_start, $slot_end, $block_start, $block_end ) ) {
				$debug_reasons[] = wp_date( 'H:i', $slot_start, $tz ) . '=time_block:' . wp_date( 'H:i', $block_start, $tz ) . '->' . wp_date( 'H:i', $block_end, $tz );
				return true;
			}
		}
		return false;
	}

	private static function dedupe_slots( array $slots ) {
		$by_start = array();
		$order    = array();
		foreach ( $slots as $slot ) {
			if ( ! is_array( $slot ) ) {
				continue;
			}
			$start = (string) ( $slot['start'] ?? '' );
			if ( '' === $start ) {
				continue;
			}
			if ( ! isset( $by_start[ $start ] ) ) {
				$by_start[ $start ] = $slot;
				$order[]            = $start;
				continue;
			}
			$current_status = (string) ( $by_start[ $start ]['status'] ?? '' );
			$next_status    = (string) ( $slot['status'] ?? '' );
			if ( 'available' !== $next_status || 'available' !== $current_status ) {
				$by_start[ $start ]['status'] = 'available' === $current_status ? $next_status : $current_status;
			}
		}
		$result = array();
		foreach ( $order as $start ) {
			$result[] = $by_start[ $start ];
		}
		return $result;
	}

	private static function filter_overlapping_available_slots( array $slots, $window_minutes ) {
		$window_minutes = max( 1, (int) $window_minutes );
		$next_available_start = -1;
		$result = array();
		foreach ( $slots as $slot ) {
			if ( ! is_array( $slot ) ) {
				continue;
			}
			$status = (string) ( $slot['status'] ?? '' );
			$start_minutes = self::time_hhmm_to_minutes( (string) ( $slot['start'] ?? '' ) );
			if ( 'available' === $status && $start_minutes >= 0 ) {
				if ( $start_minutes < $next_available_start ) {
					continue;
				}
				$next_available_start = $start_minutes + $window_minutes;
			}
			$result[] = $slot;
		}
		return $result;
	}

	private static function sort_slots_by_start( array $slots ) {
		usort(
			$slots,
			static function ( $left, $right ) {
				$left_minutes  = self::time_hhmm_to_minutes( (string) ( $left['start'] ?? '' ) );
				$right_minutes = self::time_hhmm_to_minutes( (string) ( $right['start'] ?? '' ) );
				if ( $left_minutes === $right_minutes ) {
					return 0;
				}
				return $left_minutes < $right_minutes ? -1 : 1;
			}
		);
		return $slots;
	}

	private static function is_double_booked( $employee_id, $start_ts, $end_ts ) {
		if ( empty( $employee_id ) ) {
			return false;
		}
		$start = wp_date( 'Y-m-d H:i:s', $start_ts, wp_timezone() );
		$end   = wp_date( 'Y-m-d H:i:s', $end_ts, wp_timezone() );
		return Bookings::exists_overlap( $employee_id, $start, $end );
	}

	private static function overlaps( $a_start, $a_end, $b_start, $b_end ) {
		return $a_start < $b_end && $a_end > $b_start;
	}

	private static function should_apply_google_busy( $employee_id, $event_employees ) {
		// Cuando hay selección explícita de profesional y el sitio tiene más de un integrante,
		// no usamos "busy" global de Google Calendar para no mezclar bloqueos entre profesionals.
		if ( (int) $employee_id > 0 ) {
			$all_employees = Employees::all();
			$active_count  = 0;
			foreach ( (array) $all_employees as $employee ) {
				$status = sanitize_key( (string) ( $employee->status ?? 'active' ) );
				if ( $status !== 'inactive' ) {
					++$active_count;
				}
			}
			if ( $active_count > 1 ) {
				return false;
			}
		}
		return count( (array) $event_employees ) <= 1;
	}
}
