<?php
/**
 * Booking abuse guard support helpers.
 *
 * @package LiteCal
 */

namespace LiteCal\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.
// phpcs:disable WordPress.WP.I18n.MissingTranslatorsComment -- Placeholder copy is contextual in abuse-guard feedback.

use LiteCal\Core\Bookings;

class AbuseGuardService {

	private const BOOKING_ABUSE_CODE_TTL = 900; // 15 minutes.
	private const BOOKING_ABUSE_LINK_TTL = 2592000; // 30 days.

	private static function current_ts() {
		return (int) current_datetime()->getTimestamp();
	}

	public static function booking_abuse_option_name( $scope, $key ) {
		return 'litecal_booking_abuse_' . sanitize_key( (string) $scope ) . '_' . md5( (string) $key );
	}

	public static function booking_abuse_link_option_name( $email_key ) {
		return 'litecal_booking_abuse_link_' . md5( (string) $email_key );
	}

	public static function booking_abuse_unlock_option_name( $email_key ) {
		return 'litecal_booking_abuse_unlock_' . md5( (string) $email_key );
	}

	public static function booking_abuse_manual_blocks_option_name() {
		return 'litecal_booking_abuse_manual_blocks';
	}

	public static function booking_abuse_manual_blocked_keys() {
		$stored = get_option( self::booking_abuse_manual_blocks_option_name(), array() );
		if ( is_string( $stored ) ) {
			$stored = array_filter( explode( ',', $stored ) );
		}
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$normalized = array();
		foreach ( $stored as $email ) {
			$key = Bookings::normalize_email_key( $email );
			if ( $key !== '' ) {
				$normalized[] = $key;
			}
		}
		return array_values( array_unique( $normalized ) );
	}

	public static function booking_abuse_is_manually_blocked_email( $email ) {
		$email_key = Bookings::normalize_email_key( $email );
		if ( $email_key === '' ) {
			return false;
		}
		return in_array( $email_key, self::booking_abuse_manual_blocked_keys(), true );
	}

	public static function booking_abuse_set_manual_block_for_email( $email, $blocked = true ) {
		$email_key = Bookings::normalize_email_key( $email );
		if ( $email_key === '' ) {
			return false;
		}
		$blocked = ! empty( $blocked );
		$list    = self::booking_abuse_manual_blocked_keys();
		$exists  = in_array( $email_key, $list, true );
		$changed = false;
		if ( $blocked && ! $exists ) {
			$list[]  = $email_key;
			$changed = true;
		}
		if ( ! $blocked && $exists ) {
			$list    = array_values( array_diff( $list, array( $email_key ) ) );
			$changed = true;
		}
		if ( ! $changed ) {
			return true;
		}
		update_option( self::booking_abuse_manual_blocks_option_name(), array_values( array_unique( $list ) ), false );
		Bookings::bump_cache_version();
		return true;
	}

	public static function booking_abuse_phone_key( $phone ) {
		$phone = preg_replace( '/[^\d\+]/', '', (string) $phone );
		if ( ! is_string( $phone ) || $phone === '' ) {
			return '';
		}
		if ( strpos( $phone, '00' ) === 0 ) {
			$phone = '+' . substr( $phone, 2 );
		}
		if ( strpos( $phone, '+' ) === false ) {
			$phone = '+' . ltrim( $phone, '+' );
		}
		return sanitize_text_field( $phone );
	}

	public static function booking_abuse_device_key( $device_id ) {
		$device_id = strtolower( preg_replace( '/[^a-zA-Z0-9\-_]/', '', (string) $device_id ) );
		if ( ! is_string( $device_id ) ) {
			return '';
		}
		$device_id = trim( $device_id );
		if ( $device_id === '' ) {
			return '';
		}
		return substr( $device_id, 0, 96 );
	}

	public static function booking_abuse_ua_key( $user_agent ) {
		$user_agent = sanitize_text_field( strtolower( trim( preg_replace( '/\s+/', ' ', (string) $user_agent ) ) ) );
		if ( ! is_string( $user_agent ) || $user_agent === '' ) {
			return '';
		}
		return hash( 'sha256', substr( $user_agent, 0, 255 ) );
	}

