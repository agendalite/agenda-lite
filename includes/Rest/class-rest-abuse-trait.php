<?php
/**
 * Abuse guard helpers extracted from Rest.
 *
 * @package LiteCal
 */

namespace LiteCal\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait RestAbuseTrait {
	private static function booking_abuse_option_name( $scope, $key ) {
		return AbuseGuardService::booking_abuse_option_name( $scope, $key );
	}

	private static function booking_abuse_link_option_name( $email_key ) {
		return AbuseGuardService::booking_abuse_link_option_name( $email_key );
	}

	private static function booking_abuse_unlock_option_name( $email_key ) {
		return AbuseGuardService::booking_abuse_unlock_option_name( $email_key );
	}

	private static function booking_abuse_manual_blocks_option_name() {
		return AbuseGuardService::booking_abuse_manual_blocks_option_name();
	}

	private static function booking_abuse_manual_blocked_keys() {
		return AbuseGuardService::booking_abuse_manual_blocked_keys();
	}

	public static function booking_abuse_is_manually_blocked_email( $email ) {
		return AbuseGuardService::booking_abuse_is_manually_blocked_email( $email );
	}

	public static function booking_abuse_set_manual_block_for_email( $email, $blocked = true ) {
		return AbuseGuardService::booking_abuse_set_manual_block_for_email( $email, $blocked );
	}

	private static function booking_abuse_phone_key( $phone ) {
		return AbuseGuardService::booking_abuse_phone_key( $phone );
	}

	private static function booking_abuse_device_key( $device_id ) {
		return AbuseGuardService::booking_abuse_device_key( $device_id );
	}

	private static function booking_abuse_ua_key( $user_agent ) {
		return AbuseGuardService::booking_abuse_ua_key( $user_agent );
	}

	private static function booking_abuse_ip_prefix( $ip ) {
		return AbuseGuardService::booking_abuse_ip_prefix( $ip );
	}

	private static function booking_abuse_signals( $email, $phone = '', $device_id = '', $ip = '', $user_agent = '' ) {
		return AbuseGuardService::booking_abuse_signals( $email, $phone, $device_id, $ip, $user_agent );
	}

	private static function booking_abuse_subject_key( array $signals ) {
		return AbuseGuardService::booking_abuse_subject_key( $signals );
	}

	private static function booking_abuse_identifiers_from_signals( array $signals, $include_subject = true ) {
		return AbuseGuardService::booking_abuse_identifiers_from_signals( $signals, $include_subject );
	}

	private static function booking_abuse_append_identifier( array &$identifiers, $scope, $key ) {
		AbuseGuardService::booking_abuse_append_identifier( $identifiers, $scope, $key );
	}

	private static function booking_abuse_state( $scope, $key ) {
		return AbuseGuardService::booking_abuse_state( $scope, $key );
	}

	private static function save_booking_abuse_state( $scope, $key, array $state ) {
		AbuseGuardService::save_booking_abuse_state( $scope, $key, $state );
	}

	private static function prune_booking_abuse_state( array $state, $period_hours ) {
		return AbuseGuardService::prune_booking_abuse_state( $state, $period_hours );
	}

	private static function booking_abuse_link_state( $email_key ) {
		return AbuseGuardService::booking_abuse_link_state( $email_key );
	}

	private static function save_booking_abuse_link_state( $email_key, array $state ) {
		AbuseGuardService::save_booking_abuse_link_state( $email_key, $state );
	}

	private static function booking_abuse_remember_identifier_links( $email_key, array $identifiers ) {
		AbuseGuardService::booking_abuse_remember_identifier_links( $email_key, $identifiers );
	}

	private static function booking_abuse_code_hash( $code ) {
		return AbuseGuardService::booking_abuse_code_hash( $code );
	}

	private static function booking_abuse_unlock_since( $email_key, $period_hours ) {
		return AbuseGuardService::booking_abuse_unlock_since( $email_key, $period_hours );
	}

	private static function booking_abuse_collect_identifiers_for_email( $email_key, $include_history = false ) {
		return AbuseGuardService::booking_abuse_collect_identifiers_for_email( $email_key, $include_history );
	}

	private static function send_booking_abuse_code( $email, $code ) {
		return AbuseGuardService::send_booking_abuse_code( $email, $code );
	}

	private static function count_recent_bookings_by_signals( array $signals, $period_hours, $since_ts = 0 ) {
		return AbuseGuardService::count_recent_bookings_by_signals( $signals, $period_hours, $since_ts );
	}

	private static function booking_abuse_guard_identifier( array $signals ) {
		return AbuseGuardService::booking_abuse_guard_identifier( $signals );
	}

	private static function booking_abuse_active_block( array $signals, $period_hours, $unlock_since = 0 ) {
		return AbuseGuardService::booking_abuse_active_block( $signals, $period_hours, $unlock_since );
	}

