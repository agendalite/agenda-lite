<?php
/**
 * REST API routes and handlers for Agenda Lite.
 *
 * @package LiteCal
 */

namespace LiteCal\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-rest-emails-trait.php';
require_once __DIR__ . '/class-rest-bookings-trait.php';
require_once __DIR__ . '/class-rest-payments-trait.php';
require_once __DIR__ . '/class-rest-analytics-trait.php';
require_once __DIR__ . '/class-rest-abuse-trait.php';

// phpcs:disable Squiz.Commenting,WordPress.NamingConventions.ValidVariableName -- Project style preference: keep concise docs and legacy variable names without functional impact.

// phpcs:disable WordPress.PHP.YodaConditions.NotYoda,Universal.Operators.DisallowShortTernary.Found -- Project style preference; no functional impact.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Controlled private-file download response.

use LiteCal\Core\Events;
use LiteCal\Core\Employees;
use LiteCal\Core\Availability;
use LiteCal\Core\Bookings;
use LiteCal\Core\Helpers;

class Rest {

	use RestEmailsTrait;
	use RestBookingsTrait;
	use RestPaymentsTrait;
	use RestAnalyticsTrait;
	use RestAbuseTrait;

	private const BOOKING_TOKEN_TTL       = 259200; // 72 hours
	private const BOOKING_ABUSE_CODE_TTL  = 900; // 15 minutes
	private const BOOKING_ABUSE_LINK_TTL  = 2592000; // 30 days
	private const SECRET_PREFIX           = 'litecal-sec:v1:';
	private static $booking_token_runtime = array();

	private static function is_local_secret_sealed( $value ) {
		return strpos( (string) $value, self::SECRET_PREFIX ) === 0;
	}

	private static function local_secret_key() {
		$parts = array(
			defined( 'AUTH_SALT' ) ? (string) AUTH_SALT : '',
			defined( 'SECURE_AUTH_SALT' ) ? (string) SECURE_AUTH_SALT : '',
			defined( 'LOGGED_IN_SALT' ) ? (string) LOGGED_IN_SALT : '',
			defined( 'NONCE_SALT' ) ? (string) NONCE_SALT : '',
		);
		$material = trim( implode( '|', $parts ), "|\t\n\r\0\x0B " );
		if ( $material === '' && function_exists( 'wp_salt' ) ) {
			$material = (string) wp_salt( 'auth' );
		}
		if ( $material === '' ) {
			return '';
		}
		if ( function_exists( 'sodium_crypto_generichash' ) ) {
			return sodium_crypto_generichash( $material, '', 32 );
		}
		return hash( 'sha256', $material, true );
	}

	private static function open_local_secret( $value ) {
		$value = (string) $value;
		if ( $value === '' || ! self::is_local_secret_sealed( $value ) ) {
			return $value;
		}
		$key = self::local_secret_key();
		if ( $key === '' ) {
			return null;
		}
		$payload = substr( $value, strlen( self::SECRET_PREFIX ) );
		if ( strpos( $payload, 'sodium:' ) === 0 ) {
			if ( ! function_exists( 'sodium_crypto_secretbox_open' ) || ! defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
				return null;
			}
			$raw = base64_decode( substr( $payload, 7 ), true );
			if ( ! is_string( $raw ) || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return null;
			}
			$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $key );
			return is_string( $plain ) ? $plain : null;
		}
		if ( strpos( $payload, 'gcm:' ) === 0 ) {
			if ( ! function_exists( 'openssl_decrypt' ) ) {
				return null;
			}
			$raw = base64_decode( substr( $payload, 4 ), true );
			if ( ! is_string( $raw ) || strlen( $raw ) <= 28 ) {
				return null;
			}
			$iv     = substr( $raw, 0, 12 );
			$tag    = substr( $raw, 12, 16 );
			$cipher = substr( $raw, 28 );
			$plain  = openssl_decrypt( $cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			return is_string( $plain ) ? $plain : null;
		}
		return null;
	}