	public static function booking_abuse_ip_prefix( $ip ) {
		$ip = sanitize_text_field( (string) $ip );
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return '';
		}
		$packed = @inet_pton( $ip );
		if ( $packed === false ) {
			return '';
		}
		if ( strlen( $packed ) === 4 ) {
			$parts = unpack( 'C4', $packed );
			if ( ! is_array( $parts ) || count( $parts ) < 3 ) {
				return '';
			}
			return sprintf( '%d.%d.%d.0/24', (int) $parts[1], (int) $parts[2], (int) $parts[3] );
		}
		if ( strlen( $packed ) === 16 ) {
			$hex = bin2hex( substr( $packed, 0, 8 ) );
			return substr( $hex, 0, 4 ) . ':' . substr( $hex, 4, 4 ) . ':' . substr( $hex, 8, 4 ) . ':' . substr( $hex, 12, 4 ) . '::/64';
		}
		return '';
	}

	public static function booking_abuse_signals( $email, $phone = '', $device_id = '', $ip = '', $user_agent = '' ) {
		$ip        = sanitize_text_field( (string) $ip );
		$ip_prefix = '';
		if ( strpos( $ip, '/' ) !== false ) {
			$ip_prefix = $ip;
		} else {
			$ip_prefix = self::booking_abuse_ip_prefix( $ip );
		}
		$ua_key  = self::booking_abuse_ua_key( $user_agent );
		$signals = array(
			'email'     => Bookings::normalize_email_key( $email ),
			'phone'     => self::booking_abuse_phone_key( $phone ),
			'device'    => self::booking_abuse_device_key( $device_id ),
			'ip_prefix' => $ip_prefix,
			'ua'        => $ua_key,
			'network'   => ( $ip_prefix !== '' && $ua_key !== '' )
				? hash( 'sha256', 'ip:' . $ip_prefix . '|ua:' . $ua_key )
				: '',
		);
		$signals['subject'] = self::booking_abuse_subject_key( $signals );
		return $signals;
	}

	public static function booking_abuse_subject_key( array $signals ) {
		$subject_parts = array();
		$has_strong    = ( $signals['phone'] !== '' || $signals['device'] !== '' );
		if ( $has_strong ) {
			if ( $signals['phone'] !== '' ) {
				$subject_parts[] = 'phone:' . $signals['phone'];
			}
			if ( $signals['device'] !== '' ) {
				$subject_parts[] = 'device:' . $signals['device'];
			}
			if ( $signals['network'] !== '' ) {
				$subject_parts[] = 'network:' . $signals['network'];
			}
			if ( $signals['ip_prefix'] !== '' ) {
				$subject_parts[] = 'ip:' . $signals['ip_prefix'];
			}
		} elseif ( $signals['network'] !== '' ) {
			$subject_parts[] = 'network:' . $signals['network'];
			$subject_parts[] = 'ip:' . $signals['ip_prefix'];
		} elseif ( $signals['email'] !== '' ) {
			$subject_parts[] = 'email:' . $signals['email'];
		} elseif ( $signals['ip_prefix'] !== '' ) {
			$subject_parts[] = 'ip:' . $signals['ip_prefix'];
		}
		return $subject_parts ? hash( 'sha256', implode( '|', $subject_parts ) ) : '';
	}

	private static function booking_abuse_signals_from_row( $row, $fallback_email = '' ) {
		$row_snapshot = Bookings::decode_snapshot( $row );
		if ( ! is_array( $row_snapshot ) ) {
			$row_snapshot = array();
		}
		$row_booking = is_array( $row_snapshot['booking'] ?? null ) ? $row_snapshot['booking'] : array();
		$row_email   = Bookings::normalize_email_key( (string) ( $row->abuse_email_key ?? '' ) );
		if ( $row_email === '' ) {
			$row_email = Bookings::normalize_email_key( (string) ( $row->email ?? $fallback_email ) );
		}
		$row_phone = self::booking_abuse_phone_key( (string) ( $row->abuse_phone_key ?? '' ) );
		if ( $row_phone === '' ) {
			$row_phone = self::booking_abuse_phone_key( (string) ( $row->phone ?? '' ) );
		}
		$row_device = self::booking_abuse_device_key( (string) ( $row->abuse_device_key ?? '' ) );
		if ( $row_device === '' ) {
			$row_device = self::booking_abuse_device_key( (string) ( $row_booking['device_id'] ?? '' ) );
		}
		$row_ip_prefix = sanitize_text_field( (string) ( $row->abuse_ip_prefix ?? '' ) );
		if ( $row_ip_prefix === '' ) {
			$row_ip_prefix = sanitize_text_field( (string) ( $row_booking['ip_prefix'] ?? '' ) );
		}
		$row_ua_key = sanitize_text_field( (string) ( $row_booking['ua_key'] ?? '' ) );
		$row_network = sanitize_text_field( (string) ( $row->abuse_network_key ?? '' ) );
		if ( $row_network === '' ) {
			$row_network = sanitize_text_field( (string) ( $row_booking['network_key'] ?? '' ) );
		}
		if ( $row_network === '' && $row_ip_prefix !== '' && $row_ua_key !== '' ) {
			$row_network = hash( 'sha256', 'ip:' . $row_ip_prefix . '|ua:' . $row_ua_key );
		}
		$row_signals = self::booking_abuse_signals( $row_email, $row_phone, $row_device, $row_ip_prefix, $row_ua_key );
		if ( $row_network !== '' ) {
			$row_signals['network'] = $row_network;
		}
		$row_subject = sanitize_text_field( (string) ( $row->abuse_subject_key ?? '' ) );
		$row_signals['subject'] = $row_subject !== '' ? $row_subject : self::booking_abuse_subject_key( $row_signals );
		return $row_signals;
	}

	public static function booking_abuse_identifiers_from_signals( array $signals, $include_subject = true ) {
		$list = array();
		foreach ( array( 'email', 'phone', 'device', 'ip_prefix', 'network' ) as $scope ) {
			$key = sanitize_text_field( (string) ( $signals[ $scope ] ?? '' ) );
			if ( $key !== '' ) {
				$list[] = array(
					'scope' => $scope,
					'key'   => $key,
				);
			}
		}
		if ( $include_subject ) {
			$subject = sanitize_text_field( (string) ( $signals['subject'] ?? '' ) );
			if ( $subject !== '' ) {
				$list[] = array(
					'scope' => 'subject',
					'key'   => $subject,
				);
			}
		}
		return $list;
	}

	public static function booking_abuse_append_identifier( array &$identifiers, $scope, $key ) {
		$scope = sanitize_key( (string) $scope );
		$key   = sanitize_text_field( (string) $key );
		if ( $scope === '' || $key === '' ) {
			return;
		}
		$identifiers[ $scope . '|' . $key ] = array(
			'scope' => $scope,
			'key'   => $key,
		);
	}

	public static function booking_abuse_state( $scope, $key ) {
		$key_name = self::booking_abuse_option_name( $scope, $key );
		$state    = get_option( $key_name, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$codes = array();
		foreach ( (array) ( $state['codes_sent_at'] ?? array() ) as $ts ) {
			$ts = (int) $ts;
			if ( $ts > 0 ) {
				$codes[] = $ts;
			}
		}
		sort( $codes );
		return array(
			'codes_sent_at'       => $codes,
			'active_code_hash'    => sanitize_text_field( (string) ( $state['active_code_hash'] ?? '' ) ),
			'active_code_expires' => max( 0, (int) ( $state['active_code_expires'] ?? 0 ) ),
			'blocked_until'       => max( 0, (int) ( $state['blocked_until'] ?? 0 ) ),
			'blocked_at'          => max( 0, (int) ( $state['blocked_at'] ?? 0 ) ),
			'updated_at'          => max( 0, (int) ( $state['updated_at'] ?? 0 ) ),
		);
	}

	public static function save_booking_abuse_state( $scope, $key, array $state ) {
		$key_name = self::booking_abuse_option_name( $scope, $key );
		if (
			empty( $state['codes_sent_at'] )
			&& empty( $state['active_code_hash'] )
			&& empty( $state['blocked_until'] )
		) {
			delete_option( $key_name );
			return;
		}
		update_option( $key_name, $state, false );
	}

	public static function prune_booking_abuse_state( array $state, $period_hours ) {
		$now            = self::current_ts();
		$period_seconds = max( HOUR_IN_SECONDS, absint( $period_hours ) * HOUR_IN_SECONDS );
		$cutoff         = $now - $period_seconds;
		$codes          = array();
		foreach ( (array) ( $state['codes_sent_at'] ?? array() ) as $sent_at ) {
			$sent_at = (int) $sent_at;
			if ( $sent_at >= $cutoff && $sent_at <= $now ) {
				$codes[] = $sent_at;
			}
		}
		sort( $codes );
		$state['codes_sent_at'] = $codes;
		if ( (int) ( $state['active_code_expires'] ?? 0 ) <= $now ) {
			$state['active_code_hash']    = '';
			$state['active_code_expires'] = 0;
		}
		if ( (int) ( $state['blocked_until'] ?? 0 ) <= $now ) {
			$state['blocked_until'] = 0;
			$state['blocked_at']    = 0;
		}
		$state['updated_at'] = $now;
		return $state;
	}

	public static function booking_abuse_link_state( $email_key ) {
		$email_key = Bookings::normalize_email_key( $email_key );
		if ( $email_key === '' ) {
			return array(
				'updated_at'  => 0,
				'identifiers' => array(),
			);
		}
		$raw = get_option( self::booking_abuse_link_option_name( $email_key ), array() );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}
		$identifiers = array();
		foreach ( (array) ( $raw['identifiers'] ?? array() ) as $scope => $keys ) {
			$scope = sanitize_key( (string) $scope );
			if ( $scope === '' || ! is_array( $keys ) ) {
				continue;
			}
			foreach ( $keys as $key => $ts ) {
				$key = sanitize_text_field( (string) $key );
				$ts  = (int) $ts;
				if ( $key === '' || $ts <= 0 ) {
					continue;
				}
				if ( ! isset( $identifiers[ $scope ] ) ) {
					$identifiers[ $scope ] = array();
				}
				$identifiers[ $scope ][ $key ] = $ts;
			}
		}
		return array(
			'updated_at'  => max( 0, (int) ( $raw['updated_at'] ?? 0 ) ),
			'identifiers' => $identifiers,
		);
	}

	public static function save_booking_abuse_link_state( $email_key, array $state ) {
		$email_key = Bookings::normalize_email_key( $email_key );
		if ( $email_key === '' ) {
			return;
		}
		$opt_name = self::booking_abuse_link_option_name( $email_key );
		if ( empty( $state['identifiers'] ) ) {
			delete_option( $opt_name );
			return;
		}
		update_option( $opt_name, $state, false );
	}

	public static function booking_abuse_remember_identifier_links( $email_key, array $identifiers ) {
		$email_key = Bookings::normalize_email_key( $email_key );
		if ( $email_key === '' || empty( $identifiers ) ) {
			return;
		}
		$now    = self::current_ts();
		$state  = self::booking_abuse_link_state( $email_key );
		$stored = is_array( $state['identifiers'] ?? null ) ? $state['identifiers'] : array();
		foreach ( $identifiers as $identifier ) {
			$scope = sanitize_key( (string) ( $identifier['scope'] ?? '' ) );
			$key   = sanitize_text_field( (string) ( $identifier['key'] ?? '' ) );
			if ( $scope === '' || $key === '' ) {
				continue;
			}
			if ( ! isset( $stored[ $scope ] ) || ! is_array( $stored[ $scope ] ) ) {
				$stored[ $scope ] = array();
			}
			$stored[ $scope ][ $key ] = $now;
		}
		$cutoff = $now - self::BOOKING_ABUSE_LINK_TTL;
		foreach ( $stored as $scope => $keys ) {
			foreach ( $keys as $key => $ts ) {
				if ( (int) $ts < $cutoff ) {
					unset( $stored[ $scope ][ $key ] );
				}
			}
			if ( empty( $stored[ $scope ] ) ) {
				unset( $stored[ $scope ] );
			}
		}
		self::save_booking_abuse_link_state(
			$email_key,
			array(
				'updated_at'  => $now,
				'identifiers' => $stored,
			)
		);
	}

	public static function booking_abuse_code_hash( $code ) {
		return hash_hmac( 'sha256', (string) $code, wp_salt( 'litecal_booking_abuse' ) );
	}

	public static function booking_abuse_unlock_since( $email_key, $period_hours ) {
		$email_key = Bookings::normalize_email_key( $email_key );
		if ( $email_key === '' ) {
			return 0;
		}
		$now    = self::current_ts();
		$period = max( HOUR_IN_SECONDS, absint( $period_hours ) * HOUR_IN_SECONDS );
		$ts     = (int) get_option( self::booking_abuse_unlock_option_name( $email_key ), 0 );
		if ( $ts <= 0 ) {
			return 0;
		}
		if ( ( $ts + $period ) <= $now ) {
			delete_option( self::booking_abuse_unlock_option_name( $email_key ) );
			return 0;
		}
		return $ts;
	}

	public static function booking_abuse_collect_identifiers_for_email( $email_key, $include_history = false ) {
		$email_key = Bookings::normalize_email_key( $email_key );
		if ( $email_key === '' ) {
			return array();
		}
		$identifiers = array();
		$base_list   = self::booking_abuse_identifiers_from_signals(
			self::booking_abuse_signals( $email_key ),
			true
		);
		foreach ( $base_list as $identifier ) {
			self::booking_abuse_append_identifier(
				$identifiers,
				$identifier['scope'] ?? '',
				$identifier['key'] ?? ''
			);
		}

		$link_state = self::booking_abuse_link_state( $email_key );
		foreach ( (array) ( $link_state['identifiers'] ?? array() ) as $scope => $keys ) {
			$scope = sanitize_key( (string) $scope );
			if ( $scope === '' || ! is_array( $keys ) ) {
				continue;
			}
			foreach ( $keys as $key => $ts ) {
				self::booking_abuse_append_identifier( $identifiers, $scope, $key );
			}
		}

		if ( $include_history ) {
			global $wpdb;
			$table              = $wpdb->prefix . 'litecal_bookings';
			$has_signal_columns = Bookings::has_abuse_signal_columns();
			$select_fields      = $has_signal_columns
				? 'email, phone, snapshot, abuse_email_key, abuse_phone_key, abuse_device_key, abuse_ip_prefix, abuse_network_key, abuse_subject_key'
				: 'email, phone, snapshot';
			// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name built from $wpdb->prefix.
			$sql  = "SELECT {$select_fields} FROM {$table} WHERE LOWER(TRIM(email)) = %s ORDER BY id DESC LIMIT 250";
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $email_key ) );
			// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( (array) $rows as $row ) {
				$row_list = self::booking_abuse_identifiers_from_signals(
					self::booking_abuse_signals_from_row( $row, $email_key ),
					true
				);
				foreach ( $row_list as $identifier ) {
					self::booking_abuse_append_identifier(
						$identifiers,
						$identifier['scope'] ?? '',
						$identifier['key'] ?? ''
					);
				}
			}
		}

		return array_values( $identifiers );
	}

	public static function send_booking_abuse_code( $email, $code ) {
		$email = sanitize_email( (string) $email );
		if ( $email === '' ) {
			return false;
		}
		$code_value = preg_replace( '/\D+/', '', (string) $code );
		if ( $code_value === '' ) {
			$code_value = sanitize_text_field( (string) $code );
		}
		$site_name = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$subject   = sprintf(
			/* translators: %s: site name. */
			__( 'Código de verificación para tu reserva en %s', 'agenda-lite' ),
			$site_name
		);
		$body      = ''
			. '<div style="margin:0;padding:32px 16px;background:#f8fafc;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#0f172a;">'
			. '<div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e2e8f0;border-radius:14px;padding:24px 22px;">'
			. '<div style="font-size:20px;line-height:1.3;font-weight:700;text-align:center;margin:0 0 12px;">' . esc_html__( 'Código de verificación', 'agenda-lite' ) . '</div>'
			. '<div style="font-size:14px;line-height:1.5;color:#475569;text-align:center;margin:0 0 16px;">' . esc_html__( 'Ingresa este código para continuar con tu reserva.', 'agenda-lite' ) . '</div>'
			. '<div style="text-align:center;margin:0 0 16px;">'
			. '<div style="display:inline-block;min-width:180px;padding:12px 18px;border:1px dashed #bfdbfe;border-radius:12px;background:#eff6ff;font-size:34px;line-height:1;font-weight:800;letter-spacing:6px;color:#083a53;">' . esc_html( $code_value ) . '</div>'
			. '</div>'
			. '<div style="font-size:13px;line-height:1.5;color:#64748b;text-align:center;margin:0 0 6px;">' . esc_html__( 'Este código vence en 15 minutos.', 'agenda-lite' ) . '</div>'
			. '<div style="font-size:12px;line-height:1.5;color:#94a3b8;text-align:center;margin:0;">' . esc_html__( 'Si no solicitaste esta reserva, puedes ignorar este correo.', 'agenda-lite' ) . '</div>'
			. '</div>'
			. '<div style="max-width:560px;margin:10px auto 0;text-align:center;font-size:11px;color:#94a3b8;">' . esc_html( $site_name ) . '</div>'
			. '</div>';
		return (bool) wp_mail(
			$email,
			$subject,
			$body,
			array( 'Content-Type: text/html; charset=UTF-8' )
		);
	}

	public static function count_recent_bookings_by_signals( array $signals, $period_hours, $since_ts = 0 ) {
		$counts       = array(
			'email'     => 0,
			'phone'     => 0,
			'device'    => 0,
			'ip_prefix' => 0,
			'network'   => 0,
			'subject'   => 0,
		);
		$period_hours = max( 1, absint( $period_hours ) );
		$cutoff_ts    = self::current_ts() - ( $period_hours * HOUR_IN_SECONDS );
		if ( (int) $since_ts > 0 ) {
			$cutoff_ts = max( $cutoff_ts, (int) $since_ts );
		}
		$cutoff      = wp_date( 'Y-m-d H:i:s', $cutoff_ts, wp_timezone() );
		global $wpdb;
		$table              = $wpdb->prefix . 'litecal_bookings';
		$has_signal_columns = Bookings::has_abuse_signal_columns();
		$select_fields      = $has_signal_columns
			? 'email, phone, snapshot, abuse_email_key, abuse_phone_key, abuse_device_key, abuse_ip_prefix, abuse_network_key, abuse_subject_key'
			: 'email, phone, snapshot';
		$where_parts        = array(
			$wpdb->prepare( 'created_at >= %s', $cutoff ),
			"COALESCE(status, '') <> 'deleted'",
		);
		$match_ors   = array();
		if ( ! empty( $signals['email'] ) ) {
			$match_ors[] = $has_signal_columns
				? $wpdb->prepare( 'abuse_email_key = %s', (string) $signals['email'] )
				: $wpdb->prepare( 'LOWER(TRIM(email)) = %s', (string) $signals['email'] );
		}
			if ( ! empty( $signals['phone'] ) ) {
				$phone_digits = preg_replace( '/\D+/', '', (string) $signals['phone'] );
				if ( is_string( $phone_digits ) && strlen( $phone_digits ) >= 6 ) {
					$phone_tail = strlen( $phone_digits ) > 8 ? substr( $phone_digits, -8 ) : $phone_digits;
					if ( $has_signal_columns ) {
						$match_ors[] = $wpdb->prepare( 'abuse_phone_key = %s', (string) $signals['phone'] );
					} else {
						$match_ors[] = $wpdb->prepare( 'phone LIKE %s', '%' . $wpdb->esc_like( $phone_digits ) . '%' );
						if ( $phone_tail !== $phone_digits ) {
							$match_ors[] = $wpdb->prepare( 'phone LIKE %s', '%' . $wpdb->esc_like( $phone_tail ) . '%' );
						}
					}
				}
			}
		if ( ! empty( $signals['device'] ) ) {
			$match_ors[] = $has_signal_columns
				? $wpdb->prepare( 'abuse_device_key = %s', (string) $signals['device'] )
				: $wpdb->prepare( 'snapshot LIKE %s', '%' . $wpdb->esc_like( (string) $signals['device'] ) . '%' );
		}
		if ( ! empty( $signals['ip_prefix'] ) ) {
			$match_ors[] = $has_signal_columns
				? $wpdb->prepare( 'abuse_ip_prefix = %s', (string) $signals['ip_prefix'] )
				: $wpdb->prepare( 'snapshot LIKE %s', '%' . $wpdb->esc_like( (string) $signals['ip_prefix'] ) . '%' );
		}
		if ( ! empty( $signals['network'] ) ) {
			$match_ors[] = $has_signal_columns
				? $wpdb->prepare( 'abuse_network_key = %s', (string) $signals['network'] )
				: $wpdb->prepare( 'snapshot LIKE %s', '%' . $wpdb->esc_like( (string) $signals['network'] ) . '%' );
		}
		if ( $has_signal_columns && ! empty( $signals['subject'] ) ) {
			$match_ors[] = $wpdb->prepare( 'abuse_subject_key = %s', (string) $signals['subject'] );
		}
		if ( ! empty( $match_ors ) ) {
			$where_parts[] = '(' . implode( ' OR ', $match_ors ) . ')';
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WHERE clauses are prepared above; table name comes from trusted $wpdb->prefix.
		$prepared_sql = "SELECT {$select_fields} FROM {$table} WHERE " . implode( ' AND ', $where_parts ) . ' ORDER BY created_at DESC LIMIT 500';
		$rows         = $wpdb->get_results( $prepared_sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			$row_signals   = self::booking_abuse_signals_from_row( $row );
			$row_email     = (string) ( $row_signals['email'] ?? '' );
			$row_phone     = (string) ( $row_signals['phone'] ?? '' );
			$row_device    = (string) ( $row_signals['device'] ?? '' );
			$row_ip_prefix = (string) ( $row_signals['ip_prefix'] ?? '' );
			$row_network   = (string) ( $row_signals['network'] ?? '' );
			if ( ! empty( $signals['email'] ) && $row_email === $signals['email'] ) {
				++$counts['email'];
			}
				$signal_phone_digits = preg_replace( '/\D+/', '', (string) ( $signals['phone'] ?? '' ) );
				$row_phone_digits    = preg_replace( '/\D+/', '', (string) $row_phone );
				$phone_matches       = $row_phone !== '' && $row_phone === $signals['phone'];
				if ( ! $phone_matches && is_string( $signal_phone_digits ) && is_string( $row_phone_digits ) && strlen( $signal_phone_digits ) >= 6 && strlen( $row_phone_digits ) >= 6 ) {
					$signal_tail   = strlen( $signal_phone_digits ) > 8 ? substr( $signal_phone_digits, -8 ) : $signal_phone_digits;
					$row_tail      = strlen( $row_phone_digits ) > 8 ? substr( $row_phone_digits, -8 ) : $row_phone_digits;
					$phone_matches = $signal_tail !== '' && hash_equals( $signal_tail, $row_tail );
				}
				if ( ! empty( $signals['phone'] ) && $phone_matches ) {
					++$counts['phone'];
				}
			if ( ! empty( $signals['device'] ) && $row_device !== '' && $row_device === $signals['device'] ) {
				++$counts['device'];
			}
			if ( ! empty( $signals['ip_prefix'] ) && $row_ip_prefix !== '' && $row_ip_prefix === $signals['ip_prefix'] ) {
				++$counts['ip_prefix'];
			}
			if ( ! empty( $signals['network'] ) && $row_network !== '' && $row_network === $signals['network'] ) {
				++$counts['network'];
			}
			if ( ! empty( $signals['subject'] ) && ! empty( $row_signals['subject'] ) && hash_equals( (string) $row_signals['subject'], (string) $signals['subject'] ) ) {
				++$counts['subject'];
			}
		}
		return $counts;
	}

	public static function booking_abuse_guard_identifier( array $signals ) {
		$order = array( 'device', 'network', 'phone', 'email', 'ip_prefix', 'subject' );
		foreach ( $order as $scope ) {
			$key = sanitize_text_field( (string) ( $signals[ $scope ] ?? '' ) );
			if ( $key !== '' ) {
				return array(
					'scope' => $scope,
					'key'   => $key,
				);
			}
		}
		return array(
			'scope' => 'email',
			'key'   => sanitize_text_field( (string) ( $signals['email'] ?? '' ) ),
		);
	}

	public static function booking_abuse_active_block( array $signals, $period_hours, $unlock_since = 0 ) {
		$now         = self::current_ts();
		$unlock_since = max( 0, (int) $unlock_since );
		$identifiers = self::booking_abuse_identifiers_from_signals( $signals, true );
		foreach ( $identifiers as $identifier ) {
			$scope = sanitize_key( (string) ( $identifier['scope'] ?? '' ) );
			$key   = sanitize_text_field( (string) ( $identifier['key'] ?? '' ) );
			if ( $scope === '' || $key === '' ) {
				continue;
			}
			$state = self::prune_booking_abuse_state( self::booking_abuse_state( $scope, $key ), $period_hours );
			self::save_booking_abuse_state( $scope, $key, $state );
			$blocked_until = (int) ( $state['blocked_until'] ?? 0 );
			$blocked_at    = max( 0, (int) ( $state['blocked_at'] ?? 0 ) );
			if ( $blocked_until > $now && ( $unlock_since <= 0 || $blocked_at > $unlock_since ) ) {
				return array(
					'blocked_until' => $blocked_until,
					'scope'         => $scope,
				);
			}
		}
		return array();
	}

	public static function booking_abuse_block_identifiers( array $signals, $period_hours ) {
		$now         = self::current_ts();
		$block_until = $now + ( max( 1, absint( $period_hours ) ) * HOUR_IN_SECONDS );
		$identifiers = self::booking_abuse_identifiers_from_signals( $signals, true );
		foreach ( $identifiers as $identifier ) {
			$scope = sanitize_key( (string) ( $identifier['scope'] ?? '' ) );
			$key   = sanitize_text_field( (string) ( $identifier['key'] ?? '' ) );
			if ( $scope === '' || $key === '' ) {
				continue;
			}
			$state                         = self::booking_abuse_state( $scope, $key );
			$state['blocked_until']        = max( (int) ( $state['blocked_until'] ?? 0 ), $block_until );
			$state['blocked_at']           = max( (int) ( $state['blocked_at'] ?? 0 ), $now );
			$state['active_code_hash']     = '';
			$state['active_code_expires']  = 0;
			$state                         = self::prune_booking_abuse_state( $state, $period_hours );
			self::save_booking_abuse_state( $scope, $key, $state );
		}
		return $block_until;
	}

	public static function booking_abuse_status_for_email( $email, $include_history = true ) {
		$email_key = Bookings::normalize_email_key( $email );
		if ( $email_key === '' ) {
			return array(
				'is_blocked'     => false,
				'has_state'      => false,
				'manual_blocked' => false,
				'unlock_since'   => 0,
				'blocked_until'  => 0,
				'scope'          => '',
			);
		}
		$manual_blocked = self::booking_abuse_is_manually_blocked_email( $email_key );
		if ( $manual_blocked ) {
			return array(
				'is_blocked'     => true,
				'has_state'      => true,
				'manual_blocked' => true,
				'unlock_since'   => 0,
				'blocked_until'  => 0,
				'scope'          => 'manual',
			);
		}
		$settings     = get_option( 'litecal_settings', array() );
		$period_hours = max( 1, (int) ( $settings['manage_abuse_period_hours'] ?? 24 ) );
		$now          = self::current_ts();
		$unlock_since = self::booking_abuse_unlock_since( $email_key, $period_hours );
		$identifiers  = self::booking_abuse_collect_identifiers_for_email( $email_key, ! empty( $include_history ) );

		$blocked_until = 0;
		$blocked_scope = '';
		$has_state     = false;
		foreach ( $identifiers as $identifier ) {
			$scope = sanitize_key( (string) ( $identifier['scope'] ?? '' ) );
			$key   = sanitize_text_field( (string) ( $identifier['key'] ?? '' ) );
			if ( $scope === '' || $key === '' ) {
				continue;
			}
			$state              = self::prune_booking_abuse_state( self::booking_abuse_state( $scope, $key ), $period_hours );
			$current_until      = (int) ( $state['blocked_until'] ?? 0 );
			$current_blocked_at = max( 0, (int) ( $state['blocked_at'] ?? 0 ) );
			self::save_booking_abuse_state( $scope, $key, $state );
			if (
				( $current_until > $now && ( $unlock_since <= 0 || $current_blocked_at > $unlock_since ) )
				|| ! empty( $state['active_code_hash'] )
			) {
				$has_state = true;
			}
			if (
				$current_until > $blocked_until
				&& ( $unlock_since <= 0 || $current_blocked_at > $unlock_since )
			) {
				$blocked_until = $current_until;
				$blocked_scope = $scope;
			}
		}

		$is_blocked = ( $blocked_until > $now );

		return array(
			'is_blocked'     => $is_blocked,
			'has_state'      => $has_state,
			'manual_blocked' => false,
			'unlock_since'   => $unlock_since,
			'blocked_until'  => $is_blocked ? $blocked_until : 0,
			'scope'          => $is_blocked ? $blocked_scope : '',
		);
	}

	public static function reset_booking_abuse_for_email( $email ) {
		$email_key = Bookings::normalize_email_key( $email );
		if ( $email_key === '' ) {
			return false;
		}
		self::booking_abuse_set_manual_block_for_email( $email_key, false );
		foreach ( self::booking_abuse_collect_identifiers_for_email( $email_key, true ) as $identifier ) {
			$scope = sanitize_key( (string) ( $identifier['scope'] ?? '' ) );
			$key   = sanitize_text_field( (string) ( $identifier['key'] ?? '' ) );
			if ( $scope !== '' && $key !== '' ) {
				delete_option( self::booking_abuse_option_name( $scope, $key ) );
			}
		}
		delete_option( self::booking_abuse_option_name( 'email', $email_key ) );
		delete_option( 'litecal_booking_abuse_' . md5( (string) $email_key ) );
		delete_option( self::booking_abuse_link_option_name( $email_key ) );
		update_option( self::booking_abuse_unlock_option_name( $email_key ), self::current_ts(), false );
		Bookings::bump_cache_version();
		return true;
	}
}