	private static function booking_abuse_block_identifiers( array $signals, $period_hours ) {
		return AbuseGuardService::booking_abuse_block_identifiers( $signals, $period_hours );
	}

	public static function booking_abuse_status_for_email( $email, $include_history = true ) {
		return AbuseGuardService::booking_abuse_status_for_email( $email, $include_history );
	}

	public static function reset_booking_abuse_for_email( $email ) {
		return AbuseGuardService::reset_booking_abuse_for_email( $email );
	}

	private static function enforce_booking_abuse_guard( $event, $email, $phone, $device_id, $ip, $user_agent, $price_mode, $charge_amount, $provided_code = '' ) {
		unset( $event, $price_mode, $charge_amount );
		$signals   = self::booking_abuse_signals( $email, $phone, $device_id, $ip, $user_agent );
		$email_key = (string) ( $signals['email'] ?? '' );
		if ( $email_key === '' ) {
			return true;
		}
		if ( self::booking_abuse_is_manually_blocked_email( $email_key ) ) {
			return self::rest_error(
				'abuse_blocked',
				__( 'Este cliente no puede crear nuevas reservas.', 'agenda-lite' ),
				array(
					'status'            => 429,
					'blocked_permanent' => 1,
				)
			);
		}

		$limit        = max( 2, (int) apply_filters( 'litecal_booking_abuse_limit', 2, $signals ) );
		$max_codes    = max( 1, (int) apply_filters( 'litecal_booking_abuse_max_codes', 2, $signals ) );
		$period_hours = max( 1, (int) apply_filters( 'litecal_booking_abuse_period_hours', 24, $signals ) );
		$unlock_since = self::booking_abuse_unlock_since( $email_key, $period_hours );
		$blocked      = self::booking_abuse_active_block( $signals, $period_hours, $unlock_since );
		if ( ! empty( $blocked['blocked_until'] ) ) {
			return self::rest_error(
				'abuse_blocked',
				__( 'Este cliente fue bloqueado temporalmente por múltiples solicitudes de reserva.', 'agenda-lite' ),
				array(
					'status'             => 429,
					'abuse_limit'        => $limit,
					'abuse_max_codes'    => $max_codes,
					'abuse_period_hours' => $period_hours,
					'blocked_until'      => (int) $blocked['blocked_until'],
					'blocked_scope'      => sanitize_key( (string) ( $blocked['scope'] ?? '' ) ),
				)
			);
		}

		$counts    = self::count_recent_bookings_by_signals( $signals, $period_hours, $unlock_since );
		$strongest = max(
			(int) ( $counts['email'] ?? 0 ),
			(int) ( $counts['phone'] ?? 0 ),
			(int) ( $counts['device'] ?? 0 ),
			(int) ( $counts['network'] ?? 0 ),
			(int) ( $counts['subject'] ?? 0 ),
			max( 0, (int) ( $counts['ip_prefix'] ?? 0 ) - 2 )
		);
		if ( $strongest < $limit ) {
			return true;
		}

		$identifiers_for_link = self::booking_abuse_identifiers_from_signals( $signals, true );
		self::booking_abuse_remember_identifier_links( $email_key, $identifiers_for_link );

		$guard       = self::booking_abuse_guard_identifier( $signals );
		$guard_scope = sanitize_key( (string) ( $guard['scope'] ?? '' ) );
		$guard_key   = sanitize_text_field( (string) ( $guard['key'] ?? '' ) );
		if ( $guard_scope === '' || $guard_key === '' ) {
			$guard_scope = 'email';
			$guard_key   = $email_key;
		}
		$same_guard_email = ( $guard_scope === 'email' && $guard_key === $email_key );
		$state            = self::prune_booking_abuse_state( self::booking_abuse_state( $guard_scope, $guard_key ), $period_hours );
		$email_state      = $same_guard_email
			? $state
			: self::prune_booking_abuse_state( self::booking_abuse_state( 'email', $email_key ), $period_hours );
		$provided_code    = preg_replace( '/\s+/', '', sanitize_text_field( (string) $provided_code ) );
		$provided_hash    = $provided_code !== '' ? self::booking_abuse_code_hash( $provided_code ) : '';
		$now              = time();
		$guard_valid      = (
			$provided_hash !== ''
			&& ! empty( $state['active_code_hash'] )
			&& (int) ( $state['active_code_expires'] ?? 0 ) > $now
			&& hash_equals( (string) $state['active_code_hash'], $provided_hash )
		);
		$email_valid      = (
			$provided_hash !== ''
			&& ! empty( $email_state['active_code_hash'] )
			&& (int) ( $email_state['active_code_expires'] ?? 0 ) > $now
			&& hash_equals( (string) $email_state['active_code_hash'], $provided_hash )
		);
		if ( $guard_valid || $email_valid ) {
			$state['active_code_hash']          = '';
			$state['active_code_expires']       = 0;
			$email_state['active_code_hash']    = '';
			$email_state['active_code_expires'] = 0;
			$state                              = self::prune_booking_abuse_state( $state, $period_hours );
			self::save_booking_abuse_state( $guard_scope, $guard_key, $state );
			if ( ! $same_guard_email ) {
				$email_state = self::prune_booking_abuse_state( $email_state, $period_hours );
				self::save_booking_abuse_state( 'email', $email_key, $email_state );
			}
			return true;
		}

		if ( $provided_hash !== '' && ( ! empty( $state['active_code_hash'] ) || ! empty( $email_state['active_code_hash'] ) ) ) {
			self::save_booking_abuse_state( $guard_scope, $guard_key, $state );
			if ( ! $same_guard_email ) {
				self::save_booking_abuse_state( 'email', $email_key, $email_state );
			}
			$codes_sent = max(
				count( (array) ( $state['codes_sent_at'] ?? array() ) ),
				count( (array) ( $email_state['codes_sent_at'] ?? array() ) )
			);
			return self::rest_error(
				'abuse_verification_required',
				__( 'El código es inválido o expiró. Revisa tu correo e intenta nuevamente.', 'agenda-lite' ),
				array(
					'status'             => 429,
					'abuse_limit'        => $limit,
					'abuse_max_codes'    => $max_codes,
					'abuse_period_hours' => $period_hours,
					'codes_sent'         => $codes_sent,
					'codes_remaining'    => max( 0, $max_codes - $codes_sent ),
				)
			);
		}

		$codes_sent = max(
			count( (array) ( $state['codes_sent_at'] ?? array() ) ),
			count( (array) ( $email_state['codes_sent_at'] ?? array() ) )
		);
		if ( ! empty( $state['active_code_hash'] ) || ! empty( $email_state['active_code_hash'] ) ) {
			return self::rest_error(
				'abuse_verification_required',
				__( 'Ingresa el código enviado a tu correo para continuar.', 'agenda-lite' ),
				array(
					'status'             => 429,
					'abuse_limit'        => $limit,
					'abuse_max_codes'    => $max_codes,
					'abuse_period_hours' => $period_hours,
					'codes_sent'         => $codes_sent,
					'codes_remaining'    => max( 0, $max_codes - $codes_sent ),
				)
			);
		}
		if ( $codes_sent >= $max_codes ) {
			$blocked_until = self::booking_abuse_block_identifiers( $signals, $period_hours );
			return self::rest_error(
				'abuse_blocked',
				__( 'Este cliente no puede crear nuevas reservas temporalmente.', 'agenda-lite' ),
				array(
					'status'             => 429,
					'abuse_limit'        => $limit,
					'abuse_max_codes'    => $max_codes,
					'abuse_period_hours' => $period_hours,
					'codes_sent'         => $codes_sent,
					'blocked_until'      => $blocked_until,
				)
			);
		}

		$code = str_pad( (string) wp_rand( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		if ( ! self::send_booking_abuse_code( $email_key, $code ) ) {
			return self::rest_error(
				'abuse_code_email_failed',
				__( 'No pudimos enviar el código de verificación. Intenta nuevamente.', 'agenda-lite' ),
				array( 'status' => 500 )
			);
		}
		$state['codes_sent_at'][]     = $now;
		$state['active_code_hash']    = self::booking_abuse_code_hash( $code );
		$state['active_code_expires'] = $now + self::BOOKING_ABUSE_CODE_TTL;
		$state                        = self::prune_booking_abuse_state( $state, $period_hours );
		self::save_booking_abuse_state( $guard_scope, $guard_key, $state );
		if ( ! $same_guard_email ) {
			$email_state['codes_sent_at'][]     = $now;
			$email_state['active_code_hash']    = $state['active_code_hash'];
			$email_state['active_code_expires'] = $state['active_code_expires'];
			$email_state                        = self::prune_booking_abuse_state( $email_state, $period_hours );
			self::save_booking_abuse_state( 'email', $email_key, $email_state );
		}
		$codes_sent = max(
			count( (array) ( $state['codes_sent_at'] ?? array() ) ),
			count( (array) ( $email_state['codes_sent_at'] ?? array() ) )
		);

		return self::rest_error(
			'abuse_verification_required',
			__( 'Ingresa el código enviado a tu correo para continuar.', 'agenda-lite' ),
			array(
				'status'             => 429,
				'abuse_limit'        => $limit,
				'abuse_max_codes'    => $max_codes,
				'abuse_period_hours' => $period_hours,
				'codes_sent'         => $codes_sent,
				'codes_remaining'    => max( 0, $max_codes - $codes_sent ),
			)
		);
	}
}