	private static function client_ip() {
		$settings       = get_option( 'litecal_settings', array() );
		$trust_cf_proxy = ! empty( $settings['trust_cloudflare_proxy'] );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with wp_unslash/sanitize_text_field and validated as IP below.
		$remote_ip    = sanitize_text_field( trim( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ) );
		$remote_valid = ( $remote_ip !== '' && filter_var( $remote_ip, FILTER_VALIDATE_IP ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with wp_unslash/sanitize_text_field and validated as IP below.
		$cf_ip = sanitize_text_field( trim( (string) wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '' ) ) );
		if ( $cf_ip !== '' && filter_var( $cf_ip, FILTER_VALIDATE_IP ) ) {
			$remote_is_cf        = $remote_valid && self::ip_in_cidrs( $remote_ip, self::cloudflare_proxy_cidrs() );
			$trusted_local_proxy = $trust_cf_proxy && $remote_valid && self::is_private_or_reserved_ip( $remote_ip );
			if ( $remote_is_cf || $trusted_local_proxy ) {
				return (string) apply_filters( 'litecal_client_ip', $cf_ip, array( 'source' => 'cf_connecting_ip' ) );
			}
		}
		if ( $remote_valid ) {
			return (string) apply_filters( 'litecal_client_ip', $remote_ip, array( 'source' => 'remote_addr' ) );
		}
		return (string) apply_filters( 'litecal_client_ip', '0.0.0.0', array( 'source' => 'fallback' ) );
	}

	private static function client_user_agent() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized with wp_unslash/sanitize_text_field.
		$user_agent = sanitize_text_field( (string) wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) );
		return substr( trim( $user_agent ), 0, 255 );
	}

	private static function is_private_or_reserved_ip( $ip ) {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false;
		}
		$public = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		return $public === false;
	}

	private static function cloudflare_proxy_cidrs() {
		$cidrs    = array(
			'173.245.48.0/20',
			'103.21.244.0/22',
			'103.22.200.0/22',
			'103.31.4.0/22',
			'141.101.64.0/18',
			'108.162.192.0/18',
			'190.93.240.0/20',
			'188.114.96.0/20',
			'197.234.240.0/22',
			'198.41.128.0/17',
			'162.158.0.0/15',
			'104.16.0.0/13',
			'104.24.0.0/14',
			'172.64.0.0/13',
			'131.0.72.0/22',
			'2400:cb00::/32',
			'2606:4700::/32',
			'2803:f800::/32',
			'2405:b500::/32',
			'2405:8100::/32',
			'2a06:98c0::/29',
			'2c0f:f248::/32',
		);
		$filtered = apply_filters( 'litecal_cloudflare_proxy_cidrs', $cidrs );
		return is_array( $filtered ) ? array_values( array_filter( array_map( 'trim', $filtered ) ) ) : $cidrs;
	}

	private static function ip_in_cidrs( $ip, array $cidrs ) {
		foreach ( $cidrs as $cidr ) {
			if ( self::ip_in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	private static function ip_in_cidr( $ip, $cidr ) {
		$cidr = trim( (string) $cidr );
		if ( $cidr === '' ) {
			return false;
		}
		if ( strpos( $cidr, '/' ) === false ) {
			return hash_equals( $ip, $cidr );
		}
		list( $subnet, $mask_bits ) = explode( '/', $cidr, 2 );
		if ( filter_var( $ip, FILTER_VALIDATE_IP ) === false || filter_var( $subnet, FILTER_VALIDATE_IP ) === false ) {
			return false;
		}
		$ip_bin     = inet_pton( $ip );
		$subnet_bin = inet_pton( $subnet );
		if ( $ip_bin === false || $subnet_bin === false ) {
			return false;
		}
		$mask_bits = (int) $mask_bits;
		$length    = strlen( $ip_bin );
		if ( $length !== strlen( $subnet_bin ) ) {
			return false;
		}
		$max_bits = $length * 8;
		if ( $mask_bits < 0 || $mask_bits > $max_bits ) {
			return false;
		}
		$bytes = intdiv( $mask_bits, 8 );
		$bits  = $mask_bits % 8;
		if ( $bytes > 0 && substr( $ip_bin, 0, $bytes ) !== substr( $subnet_bin, 0, $bytes ) ) {
			return false;
		}
		if ( $bits === 0 ) {
			return true;
		}
		$mask = chr( ( 0xFF00 >> $bits ) & 0xFF );
		return ( $ip_bin[ $bytes ] & $mask ) === ( $subnet_bin[ $bytes ] & $mask );
	}

	private static function rate_limit( $scope, $limit = 30, $window = 60 ) {
		$limit  = (int) $limit;
		$window = (int) $window;
		if ( $limit <= 0 || $window <= 0 ) {
			return true;
		}
		$ip   = self::client_ip();
		$key  = 'litecal_rl_' . md5( $scope . '|' . $ip );
		$now  = time();
		$data = get_transient( $key );
		if ( ! is_array( $data ) ) {
			set_transient(
				$key,
				array(
					'count' => 1,
					'start' => $now,
				),
				$window
			);
			return true;
		}
		$start = (int) ( $data['start'] ?? $now );
		$count = (int) ( $data['count'] ?? 0 );
		if ( ( $now - $start ) >= $window ) {
			set_transient(
				$key,
				array(
					'count' => 1,
					'start' => $now,
				),
				$window
			);
			return true;
		}
		++$count;
		$data['count'] = $count;
		set_transient( $key, $data, $window );
		if ( $count > $limit ) {
			return self::rest_error( 'rate_limited', 'Demasiadas solicitudes. Intenta nuevamente.', array( 'status' => 429 ) );
		}
		return true;
	}

	private static function debug_enabled() {
		$settings = get_option( 'litecal_settings', array() );
		$enabled  = ( defined( 'LITECAL_DEBUG_LOG' ) && LITECAL_DEBUG_LOG ) || ! empty( $settings['debug'] );
		return (bool) apply_filters( 'litecal_debug_log_enabled', $enabled );
	}

	private static function debug_log( $message, array $context = array() ) {
		if ( ! self::debug_enabled() ) {
			return;
		}
		$clean = array();
		foreach ( $context as $key => $value ) {
			if ( is_array( $value ) || is_object( $value ) ) {
				continue;
			}
			$key = sanitize_key( (string) $key );
			if ( $key === '' ) {
				continue;
			}
			$clean[ $key ] = sanitize_text_field( (string) $value );
		}
		$line = '[AgendaLite][Rest] ' . sanitize_text_field( (string) $message );
		if ( $clean ) {
			$line .= ' ' . wp_json_encode( $clean );
		}
			error_log( $line ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Debug logging is opt-in via plugin debug setting or LITECAL_DEBUG_LOG.
	}

	private static function wp_datetime_to_ts( $value ) {
		if ( empty( $value ) ) {
			return 0;
		}
		$tz = wp_timezone();
		$dt = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, $tz );
		if ( $dt instanceof \DateTimeImmutable ) {
			return (int) $dt->getTimestamp();
		}
		$fallback = strtotime( $value );
		return $fallback ? (int) $fallback : 0;
	}

	private static function current_ts() {
		return (int) current_datetime()->getTimestamp();
	}

	private static function rest_error( $code, $message, $data = array() ) {
		$translated     = is_string( $message ) ? sanitize_text_field( $message ) : '';
		$http_status    = isset( $data['status'] ) ? (int) $data['status'] : 400;
		$data['status'] = $http_status;
		$data['error']  = array(
			'code'    => sanitize_key( (string) $code ),
			'message' => $translated,
			'status'  => $http_status,
		);
		return new \WP_Error( $code, $translated, $data );
	}

	private static function rest_response( $code, $message, $status = 'ok', array $extra = array() ) {
		$payload = array(
			'code'    => sanitize_key( (string) $code ),
			'message' => is_string( $message ) ? sanitize_text_field( $message ) : '',
			'status'  => (string) $status,
		);
		foreach ( $extra as $key => $value ) {
			if ( $key === 'code' || $key === 'message' ) {
				continue;
			}
			$payload[ $key ] = $value;
		}
		return $payload;
	}

	private static function webhook_response( $status, array $extra = array() ) {
		$status = (string) $status;
		$map    = array(
			'ok'                    => array(
				'code'    => 'ok',
				'message' => 'Webhook procesado.',
			),
			'ignored'               => array(
				'code'    => 'ignored',
				'message' => 'Webhook ignorado.',
			),
			'verification_failed'   => array(
				'code'    => 'verification_failed',
				'message' => 'Firma de webhook inválida.',
			),
			'missing_token'         => array(
				'code'    => 'missing_token',
				'message' => 'Falta token en webhook.',
			),
			'invalid'               => array(
				'code'    => 'invalid',
				'message' => 'Payload inválido.',
			),
			'booking_not_found'     => array(
				'code'    => 'booking_not_found',
				'message' => 'Reserva no encontrada.',
			),
			'missing_payment_id'    => array(
				'code'    => 'missing_payment_id',
				'message' => 'Falta el id de pago.',
			),
			'payment_lookup_failed' => array(
				'code'    => 'payment_lookup_failed',
				'message' => 'No se pudo consultar el pago.',
			),
			'reference_mismatch'    => array(
				'code'    => 'reference_mismatch',
				'message' => 'Referencia de pago no coincide.',
			),
			'amount_mismatch'       => array(
				'code'    => 'amount_mismatch',
				'message' => 'Monto de pago no coincide.',
			),
			'locked'                => array(
				'code'    => 'locked',
				'message' => 'Recurso temporalmente bloqueado.',
			),
			'invalid_payload'       => array(
				'code'    => 'invalid_payload',
				'message' => 'Payload inválido.',
			),
		);
		$base   = $map[ $status ] ?? array(
			'code'    => sanitize_key( $status ),
			'message' => 'Estado webhook.',
		);
		return self::rest_response( $base['code'], $base['message'], $status, $extra );
	}

	private static function can_manage_bookings() {
		return current_user_can( 'manage_options' ) || current_user_can( 'manage_agendalite' );
	}

	/**
	 * Permission callback for intentionally public read-only endpoints.
	 *
	 * These routes expose the same public event and availability data that a
	 * visitor can already view on the frontend booking page, so no WordPress
	 * user capability is required by design.
	 */
	public static function public_read_permission( $request = null ) {
		return true;
	}

	/**
	 * Permission callback for public booking creation.
	 *
	 * Visitors must be able to book without a WordPress account. Abuse control
	 * is handled inside the booking handler through validation, optional
	 * reCAPTCHA, rate limiting and the booking abuse guard.
	 */
	public static function public_write_permission( $request = null ) {
		$nonce = '';
		if ( $request instanceof \WP_REST_Request ) {
			$nonce = sanitize_text_field( (string) $request->get_header( 'x_wp_nonce' ) );
			if ( '' === $nonce ) {
				$nonce = sanitize_text_field( (string) $request->get_param( '_wpnonce' ) );
			}
		}
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return self::rest_error( 'invalid_nonce', 'Solicitud inválida. Recarga la página e inténtalo nuevamente.', array( 'status' => 403 ) );
		}
		return true;
	}

	public static function booking_nonce( $request = null ) {
		$limit = self::rate_limit( 'booking_nonce', 30, 60 );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}
		return self::rest_response(
			'booking_nonce',
			'Nonce actualizado.',
			'ok',
			array(
				'nonce' => wp_create_nonce( 'wp_rest' ),
			)
		);
	}

	/**
	 * Permission callback for the payment webhook entry point.
	 *
	 * External payment services do not call WordPress with a logged-in user.
	 * The Free plugin keeps this endpoint public and inert by default; payment
	 * add-ons/providers are responsible for validating provider-specific payloads.
	 */
	public static function webhook_permission( $request = null ) {
		return true;
	}

	private static function request_booking_id( $request ) {
		$booking_id = (int) $request->get_param( 'id' );
		if ( $booking_id <= 0 ) {
			$booking_id = (int) $request->get_param( 'booking_id' );
		}
		if ( $booking_id <= 0 ) {
			$booking_id = (int) $request->get_param( 'buy_order' );
		}
		return max( 0, $booking_id );
	}

	public static function booking_access_permission( $request ) {
		if ( self::can_manage_bookings() ) {
			return true;
		}
		$booking_id = self::request_booking_id( $request );
		if ( $booking_id <= 0 ) {
			return self::rest_error( 'forbidden', 'No autorizado', array( 'status' => 403 ) );
		}
		$booking = Bookings::get( $booking_id );
		if ( ! $booking ) {
			return self::rest_error( 'not_found', 'Reserva no encontrada', array( 'status' => 404 ) );
		}
		$booking_token = sanitize_text_field( (string) $request->get_param( 'booking_token' ) );
		if ( $booking_token === '' || ! self::booking_token_is_valid( $booking, $booking_token ) ) {
			return self::rest_error( 'forbidden', 'No autorizado', array( 'status' => 403 ) );
		}
		return true;
	}

	private static function provider_feature_enabled( $provider ) {
		$supported = (array) apply_filters( 'litecal_supported_payment_providers', array( 'transfer' ) );
		return in_array( sanitize_key( (string) $provider ), $supported, true );
	}

	public static function booking_access_token( $booking ) {
		if ( is_numeric( $booking ) ) {
			$booking = Bookings::get( (int) $booking );
		}
		if ( ! $booking ) {
			return '';
		}
		$booking_id = (int) ( $booking->id ?? 0 );
		if ( $booking_id <= 0 ) {
			return '';
		}
		if ( isset( self::$booking_token_runtime[ $booking_id ] ) ) {
			return (string) self::$booking_token_runtime[ $booking_id ];
		}
		if ( Bookings::has_token_hash_column() ) {
			// Rotate token when only hash exists (non-recoverable by design).
			$created_at = current_time( 'mysql' );
			$token      = self::generate_booking_access_token();
			$hash       = hash_hmac( 'sha256', $token, wp_salt( 'litecal_booking_token' ) );
			Bookings::store_token_hash( $booking_id, $hash, $created_at );
			self::$booking_token_runtime[ $booking_id ] = $token;
			return $token;
		}
		// Legacy fallback for installs without booking_token_hash columns.
		return self::legacy_booking_access_token( $booking );
	}

	private static function legacy_booking_access_token( $booking ) {
		$seed = implode(
			'|',
			array(
				(int) ( $booking->id ?? 0 ),
				(int) ( $booking->event_id ?? 0 ),
				(string) ( $booking->email ?? '' ),
				(string) ( $booking->start_datetime ?? '' ),
				(string) ( $booking->created_at ?? '' ),
			)
		);
		return hash_hmac( 'sha256', $seed, wp_salt( 'litecal_booking' ) );
	}

	private static function generate_booking_access_token() {
		try {
			return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
		} catch ( \Throwable $e ) {
			return wp_generate_password( 64, false, false );
		}
	}

	private static function assert_booking_access( $request, $booking ) {
		if ( self::can_manage_bookings() ) {
			return true;
		}
		if ( self::booking_token_expired( $booking ) ) {
			return self::rest_error( 'forbidden', 'Token expirado', array( 'status' => 403 ) );
		}
		$booking_token = sanitize_text_field( (string) $request->get_param( 'booking_token' ) );
		if ( empty( $booking_token ) ) {
			return self::rest_error( 'forbidden', 'No autorizado', array( 'status' => 403 ) );
		}
		if ( ! self::booking_token_matches( $booking, $booking_token ) ) {
			return self::rest_error( 'forbidden', 'Token inválido', array( 'status' => 403 ) );
		}
		$booking_id = (int) ( $booking->id ?? 0 );
		if ( $booking_id > 0 ) {
			self::$booking_token_runtime[ $booking_id ] = $booking_token;
		}
		return true;
	}

	public static function booking_token_is_valid( $booking, $booking_token ) {
		if ( is_numeric( $booking ) ) {
			$booking = Bookings::get( (int) $booking );
		}
		if ( ! $booking ) {
			return false;
		}
		if ( self::booking_token_expired( $booking ) ) {
			return false;
		}
		$booking_token = sanitize_text_field( (string) $booking_token );
		if ( $booking_token === '' ) {
			return false;
		}
		return self::booking_token_matches( $booking, $booking_token );
	}

	private static function booking_token_matches( $booking, $booking_token ) {
		if ( ! $booking ) {
			return false;
		}
		$booking_token = sanitize_text_field( (string) $booking_token );
		if ( $booking_token === '' ) {
			return false;
		}
		if ( Bookings::has_token_hash_column() ) {
			if ( ! empty( $booking->booking_token_hash ) ) {
				$incoming_hash = hash_hmac( 'sha256', $booking_token, wp_salt( 'litecal_booking_token' ) );
				return hash_equals( (string) $booking->booking_token_hash, $incoming_hash );
			}
			$expected_legacy = self::legacy_booking_access_token( $booking );
			if ( empty( $expected_legacy ) || ! hash_equals( $expected_legacy, $booking_token ) ) {
				return false;
			}
			// One-time upgrade path for legacy bookings without token hash.
			$incoming_hash = hash_hmac( 'sha256', $booking_token, wp_salt( 'litecal_booking_token' ) );
			$created_at    = $booking->booking_token_created_at ?: ( $booking->created_at ?? current_time( 'mysql' ) );
			Bookings::store_token_hash( (int) ( $booking->id ?? 0 ), $incoming_hash, $created_at );
			return true;
		}
		$expected_token = self::legacy_booking_access_token( $booking );
		return ! empty( $expected_token ) && hash_equals( $expected_token, $booking_token );
	}

	private static function booking_token_expired( $booking ) {
		if ( ! $booking ) {
			return true;
		}
		$base = $booking->booking_token_created_at ?: ( $booking->payment_pending_at ?: $booking->created_at );
		$ts   = self::wp_datetime_to_ts( $base );
		if ( $ts <= 0 ) {
			return true;
		}
		return ( self::current_ts() - $ts ) > self::BOOKING_TOKEN_TTL;
	}

	private static function verify_recaptcha( $token ) {
		$integrations = get_option( 'litecal_integrations', array() );
		if ( ! is_array( $integrations ) ) {
			$integrations = array();
		}
		$site_key = trim( (string) ( $integrations['recaptcha_site_key'] ?? '' ) );
		$secret   = trim( (string) ( $integrations['recaptcha_secret_key'] ?? '' ) );
		if ( self::is_local_secret_sealed( $secret ) ) {
			$opened = self::open_local_secret( $secret );
			$secret = is_string( $opened ) ? trim( $opened ) : '';
		}
		if ( empty( $integrations['recaptcha_enabled'] ) || $site_key === '' || $secret === '' ) {
			return true;
		}
		if ( $token === '' ) {
			return false;
		}
		$response = wp_remote_post(
			'https://www.google.com/recaptcha/api/siteverify',
			array(
				'timeout' => 10,
				'body'    => array(
					'secret'   => $secret,
					'response' => $token,
					'remoteip' => self::client_ip(),
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return false;
		}
		$payload = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( empty( $payload['success'] ) ) {
			return false;
		}
		if ( isset( $payload['score'] ) && (float) $payload['score'] < 0.3 ) {
			return false;
		}
		return true;
	}

		private static function transfer_details_from_options( $options, $fallback_currency = 'CLP' ) {
		if ( ! is_array( $options ) ) {
			$options = array();
		}
		$currency = strtoupper( (string) ( $options['transfer_currency'] ?? $fallback_currency ) );
		if ( $currency === '' ) {
			$currency = strtoupper( (string) $fallback_currency );
		}
		$rows = array();
		$base = array(
			'Titular / Beneficiario' => (string) ( $options['transfer_holder'] ?? '' ),
			'Banco'                  => (string) ( $options['transfer_bank'] ?? '' ),
			'País'                   => (string) ( $options['transfer_country'] ?? '' ),
			'Moneda'                 => $currency,
			'N° de cuenta'           => (string) ( $options['transfer_account_number'] ?? '' ),
			'Tipo de cuenta'         => (string) ( $options['transfer_account_type'] ?? '' ),
			'Correo de confirmación' => (string) ( $options['transfer_confirmation_email'] ?? '' ),
		);
		foreach ( $base as $label => $value ) {
			$value = trim( (string) $value );
			if ( $value === '' ) {
				continue;
			}
			$rows[] = array(
				'label' => sanitize_text_field( $label ),
				'value' => sanitize_text_field( $value ),
			);
		}
		$extra_raw = (string) ( $options['transfer_extra_fields'] ?? '' );
		if ( $extra_raw !== '' ) {
			$lines = preg_split( '/\r\n|\r|\n/', $extra_raw );
			foreach ( $lines as $line ) {
				$line = trim( (string) $line );
				if ( $line === '' ) {
					continue;
				}
				$parts = explode( ':', $line, 2 );
				if ( count( $parts ) === 2 ) {
					$label = sanitize_text_field( trim( (string) $parts[0] ) );
					$value = sanitize_text_field( trim( (string) $parts[1] ) );
				} else {
					$label = __( 'Dato', 'agenda-lite' );
					$value = sanitize_text_field( $line );
				}
				if ( $value === '' ) {
					continue;
				}
				$rows[] = array(
					'label' => $label,
					'value' => $value,
				);
			}
		}
		return array(
			'currency'     => $currency,
			'instructions' => sanitize_textarea_field( (string) ( $options['transfer_instructions'] ?? '' ) ),
			'rows'         => $rows,
		);
	}

	private static function payment_expiration_seconds( $booking, $snapshot = null ) {
		$provider = strtolower( (string) ( $booking->payment_provider ?? '' ) );
		if ( in_array( $provider, array( 'transfer', 'onsite' ), true ) ) {
			return 0;
		}
		return 1800;
	}

	public static function init() {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function routes() {
		register_rest_route(
			'litecal/v1',
			'/event/(?P<slug>[a-zA-Z0-9-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_event' ),
				'permission_callback' => array( self::class, 'public_read_permission' ),
			)
		);

		register_rest_route(
			'litecal/v1',
			'/availability',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_availability' ),
				'permission_callback' => array( self::class, 'public_read_permission' ),
			)
		);
		register_rest_route(
			'litecal/v1',
			'/analytics/summary',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'analytics_summary' ),
				'permission_callback' => array( self::class, 'analytics_permission' ),
			)
		);
		register_rest_route(
			'litecal/v1',
			'/analytics/timeseries',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'analytics_timeseries' ),
				'permission_callback' => array( self::class, 'analytics_permission' ),
			)
		);
		register_rest_route(
			'litecal/v1',
			'/analytics/bookings',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'analytics_bookings' ),
				'permission_callback' => array( self::class, 'analytics_permission' ),
			)
			);

			register_rest_route(
				'litecal/v1',
				'/booking-nonce',
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'booking_nonce' ),
					'permission_callback' => array( self::class, 'public_read_permission' ),
				)
			);

			register_rest_route(
				'litecal/v1',
				'/bookings',
				array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'create_booking' ),
				'permission_callback' => array( self::class, 'public_write_permission' ),
			)
		);

		register_rest_route(
			'litecal/v1',
			'/payments/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'payments_webhook' ),
				'permission_callback' => array( self::class, 'webhook_permission' ),
			)
		);

		register_rest_route(
			'litecal/v1',
			'/payments/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'cancel_payment' ),
				'permission_callback' => array( self::class, 'booking_access_permission' ),
			)
		);

		register_rest_route(
			'litecal/v1',
			'/payments/resume',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'resume_payment' ),
				'permission_callback' => array( self::class, 'booking_access_permission' ),
			)
		);
		register_rest_route(
			'litecal/v1',
			'/booking/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_booking' ),
				'permission_callback' => array( self::class, 'booking_access_permission' ),
			)
		);
		register_rest_route(
			'litecal/v1',
			'/booking/(?P<id>\d+)/refresh',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'refresh_booking' ),
				'permission_callback' => array( self::class, 'booking_access_permission' ),
			)
			);
		}

		public static function get_booking( $request ) {
			$id         = (int) $request['id'];
			$event_id   = (int) $request->get_param( 'event_id' );
			$is_receipt = (string) $request->get_param( 'receipt' ) === '1';
			if ( ! $id || ( ! $event_id && ! $is_receipt ) ) {
				return self::rest_error( 'invalid', 'Datos inválidos', array( 'status' => 400 ) );
			}
			$limit = self::rate_limit( "get_booking:{$id}", 60, 60 );
			if ( is_wp_error( $limit ) ) {
				return $limit;
			}
			$booking = Bookings::get( $id );
			if ( ! $booking || ( $event_id && (int) $booking->event_id !== $event_id ) ) {
				return self::rest_error( 'not_found', 'No encontrado', array( 'status' => 404 ) );
			}
			$event = Events::get( (int) ( $booking->event_id ?? 0 ) );
			if ( ! $event ) {
				return self::rest_error( 'not_found', 'Servicio no encontrado', array( 'status' => 404 ) );
			}
			$access = self::assert_booking_access( $request, $booking );
			if ( is_wp_error( $access ) ) {
				return $access;
			}

			$request_token          = sanitize_text_field( (string) $request->get_param( 'booking_token' ) );
			$access_token_for_links = $request_token !== '' ? $request_token : self::booking_access_token( $booking );
			$employee               = null;
			if ( ! empty( $booking->employee_id ) ) {
				$employee = Employees::get( $booking->employee_id );
			}

			$pending_at             = property_exists( $booking, 'payment_pending_at' ) ? $booking->payment_pending_at : null;
			$pending_ts             = self::wp_datetime_to_ts( ! empty( $pending_at ) ? $pending_at : $booking->created_at );
			$created_ts             = self::wp_datetime_to_ts( $booking->created_at );
			$now_ts                 = self::current_ts();
			$snapshot               = Bookings::decode_snapshot( $booking );
			$payment_snapshot       = is_array( $snapshot['payment'] ?? null ) ? $snapshot['payment'] : array();
			$received_at            = sanitize_text_field( (string) ( $booking->payment_received_at ?? ( $payment_snapshot['payment_received_at'] ?? '' ) ) );
			$received_ts            = self::wp_datetime_to_ts( $received_at );
			$delay_seconds_calc     = ( $pending_ts > 0 && $received_ts > 0 ) ? max( 0, $received_ts - $pending_ts ) : 0;
			$delay_seconds_snapshot = (float) ( $payment_snapshot['payment_delay_seconds'] ?? 0 );
			$delay_minutes_snapshot = (float) ( $payment_snapshot['payment_delay_minutes'] ?? 0 );
			$payment_delay_seconds  = $delay_seconds_snapshot > 0 ? $delay_seconds_snapshot : $delay_seconds_calc;
			$payment_delay_minutes  = $delay_minutes_snapshot > 0 ? $delay_minutes_snapshot : ( $payment_delay_seconds > 0 ? round( $payment_delay_seconds / 60, 2 ) : 0 );
			$payment_late_conflict  = ! empty( $payment_snapshot['late_conflict'] );
			unset( $snapshot['files'] );

			$expiration_seconds = self::payment_expiration_seconds( $booking, $snapshot );
			$retry_seconds_left = 0;
			if ( $pending_ts > 0 ) {
				$retry_seconds_left = max( 0, $expiration_seconds - ( $now_ts - $pending_ts ) );
			}
			$transfer_details = array();
			if ( (string) $booking->payment_provider === 'transfer' ) {
				if ( ! empty( $snapshot['transfer'] ) && is_array( $snapshot['transfer'] ) ) {
					$transfer_details = $snapshot['transfer'];
				} else {
					$transfer_details = self::transfer_details_from_options( get_option( 'litecal_integrations', array() ), (string) ( $booking->payment_currency ?: 'CLP' ) );
				}
			}

			$meeting_provider        = sanitize_key( (string) ( $booking->video_provider ?? ( $snapshot['event']['location'] ?? '' ) ) );
			$paid_statuses           = array( 'paid', 'approved', 'completed', 'confirmed' );
			$requires_payment_gate   = ! empty( $booking->payment_provider ) || ( (float) ( $booking->payment_amount ?? 0 ) > 0 );
			$can_expose_meeting_link = ! $requires_payment_gate || in_array( strtolower( (string) $booking->payment_status ), $paid_statuses, true );
			$meeting_link            = $can_expose_meeting_link ? (string) ( $booking->calendar_meet_link ?? '' ) : '';

			return self::rest_response(
				'booking_found',
				'Reserva encontrada.',
				(string) $booking->status,
				array(
					'id'                         => (int) $booking->id,
					'event_id'                   => (int) $booking->event_id,
					'name'                       => $booking->name,
					'first_name'                 => $snapshot['booking']['first_name'] ?? '',
					'last_name'                  => $snapshot['booking']['last_name'] ?? '',
					'email'                      => $booking->email,
					'phone'                      => $booking->phone,
					'start'                      => $booking->start_datetime,
					'end'                        => $booking->end_datetime,
					'custom_fields'              => $booking->custom_fields ? json_decode( $booking->custom_fields, true ) : array(),
					'guests'                     => $booking->guests ? json_decode( $booking->guests, true ) : array(),
					'created_at_ts'              => $created_ts,
					'created_at'                 => $booking->created_at,
					'payment_pending_at'         => $pending_at,
					'payment_pending_at_ts'      => $pending_ts ?: null,
					'payment_received_at'        => $received_at !== '' ? $received_at : null,
					'payment_delay_seconds'      => $payment_delay_seconds,
					'payment_delay_minutes'      => $payment_delay_minutes,
					'payment_late_conflict'      => $payment_late_conflict ? 1 : 0,
					'payment_retry_seconds_left' => $retry_seconds_left,
					'payment_can_retry'          => $retry_seconds_left > 0,
					'payment_expiration_minutes' => (int) floor( $expiration_seconds / 60 ),
					'status'                     => $booking->status,
					'payment_status'             => $booking->payment_status,
					'payment_provider'           => $booking->payment_provider,
					'payment_amount'             => $booking->payment_amount,
					'payment_currency'           => $booking->payment_currency,
					'payment_reference'          => $booking->payment_reference,
					'transfer'                   => $transfer_details,
					'meet_link'                  => $meeting_link,
					'meeting_provider'           => $meeting_provider,
					'snapshot'                   => $snapshot,
					'booking_token'              => $access_token_for_links,
					'manage'                     => array(
						'policy'     => array(),
						'reschedule' => array( 'allowed' => 0 ),
						'cancel'     => array( 'allowed' => 0 ),
						'meta'       => array(),
						'urls'       => array(
							'manage'             => '',
							'reschedule'         => '',
							'cancel'             => '',
							'attendance_confirm' => '',
						),
					),
					'employee'                   => $employee ? array(
						'id'    => (int) $employee->id,
						'name'  => $employee->name,
						'email' => $employee->email,
					) : null,
				)
			);
		}

		public static function get_event( $request ) {
			$slug  = sanitize_text_field( $request['slug'] );
			$event = Events::get_by_slug( $slug );
		if ( ! $event ) {
			return self::rest_error( 'not_found', 'Servicio no encontrado', array( 'status' => 404 ) );
		}
		$employees     = Events::employees( $event->id );
		$custom_fields = json_decode( (string) ( $event->custom_fields ?? '[]' ), true );
		if ( ! is_array( $custom_fields ) ) {
			$custom_fields = array();
		}
		$custom_fields = array_values(
			array_filter(
				array_map(
					static function ( $field ) {
						if ( ! is_array( $field ) ) {
							return null;
						}
						$type    = sanitize_key( (string) ( $field['type'] ?? 'text' ) );
						$enabled = ! isset( $field['enabled'] ) || ! empty( $field['enabled'] );
						if ( ! $enabled ) {
							return null;
						}
						if ( ! array_key_exists( $type, \LiteCal\Admin\Admin::custom_field_type_labels() ) ) {
							$type = 'short_text';
						}
						$key = sanitize_key( (string) ( $field['key'] ?? '' ) );
						if ( $key === '' ) {
							return null;
						}
						$row = array(
							'key'      => $key,
							'label'    => sanitize_text_field( (string) ( $field['label'] ?? $key ) ),
							'type'     => $type !== '' ? $type : 'text',
							'required' => self::custom_field_is_structural( $type ) ? 0 : ( ! empty( $field['required'] ) ? 1 : 0 ),
						);
						if ( ! empty( $field['placeholder'] ) ) {
							$row['placeholder'] = sanitize_text_field( (string) $field['placeholder'] );
						}
						if ( ! empty( $field['options'] ) && is_array( $field['options'] ) ) {
							$row['options'] = array_values( array_map( 'sanitize_text_field', (array) $field['options'] ) );
						}
						if ( $type === 'number' ) {
							if ( isset( $field['min_value'] ) && $field['min_value'] !== '' ) {
								$row['min_value'] = (float) $field['min_value'];
							}
							if ( isset( $field['max_value'] ) && $field['max_value'] !== '' ) {
								$row['max_value'] = (float) $field['max_value'];
							}
							if ( ! empty( $field['validation_message'] ) ) {
								$row['validation_message'] = sanitize_text_field( (string) $field['validation_message'] );
							}
						}
						if ( ! empty( $field['conditional_enabled'] ) && ! empty( $field['conditional_source_key'] ) && isset( $field['conditional_value'] ) && $field['conditional_value'] !== '' ) {
							$operator = sanitize_key( (string) ( $field['conditional_operator'] ?? 'eq' ) );
							if ( ! in_array( $operator, array( 'eq', 'contains' ), true ) ) {
								$operator = 'eq';
							}
							$action = sanitize_key( (string) ( $field['conditional_action'] ?? 'show' ) );
							if ( ! in_array( $action, array( 'show', 'hide', 'required' ), true ) ) {
								$action = 'show';
							}
							$row['conditional_enabled']    = 1;
							$row['conditional_source_key'] = sanitize_key( (string) $field['conditional_source_key'] );
							$row['conditional_operator']   = $operator;
							$row['conditional_value']      = sanitize_text_field( (string) $field['conditional_value'] );
							$row['conditional_action']     = $action;
						}
						return $row;
					},
					$custom_fields
				)
			)
		);

		$event_options = json_decode( (string) ( $event->options ?? '[]' ), true );
		if ( ! is_array( $event_options ) ) {
			$event_options = array();
		}
		$public_options = array(
			'notice_hours' => max( 0, (int) ( $event_options['notice_hours'] ?? 0 ) ),
			'price_mode'   => sanitize_key( (string) ( $event_options['price_mode'] ?? 'total' ) ),
		);

		$event_dto = array(
			'id'               => (int) $event->id,
			'title'            => sanitize_text_field( (string) $event->title ),
			'slug'             => sanitize_title( (string) $event->slug ),
			'description'      => wp_kses_post( (string) ( $event->description ?? '' ) ),
			'duration'         => (int) ( $event->duration ?? 0 ),
			'price'            => (float) ( $event->price ?? 0 ),
			'currency'         => strtoupper( (string) ( $event->currency ?? 'CLP' ) ),
			'location'         => sanitize_key( (string) ( $event->location ?? '' ) ),
			'location_details' => sanitize_text_field( (string) ( $event->location_details ?? '' ) ),
			'require_payment'  => ! empty( $event->require_payment ) ? 1 : 0,
			'custom_fields'    => $custom_fields,
			'options'          => $public_options,
		);
		// One professional per service.
		if ( ! empty( $employees ) ) {
			$employees = array( reset( $employees ) );
		}

		$employees_dto = array_values(
			array_filter(
				array_map(
					static function ( $employee ) {
						if ( ! is_object( $employee ) ) {
							return null;
						}
						return array(
							'id'         => (int) ( $employee->id ?? 0 ),
							'name'       => sanitize_text_field( (string) ( $employee->name ?? '' ) ),
							'title'      => sanitize_text_field( (string) ( $employee->title ?? '' ) ),
							'avatar_url' => Helpers::avatar_url( (string) ( $employee->avatar_url ?? '' ), 'thumbnail' ),
						);
					},
					(array) $employees
				)
			)
		);
		return self::rest_response(
			'event_found',
			'Servicio encontrado.',
			'ok',
			array(
				'event'     => $event_dto,
				'employees' => $employees_dto,
			)
		);
	}

		private static function availability_rate_limit( $event_id, $date ) {
			$event_id = max( 0, (int) $event_id );
			$date_key = preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $date ) ? (string) $date : 'invalid';
			$limits   = array(
				array( 'availability_global_burst', 60, 60 ),
				array( 'availability_global_sustained', 240, 900 ),
				array( "availability_event:{$event_id}", 24, 300 ),
				array( "availability_event_day:{$event_id}:{$date_key}", 20, 60 ),
			);
			foreach ( $limits as $limit_args ) {
				$limit = self::rate_limit( $limit_args[0], $limit_args[1], $limit_args[2] );
				if ( is_wp_error( $limit ) ) {
					return $limit;
				}
			}
			return true;
		}

		public static function get_availability( $request ) {
			$event_id     = (int) $request->get_param( 'event_id' );
			$date         = sanitize_text_field( $request->get_param( 'date' ) );
			$employee_id  = (int) $request->get_param( 'employee_id' );
		$booking_id   = (int) $request->get_param( 'booking_id' );
		$duration_raw = (int) $request->get_param( 'duration_minutes' );
		$duration     = max( 0, $duration_raw );
			$step_raw     = (int) $request->get_param( 'slot_step_minutes' );
			$step_minutes = max( 0, min( 1440, $step_raw ) );
			if ( ! self::can_manage_bookings() ) {
				$limit = self::availability_rate_limit( $event_id, $date );
				if ( is_wp_error( $limit ) ) {
					return $limit;
				}
		}
		$event = Events::get( $event_id );
		if ( ! $event || empty( $date ) ) {
			return self::rest_error( 'invalid', 'Datos inválidos', array( 'status' => 400 ) );
		}
		$event_employees    = Events::employees( $event_id );
		$event_employee_ids = array_values(
			array_filter(
				array_map(
					static function ( $employee ) {
						return max( 0, (int) ( $employee->id ?? 0 ) );
					},
					(array) $event_employees
				)
			)
		);
		if ( ! empty( $event_employee_ids ) ) {
			$event_employee_ids = array( (int) reset( $event_employee_ids ) );
		}
		if ( $employee_id <= 0 && count( $event_employee_ids ) === 1 ) {
			$employee_id = (int) $event_employee_ids[0];
		}
		if ( count( $event_employee_ids ) > 1 && $employee_id <= 0 ) {
			return self::rest_response( 'availability_found', 'Selecciona un profesional para ver horarios.', 'ok', array( 'slots' => array() ) );
		}
		if ( $employee_id > 0 && ! empty( $event_employee_ids ) && ! in_array( $employee_id, $event_employee_ids, true ) ) {
			return self::rest_response( 'availability_found', 'Selecciona un profesional válido para ver horarios.', 'ok', array( 'slots' => array() ) );
		}
		if ( $duration > 0 ) {
			$event = self::event_with_duration( $event, $duration );
		}
		$slots = Availability::get_slots( $event, $employee_id, $date, $booking_id, $step_minutes );
		return self::rest_response( 'availability_found', 'Disponibilidad obtenida.', 'ok', array( 'slots' => $slots ) );
	}

	private static function sanitize_hm( $value ) {
		$time = sanitize_text_field( (string) $value );
		if ( preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $time ) ) {
			return $time;
		}
		return '';
	}

	private static function event_with_duration( $event, $duration_minutes ) {
		$event_clone           = clone $event;
		$event_clone->duration = max( 1, (int) $duration_minutes );
		return $event_clone;
	}

	private static function event_employees_for_suggestions( $event_id ) {
		$event_id = (int) $event_id;
		if ( $event_id <= 0 ) {
			return array();
		}
		$rows = Events::employees( $event_id );
		return is_array( $rows ) ? $rows : array();
	}

	private static function available_slot_for_duration( $event, $employee_id, $date, $start_hm, $duration_minutes, $exclude_booking_id = 0 ) {
		$slot_start = self::sanitize_hm( $start_hm );
		if ( '' === $slot_start ) {
			return null;
		}
		$event_for_duration = self::event_with_duration( $event, $duration_minutes );
		$public_step        = max( 1, (int) ( $event->duration ?? $duration_minutes ) );
		$slots              = Availability::get_slots( $event_for_duration, (int) $employee_id, $date, (int) $exclude_booking_id, $public_step );
		foreach ( (array) $slots as $slot_item ) {
			if ( ( $slot_item['start'] ?? '' ) === $slot_start && ( $slot_item['status'] ?? '' ) === 'available' ) {
				return $slot_item;
			}
		}
		return null;
	}

	private static function custom_field_is_structural( $type ) {
		return in_array(
			sanitize_key( (string) $type ),
			array( 'section_title', 'section_subtitle', 'separator', 'helper_text' ),
			true
		);
	}

	private static function custom_field_match_condition( $actual_value, $operator, $expected_value ) {
		$expected = strtolower( trim( (string) $expected_value ) );
		if ( $expected === '' ) {
			return false;
		}
		$operator = $operator === 'contains' ? 'contains' : 'eq';
		if ( is_array( $actual_value ) ) {
			$values = array_values(
				array_filter(
					array_map(
						static function ( $item ) {
							return strtolower( trim( (string) $item ) );
						},
						$actual_value
					),
					static function ( $item ) {
						return $item !== '';
					}
				)
			);
			if ( empty( $values ) ) {
				return false;
			}
			if ( $operator === 'eq' ) {
				return in_array( $expected, $values, true );
			}
			return strpos( implode( ' ', $values ), $expected ) !== false;
		}
		$actual = strtolower( trim( (string) $actual_value ) );
		if ( $actual === '' ) {
			return false;
		}
		if ( $operator === 'eq' ) {
			return $actual === $expected;
		}
		return strpos( $actual, $expected ) !== false;
	}

	private static function custom_field_condition_state( array $field_def, array $context_values ) {
		$required = ! empty( $field_def['required'] );
		$visible  = true;
		if ( empty( $field_def['conditional_enabled'] ) ) {
			return array(
				'visible'  => $visible,
				'required' => $required,
			);
		}
		$source_key = sanitize_key( (string) ( $field_def['conditional_source_key'] ?? '' ) );
		$value      = (string) ( $field_def['conditional_value'] ?? '' );
		if ( $source_key === '' || trim( $value ) === '' ) {
			return array(
				'visible'  => $visible,
				'required' => $required,
			);
		}
		$operator = sanitize_key( (string) ( $field_def['conditional_operator'] ?? 'eq' ) );
		if ( ! in_array( $operator, array( 'eq', 'contains' ), true ) ) {
			$operator = 'eq';
		}
		$action = sanitize_key( (string) ( $field_def['conditional_action'] ?? 'show' ) );
		if ( ! in_array( $action, array( 'show', 'hide', 'required' ), true ) ) {
			$action = 'show';
		}
		$matches = self::custom_field_match_condition( $context_values[ $source_key ] ?? '', $operator, $value );
		if ( $action === 'required' ) {
			$required = $required || $matches;
		} elseif ( $action === 'hide' ) {
			$visible = ! $matches;
		} else {
			$visible = $matches;
		}
		return array(
			'visible'  => $visible,
			'required' => $required,
		);
	}

	private static function acquire_lock( $key, $ttl = 20 ) {
		$ttl = (int) $ttl;
		if ( $ttl <= 0 ) {
			$ttl = 20;
		}
		$option_name = 'litecal_lock_' . md5( (string) $key );
		$expires_at  = time() + $ttl;
		if ( add_option( $option_name, (string) $expires_at, '', false ) ) {
			return true;
		}
		$current_expiry = (int) get_option( $option_name, 0 );
		if ( $current_expiry > 0 && $current_expiry < time() ) {
			delete_option( $option_name );
			if ( add_option( $option_name, (string) $expires_at, '', false ) ) {
				return true;
			}
		}
		return false;
	}

	private static function release_lock( $key ) {
		$option_name = 'litecal_lock_' . md5( (string) $key );
		delete_option( $option_name );
	}

	public static function dispatch_reminder_emails( $event, $payload, $start, $force = false ) {
		return self::send_emails( $event, $payload, $start, $force );
	}
}
