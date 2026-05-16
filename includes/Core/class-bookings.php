<?php
/**
 * Booking persistence and lifecycle helpers.
 *
 * @package LiteCal
 */

namespace LiteCal\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable Squiz.Commenting,WordPress.NamingConventions.ValidVariableName -- Project style preference: keep concise docs and legacy variable names without functional impact.

// phpcs:disable WordPress.PHP.YodaConditions.NotYoda,Universal.Operators.DisallowShortTernary.Found -- Project style preference; no functional impact.

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uses trusted $wpdb->prefix table names and prepares dynamic values where needed.

class Bookings {

	private static $has_pending_at_column    = null;
	private static $has_received_at_column   = null;
	private static $has_token_hash_column    = null;
	private static $has_token_created_column = null;
	private static $has_client_id_column     = null;
	private static $has_consent_meta_column  = null;
	private static $has_consent_at_column    = null;
	private static $has_attendance_columns   = null;
	private static $has_abuse_signal_columns = null;
	private static $cache_version            = null;
	private const SECRET_PREFIX              = 'litecal-sec:v1:';

	private static function secret_field_for_storage( $field, $value, array $context = array() ) {
		$field = sanitize_key( (string) $field );
		if ( ! in_array( $field, array( 'message', 'snapshot', 'snapshot_history' ), true ) ) {
			return $value;
		}
		return apply_filters( 'litecal_booking_secret_for_storage', $value, $field, $context );
	}

	private static function secret_field_from_storage( $field, $value, $booking = null ) {
		$field = sanitize_key( (string) $field );
		if ( ! in_array( $field, array( 'message', 'snapshot', 'snapshot_history' ), true ) ) {
			return $value;
		}
		$filtered = apply_filters( 'litecal_booking_secret_from_storage', $value, $field, $booking );
		if ( is_string( $filtered ) && ! self::is_secret_sealed( $filtered ) ) {
			return $filtered;
		}
		if ( is_string( $filtered ) && self::is_secret_sealed( $filtered ) ) {
			$opened = self::open_local_secret( $filtered );
			return is_string( $opened ) ? $opened : '';
		}
		return $filtered;
	}

	private static function is_secret_sealed( $value ) {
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
		if ( $value === '' || ! self::is_secret_sealed( $value ) ) {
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

	public static function prepare_secret_field_for_storage( $field, $value, array $context = array() ) {
		return self::secret_field_for_storage( $field, $value, $context );
	}

	private static function normalize_booking_row( $row ) {
		if ( ! $row ) {
			return $row;
		}
		if ( is_object( $row ) ) {
			foreach ( array( 'message', 'snapshot', 'snapshot_history' ) as $field ) {
				if ( property_exists( $row, $field ) ) {
					$row->{$field} = self::secret_field_from_storage( $field, $row->{$field}, $row );
				}
			}
			return $row;
		}
		if ( is_array( $row ) ) {
			foreach ( array( 'message', 'snapshot', 'snapshot_history' ) as $field ) {
				if ( array_key_exists( $field, $row ) ) {
					$row[ $field ] = self::secret_field_from_storage( $field, $row[ $field ], $row );
				}
			}
		}
		return $row;
	}

	private static function normalize_booking_rows( $rows ) {
		if ( ! is_array( $rows ) ) {
			return $rows;
		}
		foreach ( $rows as $index => $row ) {
			$rows[ $index ] = self::normalize_booking_row( $row );
		}
		return $rows;
	}

	private static function cache_version() {
		if ( self::$cache_version !== null ) {
			return self::$cache_version;
		}
		$version = (int) get_option( 'litecal_bookings_cache_v', 1 );
		if ( $version <= 0 ) {
			$version = 1;
		}
		self::$cache_version = $version;
		return self::$cache_version;
	}

	public static function bump_cache_version() {
		$version             = self::cache_version() + 1;
		self::$cache_version = $version;
		update_option( 'litecal_bookings_cache_v', $version, false );
	}

	private static function has_column( $column_name ) {
		global $wpdb;

		$column_name = sanitize_key( (string) $column_name );
		if ( $column_name === '' ) {
			return false;
		}

		$table     = $wpdb->prefix . 'litecal_bookings';
		$cache_key = 'litecal_bookings_columns_' . md5( $table . '|' . self::cache_version() );
		$columns   = get_transient( $cache_key );

		if ( ! is_array( $columns ) ) {
			$columns = array();
			$rows    = $wpdb->get_results( "SHOW COLUMNS FROM {$table}", ARRAY_A );
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$name = sanitize_key( (string) ( $row['Field'] ?? '' ) );
					if ( $name !== '' ) {
						$columns[ $name ] = true;
					}
				}
			}
			set_transient( $cache_key, $columns, HOUR_IN_SECONDS );
		}

		return ! empty( $columns[ $column_name ] );
	}

	private static function has_pending_at_column() {
		if ( self::$has_pending_at_column !== null ) {
			return self::$has_pending_at_column;
		}
		self::$has_pending_at_column = self::has_column( 'payment_pending_at' );
		return self::$has_pending_at_column;
	}

	private static function has_received_at_column() {
		if ( self::$has_received_at_column !== null ) {
			return self::$has_received_at_column;
		}
		self::$has_received_at_column = self::has_column( 'payment_received_at' );
		return self::$has_received_at_column;
	}

	public static function has_token_hash_column() {
		if ( self::$has_token_hash_column !== null ) {
			return self::$has_token_hash_column;
		}
		self::$has_token_hash_column = self::has_column( 'booking_token_hash' );
		return self::$has_token_hash_column;
	}

	public static function has_token_created_column() {
		if ( self::$has_token_created_column !== null ) {
			return self::$has_token_created_column;
		}
		self::$has_token_created_column = self::has_column( 'booking_token_created_at' );
		return self::$has_token_created_column;
	}

	public static function has_client_id_column() {
		if ( self::$has_client_id_column !== null ) {
			return self::$has_client_id_column;
		}
		$column                    = self::has_column( 'client_id' );
		self::$has_client_id_column = ! empty( $column );
		return self::$has_client_id_column;
	}

	public static function has_consent_meta_column() {
		if ( self::$has_consent_meta_column !== null ) {
			return self::$has_consent_meta_column;
		}
		$column                       = self::has_column( 'consent_meta' );
		self::$has_consent_meta_column = ! empty( $column );
		return self::$has_consent_meta_column;
	}

	public static function has_consent_accepted_at_column() {
		if ( self::$has_consent_at_column !== null ) {
			return self::$has_consent_at_column;
		}
		$column                     = self::has_column( 'consent_accepted_at' );
		self::$has_consent_at_column = ! empty( $column );
		return self::$has_consent_at_column;
	}

	public static function has_attendance_columns() {
		if ( self::$has_attendance_columns !== null ) {
			return self::$has_attendance_columns;
		}
		self::$has_attendance_columns = self::has_column( 'attendance_status' );
		return self::$has_attendance_columns;
	}

	public static function has_abuse_signal_columns() {
		if ( self::$has_abuse_signal_columns !== null ) {
			return self::$has_abuse_signal_columns;
		}
		self::$has_abuse_signal_columns = (
			self::has_column( 'abuse_email_key' )
			&& self::has_column( 'abuse_phone_key' )
			&& self::has_column( 'abuse_device_key' )
			&& self::has_column( 'abuse_ip_prefix' )
			&& self::has_column( 'abuse_network_key' )
			&& self::has_column( 'abuse_subject_key' )
		);
		return self::$has_abuse_signal_columns;
	}

	public static function normalize_attendance_status( $status ) {
		$status = sanitize_key( (string) $status );
		$allowed = array( 'unrecorded', 'confirmed', 'attended', 'no_show' );
		return in_array( $status, $allowed, true ) ? $status : 'unrecorded';
	}

	public static function update_attendance_status( $id, $status, $actor_user_id = 0 ) {
		if ( ! self::has_attendance_columns() ) {
			return false;
		}
		global $wpdb;
		$id     = (int) $id;
		$status = self::normalize_attendance_status( $status );
		if ( $id <= 0 ) {
			return false;
		}
		$table = $wpdb->prefix . 'litecal_bookings';
		$now   = current_time( 'mysql' );
		$data  = array(
			'attendance_status'     => $status,
			'attendance_updated_at' => $now,
			'attendance_updated_by' => (int) $actor_user_id,
			'updated_at'            => $now,
		);
		if ( $status === 'confirmed' ) {
			$data['attendance_confirmed_at'] = $now;
		}
		$updated = $wpdb->update( $table, $data, array( 'id' => $id ) );
		if ( $updated !== false ) {
			self::bump_cache_version();
		}
		return $updated;
	}

		public static function store_token_hash( $id, $hash, $created_at = null ) {
			if ( ! self::has_token_hash_column() ) {
				return false;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'litecal_bookings';
		$data  = array( 'booking_token_hash' => $hash );
		if ( self::has_token_created_column() && ! empty( $created_at ) ) {
			$data['booking_token_created_at'] = $created_at;
			}
			return $wpdb->update( $table, $data, array( 'id' => (int) $id ) );
		}

		public static function clear_access_token( $id, $clear_pending_at = false ) {
			if ( ! self::has_token_hash_column() && ! self::has_token_created_column() && ! self::has_pending_at_column() ) {
				return false;
			}
			global $wpdb;
			$table = $wpdb->prefix . 'litecal_bookings';
			$data  = array();
			if ( self::has_token_hash_column() ) {
				$data['booking_token_hash'] = null;
			}
			if ( self::has_token_created_column() ) {
				$data['booking_token_created_at'] = null;
			}
			if ( $clear_pending_at && self::has_pending_at_column() ) {
				$data['payment_pending_at'] = null;
			}
			if ( empty( $data ) ) {
				return false;
			}
			$data['updated_at'] = current_time( 'mysql' );
			$updated            = $wpdb->update( $table, $data, array( 'id' => (int) $id ) );
			if ( $updated !== false ) {
				self::bump_cache_version();
			}
			return $updated;
		}

	public static function create( $data ) {
		global $wpdb;
		$table    = $wpdb->prefix . 'litecal_bookings';
		$now      = current_time( 'mysql' );
			$defaults = array(
				'event_id'             => 0,
				'employee_id'          => null,
				'client_id'            => null,
				'start_datetime'       => '',
				'end_datetime'         => '',
				'name'                 => '',
				'email'                => '',
				'phone'                => '',
				'company'              => '',
				'message'              => '',
				'custom_fields'        => wp_json_encode( array() ),
				'consent_meta'         => null,
				'consent_accepted_at'  => null,
				'status'               => 'pending',
			'payment_status'       => 'unpaid',
			'payment_provider'     => null,
			'payment_reference'    => null,
			'payment_amount'       => 0,
			'payment_currency'     => 'CLP',
			'payment_error'        => null,
			'payment_voided'       => 0,
			'payment_received_at'  => null,
			'abuse_email_key'      => null,
			'abuse_phone_key'      => null,
			'abuse_device_key'     => null,
			'abuse_ip_prefix'      => null,
			'abuse_network_key'    => null,
			'abuse_subject_key'    => null,
			'snapshot'             => null,
			'snapshot_history'     => null,
			'snapshot_modified'    => 0,
			'snapshot_modified_at' => null,
			'snapshot_modified_by' => null,
			'video_provider'       => null,
			'video_meeting_id'     => null,
			'calendar_provider'    => null,
			'calendar_event_id'    => null,
			'calendar_meet_link'   => null,
			'created_at'           => $now,
			'updated_at'           => $now,
		);
			$data     = wp_parse_args( $data, $defaults );
			if ( ! self::has_client_id_column() ) {
				unset( $data['client_id'] );
			}
			if ( ! self::has_consent_meta_column() ) {
				unset( $data['consent_meta'] );
			}
			if ( ! self::has_consent_accepted_at_column() ) {
				unset( $data['consent_accepted_at'] );
			}
			if ( ! self::has_abuse_signal_columns() ) {
				unset(
					$data['abuse_email_key'],
					$data['abuse_phone_key'],
					$data['abuse_device_key'],
					$data['abuse_ip_prefix'],
					$data['abuse_network_key'],
					$data['abuse_subject_key']
				);
			}
			foreach ( array( 'message', 'snapshot', 'snapshot_history' ) as $secret_field ) {
				if ( array_key_exists( $secret_field, $data ) ) {
					$data[ $secret_field ] = self::secret_field_for_storage(
						$secret_field,
						$data[ $secret_field ],
						array(
							'operation' => 'create',
							'data'      => $data,
						)
					);
				}
			}
			$wpdb->insert( $table, $data );
		if ( ! empty( $data['email'] ) ) {
			self::clear_customer_removed_email( (string) $data['email'] );
		}
		self::bump_cache_version();
		return $wpdb->insert_id;
	}

		public static function update_status( $id, $status ) {
			global $wpdb;
			$table   = $wpdb->prefix . 'litecal_bookings';
			$data    = array(
				'status'     => $status,
				'updated_at' => current_time( 'mysql' ),
			);
			if ( in_array( (string) $status, array( 'cancelled', 'canceled', 'deleted', 'expired' ), true ) ) {
				if ( self::has_token_hash_column() ) {
					$data['booking_token_hash'] = null;
				}
				if ( self::has_token_created_column() ) {
					$data['booking_token_created_at'] = null;
				}
				if ( self::has_pending_at_column() ) {
					$data['payment_pending_at'] = null;
				}
			}
			$updated = $wpdb->update(
				$table,
				$data,
				array( 'id' => $id )
			);
		if ( $updated !== false ) {
			self::bump_cache_version();
		}
		return $updated;
	}

	public static function update_payment( $id, array $data ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'litecal_bookings';
		$current = self::get( $id );
		if (
			self::has_pending_at_column()
			&& isset( $data['payment_status'] )
			&& $data['payment_status'] === 'pending'
			&& ! isset( $data['payment_pending_at'] )
		) {
			if ( $current && empty( $current->payment_pending_at ) ) {
				$data['payment_pending_at'] = current_time( 'mysql' );
			} elseif ( $current && ! empty( $current->payment_pending_at ) ) {
				$data['payment_pending_at'] = $current->payment_pending_at;
			}
		}
		if ( self::has_received_at_column() && isset( $data['payment_status'] ) ) {
			$paid_statuses = array( 'paid', 'approved', 'completed', 'confirmed' );
			if ( in_array( strtolower( (string) $data['payment_status'] ), $paid_statuses, true ) ) {
				if ( ! isset( $data['payment_received_at'] ) ) {
					if ( $current && ! empty( $current->payment_received_at ) ) {
						$data['payment_received_at'] = $current->payment_received_at;
					} else {
						$data['payment_received_at'] = current_time( 'mysql' );
					}
				}
			}
		}
		$data['updated_at'] = current_time( 'mysql' );
		$updated            = $wpdb->update( $table, $data, array( 'id' => $id ) );
		if ( $updated !== false ) {
			self::bump_cache_version();
		}
		return $updated;
	}

	public static function update_calendar( $id, array $data ) {
		global $wpdb;
		$table              = $wpdb->prefix . 'litecal_bookings';
		$data['updated_at'] = current_time( 'mysql' );
		$updated            = $wpdb->update( $table, $data, array( 'id' => $id ) );
		if ( $updated !== false ) {
			self::bump_cache_version();
		}
		return $updated;
	}

	public static function all( $include_deleted = false ) {
		$cache_key = 'litecal_bookings_all_' . md5( (int) $include_deleted . '|' . self::cache_version() );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return self::normalize_booking_rows( $cached );
		}
		global $wpdb;
		$table = $wpdb->prefix . 'litecal_bookings';
		$where = $include_deleted ? '' : "WHERE status <> 'deleted'";
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} {$where} ORDER BY created_at DESC" );
		set_transient( $cache_key, $rows, 30 );
		return self::normalize_booking_rows( $rows );
	}

	public static function normalize_email_key( $email ) {
		return strtolower( trim( sanitize_email( (string) $email ) ) );
	}

	private static function customer_registry() {
		$stored = get_option( 'litecal_clients_registry', array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$normalized = array();
		foreach ( $stored as $email_key => $row ) {
			$key = self::normalize_email_key( $email_key );
			if ( $key === '' || ! is_array( $row ) ) {
				continue;
			}
			$employee_ids = array();
			foreach ( (array) ( $row['employee_ids'] ?? array() ) as $employee_id ) {
				$employee_id = (int) $employee_id;
				if ( $employee_id > 0 ) {
					$employee_ids[] = $employee_id;
				}
			}
			$normalized[ $key ] = array(
				'email_key'      => $key,
				'latest_email'   => sanitize_email( (string) ( $row['latest_email'] ?? $key ) ),
				'latest_name'    => sanitize_text_field( (string) ( $row['latest_name'] ?? '' ) ),
				'latest_phone'   => sanitize_text_field( (string) ( $row['latest_phone'] ?? '' ) ),
				'last_booking_at'=> sanitize_text_field( (string) ( $row['last_booking_at'] ?? '' ) ),
				'employee_ids'   => array_values( array_unique( $employee_ids ) ),
				'updated_at'     => sanitize_text_field( (string) ( $row['updated_at'] ?? '' ) ),
			);
		}
		return $normalized;
	}

	private static function save_customer_registry( array $registry ) {
		update_option( 'litecal_clients_registry', $registry, false );
		self::bump_cache_version();
	}

	public static function remember_customer_from_booking( $booking ) {
		if ( ! $booking ) {
			return;
		}
		$snapshot = self::decode_snapshot( $booking );
		$email_key = self::normalize_email_key(
			is_object( $booking ) ? (string) ( $booking->email ?? '' ) : (string) ( $booking['email'] ?? '' )
		);
		if ( $email_key === '' ) {
			$email_key = self::normalize_email_key( (string) ( $snapshot['booking']['email'] ?? '' ) );
		}
		if ( $email_key === '' ) {
			return;
		}
		$registry  = self::customer_registry();
		$current   = $registry[ $email_key ] ?? array();
		$name      = sanitize_text_field( is_object( $booking ) ? (string) ( $booking->name ?? '' ) : (string) ( $booking['name'] ?? '' ) );
		if ( $name === '' ) {
			$name = sanitize_text_field( (string) ( $snapshot['booking']['name'] ?? '' ) );
		}
		$phone     = sanitize_text_field( is_object( $booking ) ? (string) ( $booking->phone ?? '' ) : (string) ( $booking['phone'] ?? '' ) );
		if ( $phone === '' ) {
			$phone = sanitize_text_field( (string) ( $snapshot['booking']['phone'] ?? '' ) );
		}
		$email     = sanitize_email( is_object( $booking ) ? (string) ( $booking->email ?? '' ) : (string) ( $booking['email'] ?? '' ) );
		if ( $email === '' ) {
			$email = sanitize_email( (string) ( $snapshot['booking']['email'] ?? '' ) );
		}
		$at        = sanitize_text_field( is_object( $booking ) ? (string) ( $booking->start_datetime ?? '' ) : (string) ( $booking['start_datetime'] ?? '' ) );
		if ( $at === '' || $at === '0000-00-00 00:00:00' ) {
			$at = sanitize_text_field( is_object( $booking ) ? (string) ( $booking->created_at ?? '' ) : (string) ( $booking['created_at'] ?? '' ) );
		}
		$employee_id = (int) ( is_object( $booking ) ? ( $booking->employee_id ?? 0 ) : ( $booking['employee_id'] ?? 0 ) );
		$employee_ids = array();
		foreach ( (array) ( $current['employee_ids'] ?? array() ) as $id ) {
			$id = (int) $id;
			if ( $id > 0 ) {
				$employee_ids[] = $id;
			}
		}
		if ( $employee_id > 0 ) {
			$employee_ids[] = $employee_id;
		}
		$registry[ $email_key ] = array(
			'email_key'       => $email_key,
			'latest_email'    => $email !== '' ? $email : ( $current['latest_email'] ?? $email_key ),
			'latest_name'     => $name !== '' ? $name : ( $current['latest_name'] ?? '' ),
			'latest_phone'    => $phone !== '' ? $phone : ( $current['latest_phone'] ?? '' ),
			'last_booking_at' => $at !== '' ? $at : ( $current['last_booking_at'] ?? '' ),
			'employee_ids'    => array_values( array_unique( $employee_ids ) ),
			'updated_at'      => current_time( 'mysql' ),
		);
		self::save_customer_registry( $registry );
	}

	private static function rows_for_snapshot_email( $email_key, $employee_id = 0, $include_deleted = true ) {
		$email_key = self::normalize_email_key( $email_key );
		if ( $email_key === '' ) {
			return array();
		}
		global $wpdb;
		$table        = $wpdb->prefix . 'litecal_bookings';
		$events_table = $wpdb->prefix . 'litecal_events';
		$where        = array( 'LOWER(COALESCE(b.snapshot, \'\')) LIKE %s' );
		$params       = array( '%' . $wpdb->esc_like( $email_key ) . '%' );
		if ( (int) $employee_id > 0 ) {
			$where[]  = 'b.employee_id = %d';
			$params[] = (int) $employee_id;
		}
		if ( ! $include_deleted ) {
			$where[] = "b.status <> 'deleted'";
		}
		$sql  = "SELECT b.*, e.title AS event_title
			FROM {$table} b
			LEFT JOIN {$events_table} e ON b.event_id = e.id
			WHERE " . implode( ' AND ', $where ) . "
			ORDER BY COALESCE(NULLIF(b.start_datetime, '0000-00-00 00:00:00'), b.created_at) DESC, b.id DESC";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
		if ( empty( $rows ) ) {
			return array();
		}
		$matched_rows = array();
		foreach ( (array) $rows as $row ) {
			$snapshot_email = self::normalize_email_key( (string) ( self::decode_snapshot( $row )['booking']['email'] ?? '' ) );
			if ( $snapshot_email !== $email_key ) {
				continue;
			}
			$matched_rows[] = $row;
		}
		return $matched_rows;
	}

	private static function deleted_history_registry() {
		$stored = get_option( 'litecal_deleted_bookings_history', array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$normalized = array();
		foreach ( $stored as $email_key => $rows ) {
			$key = self::normalize_email_key( $email_key );
			if ( $key === '' || ! is_array( $rows ) ) {
				continue;
			}
			$normalized[ $key ] = array();
			foreach ( $rows as $row_key => $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$booking_id = (int) ( $row['id'] ?? 0 );
				$entry_key  = $booking_id > 0 ? (string) $booking_id : sanitize_key( (string) $row_key );
				if ( $entry_key === '' ) {
					continue;
				}
				$normalized[ $key ][ $entry_key ] = array(
					'id'            => $booking_id,
					'event_id'      => (int) ( $row['event_id'] ?? 0 ),
					'employee_id'   => (int) ( $row['employee_id'] ?? 0 ),
					'name'          => sanitize_text_field( (string) ( $row['name'] ?? '' ) ),
					'email'         => sanitize_email( (string) ( $row['email'] ?? $key ) ),
					'phone'         => sanitize_text_field( (string) ( $row['phone'] ?? '' ) ),
					'start_datetime'=> sanitize_text_field( (string) ( $row['start_datetime'] ?? '' ) ),
					'created_at'    => sanitize_text_field( (string) ( $row['created_at'] ?? '' ) ),
					'status'        => 'deleted',
					'event_title'   => sanitize_text_field( (string) ( $row['event_title'] ?? '' ) ),
					'snapshot'      => is_string( $row['snapshot'] ?? null ) ? (string) $row['snapshot'] : '',
					'deleted_at'    => sanitize_text_field( (string) ( $row['deleted_at'] ?? '' ) ),
				);
			}
		}
		return $normalized;
	}

	private static function save_deleted_history_registry( array $registry ) {
		update_option( 'litecal_deleted_bookings_history', $registry, false );
		self::bump_cache_version();
	}

	public static function remember_deleted_booking_history( $booking ) {
		if ( ! $booking ) {
			return;
		}
		$email_key = self::normalize_email_key( is_object( $booking ) ? (string) ( $booking->email ?? '' ) : (string) ( $booking['email'] ?? '' ) );
		if ( $email_key === '' ) {
			return;
		}
		$history  = self::deleted_history_registry();
		$entries  = is_array( $history[ $email_key ] ?? null ) ? $history[ $email_key ] : array();
		$id       = (int) ( is_object( $booking ) ? ( $booking->id ?? 0 ) : ( $booking['id'] ?? 0 ) );
		$key      = $id > 0 ? (string) $id : uniqid( 'deleted_', true );
		$snapshot = self::decode_snapshot( $booking );
		$raw_snap = '';
		if ( is_object( $booking ) && property_exists( $booking, 'snapshot' ) ) {
			$raw_snap = (string) ( $booking->snapshot ?? '' );
		} elseif ( is_array( $booking ) && isset( $booking['snapshot'] ) ) {
			$raw_snap = (string) $booking['snapshot'];
		}
		if ( $raw_snap === '' && ! empty( $snapshot ) ) {
			$raw_snap = (string) wp_json_encode( $snapshot );
		}
		$raw_snap = self::secret_field_for_storage(
			'snapshot',
			$raw_snap,
			array(
				'operation'  => 'remember_deleted_booking_history',
				'booking_id' => $id,
			)
		);
		$event_title = '';
		if ( ! empty( $snapshot['event']['title'] ) ) {
			$event_title = sanitize_text_field( (string) $snapshot['event']['title'] );
		}
		if ( $event_title === '' ) {
			$event_title = sanitize_text_field( (string) ( is_object( $booking ) ? ( $booking->event_title ?? '' ) : ( $booking['event_title'] ?? '' ) ) );
		}
		$entries[ $key ] = array(
			'id'             => $id,
			'event_id'       => (int) ( is_object( $booking ) ? ( $booking->event_id ?? 0 ) : ( $booking['event_id'] ?? 0 ) ),
			'employee_id'    => (int) ( is_object( $booking ) ? ( $booking->employee_id ?? 0 ) : ( $booking['employee_id'] ?? 0 ) ),
			'name'           => sanitize_text_field( (string) ( is_object( $booking ) ? ( $booking->name ?? '' ) : ( $booking['name'] ?? '' ) ) ),
			'email'          => sanitize_email( (string) ( is_object( $booking ) ? ( $booking->email ?? $email_key ) : ( $booking['email'] ?? $email_key ) ) ),
			'phone'          => sanitize_text_field( (string) ( is_object( $booking ) ? ( $booking->phone ?? '' ) : ( $booking['phone'] ?? '' ) ) ),
			'start_datetime' => sanitize_text_field( (string) ( is_object( $booking ) ? ( $booking->start_datetime ?? '' ) : ( $booking['start_datetime'] ?? '' ) ) ),
			'created_at'     => sanitize_text_field( (string) ( is_object( $booking ) ? ( $booking->created_at ?? '' ) : ( $booking['created_at'] ?? '' ) ) ),
			'status'         => 'deleted',
			'event_title'    => $event_title,
			'snapshot'       => $raw_snap,
			'deleted_at'     => current_time( 'mysql' ),
		);

		if ( count( $entries ) > 250 ) {
			uasort(
				$entries,
				static function ( $a, $b ) {
					$ad = (string) ( $a['start_datetime'] ?? '' );
					if ( $ad === '' || $ad === '0000-00-00 00:00:00' ) {
						$ad = (string) ( $a['created_at'] ?? '' );
					}
					$bd = (string) ( $b['start_datetime'] ?? '' );
					if ( $bd === '' || $bd === '0000-00-00 00:00:00' ) {
						$bd = (string) ( $b['created_at'] ?? '' );
					}
					if ( $ad === $bd ) {
						return (int) ( $b['id'] ?? 0 ) <=> (int) ( $a['id'] ?? 0 );
					}
					return strcmp( $bd, $ad );
				}
			);
			$entries = array_slice( $entries, 0, 250, true );
		}

		$history[ $email_key ] = $entries;
		self::save_deleted_history_registry( $history );
	}

	private static function deleted_history_for_email( $email_key, $employee_id = 0 ) {
		$email_key = self::normalize_email_key( $email_key );
		if ( $email_key === '' ) {
			return array();
		}
		$history = self::deleted_history_registry();
		$entries = is_array( $history[ $email_key ] ?? null ) ? $history[ $email_key ] : array();
		if ( empty( $entries ) ) {
			return array();
		}
		$rows = array();
		foreach ( $entries as $entry ) {
			$entry_employee_id = (int) ( $entry['employee_id'] ?? 0 );
			if ( (int) $employee_id > 0 && $entry_employee_id !== (int) $employee_id ) {
				continue;
			}
			$rows[] = (object) array(
				'id'             => (int) ( $entry['id'] ?? 0 ),
				'event_id'       => (int) ( $entry['event_id'] ?? 0 ),
				'employee_id'    => $entry_employee_id,
				'name'           => (string) ( $entry['name'] ?? '' ),
				'email'          => (string) ( $entry['email'] ?? $email_key ),
				'phone'          => (string) ( $entry['phone'] ?? '' ),
				'start_datetime' => (string) ( $entry['start_datetime'] ?? '' ),
				'created_at'     => (string) ( $entry['created_at'] ?? '' ),
				'status'         => 'deleted',
				'event_title'    => (string) ( $entry['event_title'] ?? '' ),
				'snapshot'       => (string) ( $entry['snapshot'] ?? '' ),
			);
		}
		return $rows;
	}

	public static function clear_deleted_history_for_email( $email, $employee_id = 0 ) {
		$email_key = self::normalize_email_key( $email );
		if ( $email_key === '' ) {
			return 0;
		}
		$history = self::deleted_history_registry();
		$entries = is_array( $history[ $email_key ] ?? null ) ? $history[ $email_key ] : array();
		if ( empty( $entries ) ) {
			return 0;
		}
		$employee_id = max( 0, (int) $employee_id );
		if ( $employee_id <= 0 ) {
			$removed = count( $entries );
			unset( $history[ $email_key ] );
			self::save_deleted_history_registry( $history );
			return (int) $removed;
		}
		$next    = array();
		$removed = 0;
		foreach ( $entries as $entry_key => $entry ) {
			$entry_employee_id = (int) ( $entry['employee_id'] ?? 0 );
			if ( $entry_employee_id === $employee_id ) {
				++$removed;
				continue;
			}
			$next[ $entry_key ] = $entry;
		}
		if ( $removed <= 0 ) {
			return 0;
		}
		if ( empty( $next ) ) {
			unset( $history[ $email_key ] );
		} else {
			$history[ $email_key ] = $next;
		}
		self::save_deleted_history_registry( $history );
		return (int) $removed;
	}

	public static function remove_customer_registry_keys( array $emails ) {
		$emails = array_values( array_unique( array_filter( array_map( array( self::class, 'normalize_email_key' ), (array) $emails ) ) ) );
		if ( empty( $emails ) ) {
			return;
		}
		$registry = self::customer_registry();
		$changed  = false;
		foreach ( $emails as $email_key ) {
			if ( isset( $registry[ $email_key ] ) ) {
				unset( $registry[ $email_key ] );
				$changed = true;
			}
		}
		if ( $changed ) {
			self::save_customer_registry( $registry );
		}
	}

	private static function customer_trash_keys() {
		$stored = get_option( 'litecal_clients_trash', array() );
		if ( is_string( $stored ) ) {
			$stored = array_filter( explode( ',', $stored ) );
		}
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$normalized = array();
		foreach ( $stored as $email ) {
			$key = self::normalize_email_key( $email );
			if ( $key !== '' ) {
				$normalized[] = $key;
			}
		}
		return array_values( array_unique( $normalized ) );
	}

	private static function customer_removed_keys() {
		$stored = get_option( 'litecal_clients_removed', array() );
		if ( is_string( $stored ) ) {
			$stored = array_filter( explode( ',', $stored ) );
		}
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$normalized = array();
		foreach ( $stored as $email ) {
			$key = self::normalize_email_key( $email );
			if ( $key !== '' ) {
				$normalized[] = $key;
			}
		}
		return array_values( array_unique( $normalized ) );
	}

	public static function is_customer_removed_email( $email ) {
		$key = self::normalize_email_key( $email );
		if ( $key === '' ) {
			return false;
		}
		return in_array( $key, self::customer_removed_keys(), true );
	}

	public static function set_customer_removed_keys( array $emails ) {
		$normalized = array();
		foreach ( $emails as $email ) {
			$key = self::normalize_email_key( $email );
			if ( $key !== '' ) {
				$normalized[] = $key;
			}
		}
		update_option( 'litecal_clients_removed', array_values( array_unique( $normalized ) ), false );
		self::bump_cache_version();
	}

	public static function clear_customer_removed_email( $email ) {
		$key = self::normalize_email_key( $email );
		if ( $key === '' ) {
			return;
		}
		$current = self::customer_removed_keys();
		if ( empty( $current ) ) {
			return;
		}
		$next = array_values( array_diff( $current, array( $key ) ) );
		if ( $next === $current ) {
			return;
		}
		update_option( 'litecal_clients_removed', $next, false );
		self::bump_cache_version();
	}

	private static function merge_customer_group_rows( $primary, $secondary ) {
		if ( ! is_object( $primary ) ) {
			return $secondary;
		}
		if ( ! is_object( $secondary ) ) {
			return $primary;
		}
		$primary->total_bookings   = (int) ( $primary->total_bookings ?? 0 ) + (int) ( $secondary->total_bookings ?? 0 );
		$primary->active_bookings  = (int) ( $primary->active_bookings ?? 0 ) + (int) ( $secondary->active_bookings ?? 0 );
		$primary->deleted_bookings = (int) ( $primary->deleted_bookings ?? 0 ) + (int) ( $secondary->deleted_bookings ?? 0 );

		$primary_latest   = (string) ( $primary->last_booking_at ?? '' );
		$secondary_latest = (string) ( $secondary->last_booking_at ?? '' );
		$primary_id       = (int) ( $primary->latest_booking_id ?? 0 );
		$secondary_id     = (int) ( $secondary->latest_booking_id ?? 0 );
		$secondary_is_newer = false;
		if ( $secondary_latest !== '' && ( $primary_latest === '' || strcmp( $secondary_latest, $primary_latest ) > 0 ) ) {
			$secondary_is_newer = true;
		} elseif ( $secondary_latest === $primary_latest && $secondary_id > $primary_id ) {
			$secondary_is_newer = true;
		}

		if ( $secondary_is_newer ) {
			foreach ( array( 'latest_booking_id', 'last_booking_at', 'latest_name', 'latest_email', 'latest_phone', 'latest_company', 'latest_status', 'latest_snapshot', 'latest_created_at' ) as $field ) {
				$primary->{$field} = $secondary->{$field} ?? ( $primary->{$field} ?? '' );
			}
		} else {
			foreach ( array( 'latest_name', 'latest_email', 'latest_phone', 'latest_company', 'latest_status', 'latest_snapshot', 'latest_created_at' ) as $field ) {
				if ( empty( $primary->{$field} ) && ! empty( $secondary->{$field} ) ) {
					$primary->{$field} = $secondary->{$field};
				}
			}
		}

		return $primary;
	}

	public static function search( $search, $page, $per_page, $only_payments = false, $status = '', $status_field = 'status', $include_deleted = false, $sort_by = 'id', $sort_dir = 'desc', $employee_id = 0 ) {
		$cache_args = array(
			'search'          => (string) $search,
			'page'            => (int) $page,
			'per_page'        => (int) $per_page,
			'only_payments'   => (int) ! empty( $only_payments ),
			'status'          => (string) $status,
			'status_field'    => (string) $status_field,
			'include_deleted' => (int) ! empty( $include_deleted ),
			'sort_by'         => (string) $sort_by,
			'sort_dir'        => (string) $sort_dir,
			'employee_id'     => (int) $employee_id,
			'v'               => self::cache_version(),
		);
		$cache_key  = 'litecal_bookings_search_' . md5( wp_json_encode( $cache_args ) );
		$cached     = get_transient( $cache_key );
		if ( is_array( $cached ) && isset( $cached['rows'] ) && isset( $cached['total'] ) ) {
			return array( $cached['rows'], (int) $cached['total'] );
		}
		global $wpdb;
		$table        = $wpdb->prefix . 'litecal_bookings';
		$events_table = $wpdb->prefix . 'litecal_events';
		$page         = max( 1, (int) $page );
		$per_page     = max( 1, (int) $per_page );
		$offset       = ( $page - 1 ) * $per_page;
		$where        = '1=1';
		$params       = array();
		if ( ! $include_deleted ) {
			$where .= " AND b.status <> 'deleted'";
		}
		if ( $only_payments ) {
			$where .= " AND (COALESCE(b.payment_voided, 0) = 0 OR b.payment_status IN ('cancelled','expired','rejected','failed')) AND (b.payment_provider IS NOT NULL OR b.payment_reference IS NOT NULL OR b.payment_status <> 'unpaid')";
		}
		if ( $status !== '' ) {
			$field = $status_field === 'payment_status' ? 'b.payment_status' : 'b.status';
			if ( $status === 'cancelled' ) {
				$where .= " AND ({$field} = 'cancelled' OR {$field} = 'canceled' OR {$field} = 'expired')";
			} else {
				$where   .= " AND {$field} = %s";
				$params[] = $status;
			}
		}
		if ( $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where   .= ' AND (b.name LIKE %s OR b.email LIKE %s OR e.title LIKE %s OR b.payment_reference LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		if ( (int) $employee_id > 0 ) {
			$where   .= ' AND b.employee_id = %d';
			$params[] = (int) $employee_id;
		}
		$count_sql    = "SELECT COUNT(*)
                FROM {$table} b
                LEFT JOIN {$events_table} e ON b.event_id = e.id
                WHERE {$where}";
		$count_params = $params;
		$total        = $count_params
			? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $count_params ) )
			: (int) $wpdb->get_var( $count_sql );

		$sort_dir  = strtolower( (string) $sort_dir ) === 'asc' ? 'ASC' : 'DESC';
		$order_map = array(
			'id'                => 'b.id',
			'client'            => 'b.name',
			'email'             => 'b.email',
			'event'             => 'e.title',
			'attendee'          => 'b.employee_id',
			'start_datetime'    => 'b.start_datetime',
			'date'              => 'b.start_datetime',
			'time'              => 'b.start_datetime',
			'status'            => 'b.status',
			'payment_status'    => 'b.payment_status',
			'provider'          => 'b.payment_provider',
			'payment_provider'  => 'b.payment_provider',
			'amount'            => 'b.payment_amount',
			'payment_amount'    => 'b.payment_amount',
			'reference'         => 'b.payment_reference',
			'payment_reference' => 'b.payment_reference',
			'created_at'        => 'b.created_at',
			'updated_at'        => 'b.updated_at',
			'payment_date'      => "COALESCE(NULLIF(b.payment_received_at, '0000-00-00 00:00:00'), b.updated_at, b.start_datetime)",
		);
		$order_by  = $order_map[ $sort_by ] ?? 'b.id';

		$sql      = "SELECT b.*, e.title as event_title
                FROM {$table} b
                LEFT JOIN {$events_table} e ON b.event_id = e.id
                WHERE {$where}
                ORDER BY {$order_by} {$sort_dir}, b.id DESC
                LIMIT %d OFFSET %d";
		$params[] = $per_page;
		$params[] = $offset;
		$rows     = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
		set_transient(
			$cache_key,
			array(
				'rows'  => $rows,
				'total' => (int) $total,
			),
			30
		);
		return array( $rows, $total );
	}

	public static function customer_search( $search, $page, $per_page, $view = 'active', $sort_by = 'last_booking_at', $sort_dir = 'desc', $employee_id = 0, array $email_whitelist = array() ) {
		$view = $view === 'trash' ? 'trash' : 'active';
		$normalized_whitelist = array();
		foreach ( (array) $email_whitelist as $email_key ) {
			$key = self::normalize_email_key( $email_key );
			if ( $key !== '' ) {
				$normalized_whitelist[] = $key;
			}
		}
		$normalized_whitelist = array_values( array_unique( $normalized_whitelist ) );
			$cache_args = array(
				'search'      => (string) $search,
				'page'        => (int) $page,
				'per_page'    => (int) $per_page,
				'view'        => (string) $view,
				'sort_by'     => (string) $sort_by,
				'sort_dir'    => (string) $sort_dir,
				'employee_id' => (int) $employee_id,
				'whitelist'   => md5( wp_json_encode( $normalized_whitelist ) ),
				'v'           => self::cache_version(),
				'identity_v'  => 5,
			);
		$cache_key  = 'litecal_customers_search_' . md5( wp_json_encode( $cache_args ) );
		$cached     = get_transient( $cache_key );
		if ( is_array( $cached ) && isset( $cached['rows'] ) && isset( $cached['total'] ) ) {
			return array( $cached['rows'], (int) $cached['total'] );
		}

		global $wpdb;
		$table     = $wpdb->prefix . 'litecal_bookings';
		$page      = max( 1, (int) $page );
		$per_page  = max( 1, (int) $per_page );
		$offset    = ( $page - 1 ) * $per_page;
		$where     = array( "TRIM(COALESCE(b.email, '')) <> ''" );
		$params    = array();
		$email_sql         = 'LOWER(TRIM(b.email))';
		$has_client_id     = self::has_client_id_column();
		$clients_table     = $wpdb->prefix . 'litecal_clients';
		$has_clients_table = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $clients_table ) ) === $clients_table );
		$customer_key_sql  = $has_client_id
				? "CASE WHEN b.client_id IS NOT NULL AND b.client_id > 0 THEN CONCAT('client:', b.client_id) ELSE CONCAT('email:', {$email_sql}) END"
				: "CONCAT('email:', {$email_sql})";
		$trashed   = self::customer_trash_keys();
		$removed   = self::customer_removed_keys();

		if ( $view === 'trash' && empty( $trashed ) ) {
			return array( array(), 0 );
		}

		if ( ! empty( $trashed ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $trashed ), '%s' ) );
			if ( $view === 'trash' ) {
				$where   [] = "{$email_sql} IN ({$placeholders})";
				$params   = array_merge( $params, $trashed );
			} else {
				$where   [] = "{$email_sql} NOT IN ({$placeholders})";
				$params   = array_merge( $params, $trashed );
			}
		}
		if ( ! empty( $removed ) ) {
			$removed_placeholders = implode( ',', array_fill( 0, count( $removed ), '%s' ) );
			$where[]              = "{$email_sql} NOT IN ({$removed_placeholders})";
			$params               = array_merge( $params, $removed );
		}
		if ( ! empty( $normalized_whitelist ) ) {
			$whitelist_placeholders = implode( ',', array_fill( 0, count( $normalized_whitelist ), '%s' ) );
			$where[]                = "{$email_sql} IN ({$whitelist_placeholders})";
			$params                 = array_merge( $params, $normalized_whitelist );
		}

		if ( (int) $employee_id > 0 ) {
			$where[]  = 'b.employee_id = %d';
			$params[] = (int) $employee_id;
		}

			if ( $search !== '' ) {
				$matching_where  = array( "TRIM(COALESCE(bs.email, '')) <> ''" );
				$matching_params = array();
			if ( (int) $employee_id > 0 ) {
				$matching_where[]  = 'bs.employee_id = %d';
				$matching_params[] = (int) $employee_id;
				}
				$like              = '%' . $wpdb->esc_like( $search ) . '%';
				$matching_where[]  = '(bs.name LIKE %s OR bs.email LIKE %s OR bs.phone LIKE %s OR bs.company LIKE %s OR bs.custom_fields LIKE %s)';
				$matching_params[] = $like;
				$matching_params[] = $like;
				$matching_params[] = $like;
				$matching_params[] = $like;
				$matching_params[] = $like;
				$matching_sql      = "SELECT DISTINCT LOWER(TRIM(bs.email)) FROM {$table} bs WHERE " . implode( ' AND ', $matching_where );
				if ( ! empty( $matching_params ) ) {
					$matching_sql = $wpdb->prepare( $matching_sql, $matching_params );
				}
				if ( $has_client_id && $has_clients_table ) {
					$client_like_sql = $wpdb->prepare(
						"SELECT id FROM {$clients_table} cs WHERE cs.full_name LIKE %s OR cs.canonical_email LIKE %s OR cs.canonical_phone LIKE %s",
						$like,
						$like,
						$like
					);
					$where[] = "({$email_sql} IN ({$matching_sql}) OR b.client_id IN ({$client_like_sql}))";
				} else {
					$where[] = "{$email_sql} IN ({$matching_sql})";
				}
			}

		$group_sql = "SELECT
				{$customer_key_sql} AS customer_key,
				MIN({$email_sql}) AS email_key,
				" . ( $has_client_id ? 'MAX(COALESCE(b.client_id, 0))' : '0' ) . " AS client_id,
				MAX(b.id) AS latest_booking_id,
				COUNT(*) AS total_bookings,
				SUM(CASE WHEN b.status <> 'deleted' THEN 1 ELSE 0 END) AS active_bookings,
				SUM(CASE WHEN b.status = 'deleted' THEN 1 ELSE 0 END) AS deleted_bookings,
				MAX(COALESCE(NULLIF(b.start_datetime, '0000-00-00 00:00:00'), b.created_at)) AS last_booking_at
			FROM {$table} b
			WHERE " . implode( ' AND ', $where ) . "
			GROUP BY {$customer_key_sql}";

		$count_sql = "SELECT COUNT(*) FROM ({$group_sql}) lc_customer_groups";
		$total     = ! empty( $params )
			? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) )
			: (int) $wpdb->get_var( $count_sql );

		$sort_dir  = strtolower( (string) $sort_dir ) === 'asc' ? 'ASC' : 'DESC';
		$order_map = array(
				'client'          => 'latest_name',
				'name'            => 'latest_name',
				'email'           => 'latest_email',
				'phone'           => 'latest_phone',
				'total_bookings'  => 'g.total_bookings',
				'active_bookings' => 'g.active_bookings',
				'last_booking_at' => 'g.last_booking_at',
		);
		$order_by         = $order_map[ $sort_by ] ?? 'g.last_booking_at';
		$client_join_sql  = ( $has_client_id && $has_clients_table ) ? "LEFT JOIN {$clients_table} c ON c.id = g.client_id" : '';
		$client_name_sql  = ( $has_client_id && $has_clients_table ) ? "COALESCE(NULLIF(c.full_name, ''), lb.name)" : 'lb.name';
		$client_email_sql = ( $has_client_id && $has_clients_table ) ? "COALESCE(NULLIF(c.canonical_email, ''), lb.email)" : 'lb.email';
		$client_phone_sql = ( $has_client_id && $has_clients_table ) ? "COALESCE(NULLIF(c.canonical_phone, ''), lb.phone)" : 'lb.phone';
		$primary_email_sql = ( $has_client_id && $has_clients_table ) ? "COALESCE(NULLIF(c.canonical_email, ''), {$client_email_sql}, g.email_key)" : 'g.email_key';
		$latest_where     = $has_client_id
				? array( '((g.client_id > 0 AND lb2.client_id = g.client_id) OR (g.client_id = 0 AND LOWER(TRIM(lb2.email)) = g.email_key))' )
				: array( 'LOWER(TRIM(lb2.email)) = g.email_key' );
		if ( (int) $employee_id > 0 ) {
			$latest_where[] = 'lb2.employee_id = %d';
		}
		$latest_join = "SELECT lb2.id
			FROM {$table} lb2
			WHERE " . implode( ' AND ', $latest_where ) . "
			ORDER BY COALESCE(NULLIF(lb2.start_datetime, '0000-00-00 00:00:00'), lb2.created_at) DESC, lb2.id DESC
			LIMIT 1";

		$sql          = "SELECT
				g.*,
				{$primary_email_sql} AS primary_email_key,
				{$client_name_sql} AS latest_name,
				{$client_email_sql} AS latest_email,
				{$client_phone_sql} AS latest_phone,
					lb.company AS latest_company,
					lb.status AS latest_status,
					lb.snapshot AS latest_snapshot,
					lb.created_at AS latest_created_at
				FROM ({$group_sql}) g
				LEFT JOIN {$table} lb ON lb.id = ({$latest_join})
				{$client_join_sql}
				ORDER BY {$order_by} {$sort_dir}, g.latest_booking_id DESC";
		$query_params = array_merge( $params, ( (int) $employee_id > 0 ? array( (int) $employee_id ) : array() ) );
		$rows                 = $wpdb->get_results( $wpdb->prepare( $sql, $query_params ) );
		$indexed_rows         = array();
		$indexed_email_keys   = array();
		$indexed_phone_keys   = array();
		$normalize_phone_key  = static function ( $phone ) {
			$phone = trim( sanitize_text_field( (string) $phone ) );
			if ( $phone === '' ) {
				return '';
			}
			$has_plus = strpos( $phone, '+' ) === 0;
			$digits   = preg_replace( '/\D+/', '', $phone );
			$digits   = is_string( $digits ) ? trim( $digits ) : '';
			if ( $digits === '' ) {
				return '';
			}
			return $has_plus ? '+' . $digits : $digits;
		};
		$email_keys_for_row   = static function ( $row ) {
			$keys = array(
				self::normalize_email_key( (string) ( $row->email_key ?? '' ) ),
				self::normalize_email_key( (string) ( $row->primary_email_key ?? '' ) ),
				self::normalize_email_key( (string) ( $row->latest_email ?? '' ) ),
			);
			return array_values( array_unique( array_filter( $keys ) ) );
		};
		$index_customer_row   = static function ( $key, $row ) use ( &$indexed_email_keys, &$indexed_phone_keys, $email_keys_for_row, $normalize_phone_key ) {
			foreach ( $email_keys_for_row( $row ) as $email_key ) {
				$indexed_email_keys[ $email_key ] = $key;
			}
			$phone_key = $normalize_phone_key( (string) ( $row->latest_phone ?? '' ) );
			if ( $phone_key !== '' ) {
				$indexed_phone_keys[ $phone_key ] = $key;
			}
		};
		foreach ( (array) $rows as $row ) {
			$primary_email_key = self::normalize_email_key( (string) ( $row->primary_email_key ?? '' ) );
			if ( $primary_email_key !== '' ) {
				$row->email_key = $primary_email_key;
			}
			$key = sanitize_text_field( (string) ( $row->customer_key ?? '' ) );
			if ( $key === '' ) {
				continue;
			}
			$existing_key = '';
			foreach ( $email_keys_for_row( $row ) as $email_key ) {
				if ( isset( $indexed_email_keys[ $email_key ] ) ) {
					$existing_key = $indexed_email_keys[ $email_key ];
					break;
				}
			}
			if ( $existing_key !== '' && isset( $indexed_rows[ $existing_key ] ) ) {
				$existing_client_id = (int) ( $indexed_rows[ $existing_key ]->client_id ?? 0 );
				$row_client_id      = (int) ( $row->client_id ?? 0 );
				if ( $row_client_id > 0 && $existing_client_id <= 0 ) {
					$row = self::merge_customer_group_rows( $row, $indexed_rows[ $existing_key ] );
					unset( $indexed_rows[ $existing_key ] );
					$indexed_rows[ $key ] = $row;
					$index_customer_row( $key, $row );
				} else {
					$indexed_rows[ $existing_key ] = self::merge_customer_group_rows( $indexed_rows[ $existing_key ], $row );
					$index_customer_row( $existing_key, $indexed_rows[ $existing_key ] );
				}
				continue;
			}
			$indexed_rows[ $key ] = $row;
			$index_customer_row( $key, $row );
		}

		$actual_booking_email_keys = array();
		$actual_email_sql = "SELECT DISTINCT {$email_sql} AS email_key FROM {$table} b WHERE " . implode( ' AND ', $where );
		$actual_email_rows = ! empty( $params )
			? $wpdb->get_col( $wpdb->prepare( $actual_email_sql, $params ) )
			: $wpdb->get_col( $actual_email_sql );
		foreach ( (array) $actual_email_rows as $actual_email_key ) {
			$actual_email_key = self::normalize_email_key( (string) $actual_email_key );
			if ( $actual_email_key !== '' ) {
				$actual_booking_email_keys[ $actual_email_key ] = true;
			}
		}

		$registry         = self::customer_registry();
		$registry_changed = false;
		if ( ! empty( $registry ) ) {
			foreach ( $registry as $email_key => $registry_row ) {
				$email_index_key    = 'email:' . $email_key;
				$registry_phone_key = $normalize_phone_key( (string) ( $registry_row['latest_phone'] ?? '' ) );
				if ( isset( $actual_booking_email_keys[ $email_key ] ) || isset( $indexed_rows[ $email_key ] ) || isset( $indexed_rows[ $email_index_key ] ) || isset( $indexed_email_keys[ $email_key ] ) || ( $registry_phone_key !== '' && isset( $indexed_phone_keys[ $registry_phone_key ] ) ) ) {
					unset( $registry[ $email_key ] );
					$registry_changed = true;
					continue;
				}
				if ( $view === 'trash' ) {
					if ( ! in_array( $email_key, $trashed, true ) ) {
						continue;
					}
				} elseif ( in_array( $email_key, $trashed, true ) ) {
					continue;
				}
				if ( in_array( $email_key, $removed, true ) ) {
					continue;
				}
				if ( ! empty( $normalized_whitelist ) && ! in_array( $email_key, $normalized_whitelist, true ) ) {
					continue;
				}
				$row_employee_ids = array_values( array_filter( array_map( 'intval', (array) ( $registry_row['employee_ids'] ?? array() ) ) ) );
				if ( (int) $employee_id > 0 && ! in_array( (int) $employee_id, $row_employee_ids, true ) ) {
					continue;
				}
				$search_haystack = strtolower(
					implode(
						' ',
						array(
							(string) ( $registry_row['latest_name'] ?? '' ),
							(string) ( $registry_row['latest_email'] ?? '' ),
							(string) ( $registry_row['latest_phone'] ?? '' ),
						)
					)
				);
				if ( $search !== '' && strpos( $search_haystack, strtolower( (string) $search ) ) === false ) {
					continue;
				}
				$placeholder = (object) array(
					'email_key'          => $email_key,
					'latest_booking_id'  => 0,
					'total_bookings'     => 0,
					'active_bookings'    => 0,
					'deleted_bookings'   => 0,
					'last_booking_at'    => (string) ( $registry_row['last_booking_at'] ?? '' ),
					'latest_name'        => (string) ( $registry_row['latest_name'] ?? '' ),
					'latest_email'       => (string) ( $registry_row['latest_email'] ?? $email_key ),
					'latest_phone'       => (string) ( $registry_row['latest_phone'] ?? '' ),
					'latest_company'     => '',
					'latest_status'      => '',
					'latest_snapshot'    => '',
					'latest_created_at'  => (string) ( $registry_row['updated_at'] ?? '' ),
					'customer_key'       => $email_index_key,
					'client_id'          => 0,
				);
				$indexed_rows[ $email_index_key ] = $placeholder;
				$indexed_email_keys[ $email_key ] = $email_index_key;
				if ( $registry_phone_key !== '' ) {
					$indexed_phone_keys[ $registry_phone_key ] = $email_index_key;
				}
			}
		}
		if ( $registry_changed ) {
			self::save_customer_registry( $registry );
		}
		$rows  = array_values( $indexed_rows );
		$total = count( $rows );
		if ( $total > 1 ) {
			$sort_key = $sort_by;
			usort(
				$rows,
				static function ( $a, $b ) use ( $sort_key, $sort_dir ) {
					$dir = $sort_dir === 'ASC' ? 1 : -1;
					switch ( $sort_key ) {
						case 'client':
						case 'name':
							$av = strtolower( (string) ( $a->latest_name ?? '' ) );
							$bv = strtolower( (string) ( $b->latest_name ?? '' ) );
							break;
						case 'email':
							$av = strtolower( (string) ( $a->email_key ?? '' ) );
							$bv = strtolower( (string) ( $b->email_key ?? '' ) );
							break;
						case 'phone':
							$av = strtolower( (string) ( $a->latest_phone ?? '' ) );
							$bv = strtolower( (string) ( $b->latest_phone ?? '' ) );
							break;
						case 'total_bookings':
							$av = (int) ( $a->total_bookings ?? 0 );
							$bv = (int) ( $b->total_bookings ?? 0 );
							break;
						case 'active_bookings':
							$av = (int) ( $a->active_bookings ?? 0 );
							$bv = (int) ( $b->active_bookings ?? 0 );
							break;
						case 'last_booking_at':
						default:
							$av = (string) ( $a->last_booking_at ?? '' );
							$bv = (string) ( $b->last_booking_at ?? '' );
							break;
					}
					if ( $av === $bv ) {
						return ( (int) ( $b->latest_booking_id ?? 0 ) <=> (int) ( $a->latest_booking_id ?? 0 ) );
					}
					return $av < $bv ? -1 * $dir : 1 * $dir;
				}
			);
		}
		$rows = array_slice( $rows, $offset, $per_page );

		set_transient(
			$cache_key,
			array(
				'rows'  => $rows,
				'total' => (int) $total,
			),
			30
		);

		return array( $rows, $total );
	}

	public static function customer_history( $email, $employee_id = 0, $include_deleted = true ) {
		$email_key = self::normalize_email_key( $email );
		if ( $email_key === '' ) {
			return array();
		}
		$cache_args = array(
			'email'           => $email_key,
			'employee_id'     => (int) $employee_id,
			'include_deleted' => (int) $include_deleted,
			'v'               => self::cache_version(),
		);
		$cache_key  = 'litecal_customer_history_' . md5( wp_json_encode( $cache_args ) );
		$cached     = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return self::normalize_booking_rows( $cached );
		}

		global $wpdb;
		$table        = $wpdb->prefix . 'litecal_bookings';
		$events_table = $wpdb->prefix . 'litecal_events';
		$where        = array( 'LOWER(TRIM(b.email)) = %s' );
		$params       = array( $email_key );
		if ( (int) $employee_id > 0 ) {
			$where[]  = 'b.employee_id = %d';
			$params[] = (int) $employee_id;
		}
		if ( ! $include_deleted ) {
			$where[] = "b.status <> 'deleted'";
		}

		$sql  = "SELECT b.*, e.title AS event_title
			FROM {$table} b
			LEFT JOIN {$events_table} e ON b.event_id = e.id
			WHERE " . implode( ' AND ', $where ) . "
			ORDER BY COALESCE(NULLIF(b.start_datetime, '0000-00-00 00:00:00'), b.created_at) DESC, b.id DESC";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
		$snapshot_rows = self::rows_for_snapshot_email( $email_key, (int) $employee_id, (bool) $include_deleted );
		if ( ! empty( $snapshot_rows ) ) {
			$existing_ids = array();
			foreach ( (array) $rows as $row ) {
				$row_id = (int) ( $row->id ?? 0 );
				if ( $row_id > 0 ) {
					$existing_ids[ $row_id ] = true;
				}
			}
			foreach ( $snapshot_rows as $snapshot_row ) {
				$snapshot_row_id = (int) ( $snapshot_row->id ?? 0 );
				if ( $snapshot_row_id > 0 && isset( $existing_ids[ $snapshot_row_id ] ) ) {
					continue;
				}
				$rows[] = $snapshot_row;
			}
			if ( count( $rows ) > 1 ) {
				usort(
					$rows,
					static function ( $a, $b ) {
						$ad = (string) ( $a->start_datetime ?? '' );
						if ( $ad === '' || $ad === '0000-00-00 00:00:00' ) {
							$ad = (string) ( $a->created_at ?? '' );
						}
						$bd = (string) ( $b->start_datetime ?? '' );
						if ( $bd === '' || $bd === '0000-00-00 00:00:00' ) {
							$bd = (string) ( $b->created_at ?? '' );
						}
						if ( $ad === $bd ) {
							return (int) ( $b->id ?? 0 ) <=> (int) ( $a->id ?? 0 );
						}
						return strcmp( $bd, $ad );
					}
				);
			}
		}

		if ( $include_deleted ) {
			$archived_rows = self::deleted_history_for_email( $email_key, (int) $employee_id );
			if ( ! empty( $archived_rows ) ) {
				$existing_ids = array();
				foreach ( $rows as $row ) {
					$row_id = (int) ( $row->id ?? 0 );
					if ( $row_id > 0 ) {
						$existing_ids[ $row_id ] = true;
					}
				}
				foreach ( $archived_rows as $archived_row ) {
					$archived_id = (int) ( $archived_row->id ?? 0 );
					if ( $archived_id > 0 && isset( $existing_ids[ $archived_id ] ) ) {
						continue;
					}
					$rows[] = $archived_row;
				}
				usort(
					$rows,
					static function ( $a, $b ) {
						$ad = (string) ( $a->start_datetime ?? '' );
						if ( $ad === '' || $ad === '0000-00-00 00:00:00' ) {
							$ad = (string) ( $a->created_at ?? '' );
						}
						$bd = (string) ( $b->start_datetime ?? '' );
						if ( $bd === '' || $bd === '0000-00-00 00:00:00' ) {
							$bd = (string) ( $b->created_at ?? '' );
						}
						if ( $ad === $bd ) {
							return (int) ( $b->id ?? 0 ) <=> (int) ( $a->id ?? 0 );
						}
						return strcmp( $bd, $ad );
					}
				);
			}
		}
		set_transient( $cache_key, $rows, 30 );
		return self::normalize_booking_rows( $rows );
	}

	public static function customer_history_by_client_id( $client_id, $employee_id = 0, $include_deleted = true ) {
		$client_id = (int) $client_id;
		if ( $client_id <= 0 || ! self::has_client_id_column() ) {
			return array();
		}
		$cache_args = array(
			'client_id'       => $client_id,
			'employee_id'     => (int) $employee_id,
			'include_deleted' => (int) $include_deleted,
			'v'               => self::cache_version(),
		);
		$cache_key = 'litecal_customer_history_client_' . md5( wp_json_encode( $cache_args ) );
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return self::normalize_booking_rows( $cached );
		}

		global $wpdb;
		$table        = $wpdb->prefix . 'litecal_bookings';
		$events_table = $wpdb->prefix . 'litecal_events';
		$where        = array( 'b.client_id = %d' );
		$params       = array( $client_id );
		if ( (int) $employee_id > 0 ) {
			$where[]  = 'b.employee_id = %d';
			$params[] = (int) $employee_id;
		}
		if ( ! $include_deleted ) {
			$where[] = "b.status <> 'deleted'";
		}
		$sql = "SELECT b.*, e.title AS event_title
			FROM {$table} b
			LEFT JOIN {$events_table} e ON b.event_id = e.id
			WHERE " . implode( ' AND ', $where ) . "
			ORDER BY COALESCE(NULLIF(b.start_datetime, '0000-00-00 00:00:00'), b.created_at) DESC, b.id DESC";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
		$rows = is_array( $rows ) ? $rows : array();
		set_transient( $cache_key, $rows, 30 );
		return self::normalize_booking_rows( $rows );
	}

	public static function customer_booking_ids_by_email( $email, $employee_id = 0, $include_deleted = true ) {
		$email_key = self::normalize_email_key( $email );
		if ( $email_key === '' ) {
			return array();
		}
		global $wpdb;
		$table  = $wpdb->prefix . 'litecal_bookings';
		$where  = array( 'LOWER(TRIM(email)) = %s' );
		$params = array( $email_key );
		if ( (int) $employee_id > 0 ) {
			$where[]  = 'employee_id = %d';
			$params[] = (int) $employee_id;
		}
		if ( ! $include_deleted ) {
			$where[] = "status <> 'deleted'";
		}
		$sql = "SELECT id FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY id ASC';
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, $params ) ) );
		foreach ( self::rows_for_snapshot_email( $email_key, (int) $employee_id, (bool) $include_deleted ) as $row ) {
			$row_id = (int) ( $row->id ?? 0 );
			if ( $row_id > 0 ) {
				$ids[] = $row_id;
			}
		}
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	public static function customer_email_keys( $view = 'active', $employee_id = 0 ) {
		$view      = $view === 'trash' ? 'trash' : 'active';
		global $wpdb;
		$table     = $wpdb->prefix . 'litecal_bookings';
		$where     = array( "TRIM(COALESCE(b.email, '')) <> ''" );
		$params    = array();
		$email_sql = 'LOWER(TRIM(b.email))';
		$trashed   = self::customer_trash_keys();
		$removed   = self::customer_removed_keys();
		if ( (int) $employee_id > 0 ) {
			$where[]  = 'b.employee_id = %d';
			$params[] = (int) $employee_id;
		}
		$sql    = "SELECT {$email_sql} AS email_key
			FROM {$table} b
			WHERE " . implode( ' AND ', $where ) . "
			GROUP BY {$email_sql}";
		if ( ! empty( $params ) ) {
			$sql = $wpdb->prepare( $sql, $params );
		}
		$emails = array_values( array_filter( array_map( 'strval', (array) $wpdb->get_col( $sql ) ) ) );
		$registry = self::customer_registry();
		if ( ! empty( $registry ) ) {
			foreach ( $registry as $email_key => $registry_row ) {
				$row_employee_ids = array_values( array_filter( array_map( 'intval', (array) ( $registry_row['employee_ids'] ?? array() ) ) ) );
				if ( (int) $employee_id > 0 && ! in_array( (int) $employee_id, $row_employee_ids, true ) ) {
					continue;
				}
				$emails[] = $email_key;
			}
		}
		$emails = array_values( array_unique( array_map( array( self::class, 'normalize_email_key' ), $emails ) ) );
		if ( ! empty( $removed ) ) {
			$emails = array_values( array_diff( $emails, $removed ) );
		}
		if ( $view === 'trash' ) {
			if ( empty( $trashed ) ) {
				return array();
			}
			return array_values( array_intersect( $emails, $trashed ) );
		}
		if ( empty( $trashed ) ) {
			return $emails;
		}
		return array_values( array_diff( $emails, $trashed ) );
	}

	public static function in_range( $start_datetime, $end_datetime, $include_deleted = false, $employee_id = 0 ) {
		$cache_key = 'litecal_bookings_range_' . md5( $start_datetime . '|' . $end_datetime . '|' . (int) $include_deleted . '|' . (int) $employee_id . '|' . self::cache_version() );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return self::normalize_booking_rows( $cached );
		}
		global $wpdb;
		$table        = $wpdb->prefix . 'litecal_bookings';
		$events_table = $wpdb->prefix . 'litecal_events';
		$where        = 'b.start_datetime >= %s AND b.start_datetime < %s';
		$params       = array( $start_datetime, $end_datetime );
		if ( ! $include_deleted ) {
			$where .= " AND b.status <> 'deleted'";
		}
		if ( (int) $employee_id > 0 ) {
			$where   .= ' AND b.employee_id = %d';
			$params[] = (int) $employee_id;
		}
		$sql  = "SELECT b.*, e.title as event_title
                FROM {$table} b
                LEFT JOIN {$events_table} e ON b.event_id = e.id
                WHERE {$where}
                ORDER BY b.start_datetime ASC, b.id DESC";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
		set_transient( $cache_key, $rows, 30 );
		return self::normalize_booking_rows( $rows );
	}

	public static function get( $id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'litecal_bookings';
		return self::normalize_booking_row( $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ) );
	}

	public static function delete_ids( array $ids ) {
		global $wpdb;
		$table = $wpdb->prefix . 'litecal_bookings';
		$ids   = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return 0;
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$query        = $wpdb->prepare( "UPDATE {$table} SET status = 'deleted', updated_at = %s WHERE id IN ({$placeholders})", array_merge( array( current_time( 'mysql' ) ), $ids ) );
		$result       = $wpdb->query( $query );
		if ( $result !== false ) {
			self::bump_cache_version();
		}
		return $result;
	}

	public static function delete_permanent( $id ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'litecal_bookings';
		$deleted = $wpdb->delete( $table, array( 'id' => (int) $id ) );
		if ( $deleted !== false ) {
			self::bump_cache_version();
		}
		return $deleted;
	}

	public static function decode_snapshot( $booking ) {
		if ( empty( $booking ) ) {
			return array();
		}
		$raw = '';
		if ( is_object( $booking ) && property_exists( $booking, 'snapshot' ) ) {
			$raw = (string) $booking->snapshot;
		} elseif ( is_array( $booking ) && isset( $booking['snapshot'] ) ) {
			$raw = (string) $booking['snapshot'];
		}
		if ( $raw === '' ) {
			return array();
		}
		$raw  = (string) self::secret_field_from_storage( 'snapshot', $raw, $booking );
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : array();
	}

	public static function decode_snapshot_history( $booking ) {
		if ( empty( $booking ) ) {
			return array();
		}
		$raw = '';
		if ( is_object( $booking ) && property_exists( $booking, 'snapshot_history' ) ) {
			$raw = (string) $booking->snapshot_history;
		} elseif ( is_array( $booking ) && isset( $booking['snapshot_history'] ) ) {
			$raw = (string) $booking['snapshot_history'];
		}
		if ( $raw === '' ) {
			return array();
		}
		$raw  = (string) self::secret_field_from_storage( 'snapshot_history', $raw, $booking );
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : array();
	}

	public static function update_snapshot( $id, array $snapshot, ?array $history_entry = null ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'litecal_bookings';
		$current = self::get( $id );
		$history = array();
		if ( $current && property_exists( $current, 'snapshot_history' ) && ! empty( $current->snapshot_history ) ) {
			$decoded = self::decode_snapshot_history( $current );
			if ( is_array( $decoded ) ) {
				$history = $decoded;
			}
		}
		if ( $history_entry ) {
			$history[] = $history_entry;
		}
		$updated = $wpdb->update(
			$table,
			array(
				'snapshot'             => self::secret_field_for_storage( 'snapshot', wp_json_encode( $snapshot ), array( 'operation' => 'update_snapshot' ) ),
				'snapshot_history'     => $history ? self::secret_field_for_storage( 'snapshot_history', wp_json_encode( $history ), array( 'operation' => 'update_snapshot' ) ) : null,
				'snapshot_modified'    => 1,
				'snapshot_modified_at' => current_time( 'mysql' ),
				'snapshot_modified_by' => get_current_user_id(),
				'updated_at'           => current_time( 'mysql' ),
			),
			array( 'id' => (int) $id )
		);
		if ( $updated !== false ) {
			self::bump_cache_version();
		}
		return $updated;
	}

	public static function cleanup_stale_payments( $minutes = 30 ) {
		global $wpdb;
		$table   = $wpdb->prefix . 'litecal_bookings';
		$minutes = (int) $minutes;
		if ( $minutes <= 0 ) {
			$minutes = 10;
		}
		$default_cutoff_ts   = (int) current_datetime()->getTimestamp() - ( $minutes * 60 );
		$default_cutoff      = wp_date( 'Y-m-d H:i:s', $default_cutoff_ts );
		$compare_column      = self::has_pending_at_column() ? 'IFNULL(payment_pending_at, created_at)' : 'created_at';
			$expired_default_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM {$table}
	                 WHERE payment_status = 'pending' AND payment_provider IS NOT NULL AND payment_provider NOT IN ('transfer','onsite') AND {$compare_column} < %s",
					$default_cutoff
				)
			);
			$updated_default     = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table}
	                 SET payment_status = 'cancelled', payment_error = 'Pago cancelado por tiempo limite', payment_voided = 0, status = 'cancelled', updated_at = %s
	                 WHERE payment_status = 'pending' AND payment_provider IS NOT NULL AND payment_provider NOT IN ('transfer','onsite') AND {$compare_column} < %s",
					current_time( 'mysql' ),
					$default_cutoff
			)
		);
		$updated_total       = max( 0, (int) $updated_default );
		if ( $updated_total > 0 ) {
			self::bump_cache_version();
				$expired_ids = array_values( array_unique( array_map( 'intval', $expired_default_ids ?: array() ) ) );
				if ( ! empty( $expired_ids ) ) {
					foreach ( $expired_ids as $expired_id ) {
						self::clear_access_token( $expired_id, true );
					}
					do_action( 'litecal_bookings_expired', $expired_ids );
				}
			}
	}

	public static function exists_overlap( $employee_id, $start, $end ) {
		global $wpdb;
		$table = $wpdb->prefix . 'litecal_bookings';
		$sql   = $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE employee_id = %d AND status IN ('pending','confirmed') AND ((start_datetime < %s AND end_datetime > %s) OR (start_datetime >= %s AND start_datetime < %s))",
			$employee_id,
			$end,
			$start,
			$start,
			$end
		);
		return (int) $wpdb->get_var( $sql ) > 0;
	}

	public static function by_date( $event_id, $employee_id, $date, $exclude_id = 0 ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'litecal_bookings';
		$where  = 'DATE(start_datetime) = %s';
		$params = array( $date );
		if ( ! empty( $employee_id ) ) {
			$where   .= ' AND (employee_id = %d OR (event_id = %d AND (employee_id IS NULL OR employee_id = 0)))';
			$params[] = (int) $employee_id;
			$params[] = (int) $event_id;
		} else {
			$where   .= ' AND event_id = %d';
			$params[] = (int) $event_id;
		}
		if ( ! empty( $exclude_id ) ) {
			$where   .= ' AND id <> %d';
			$params[] = (int) $exclude_id;
		}
		$where .= " AND status <> 'deleted'";
		$sql    = $wpdb->prepare( "SELECT start_datetime, end_datetime, status, snapshot FROM {$table} WHERE {$where}", $params );
		return $wpdb->get_results( $sql );
	}

	public static function has_reschedule_overlap( $employee_id, $event_id, $start, $end, $exclude_id = 0 ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'litecal_bookings';
		$where  = array();
		$params = array();

		if ( ! empty( $employee_id ) ) {
			$where[]  = '(employee_id = %d OR (event_id = %d AND (employee_id IS NULL OR employee_id = 0)))';
			$params[] = (int) $employee_id;
			$params[] = (int) $event_id;
		} else {
			$where[]  = 'event_id = %d';
			$params[] = (int) $event_id;
		}

		$where[]  = "status NOT IN ('cancelled','canceled','deleted','expired')";
		$where[]  = 'start_datetime < %s';
		$params[] = $end;
		$where[]  = 'end_datetime > %s';
		$params[] = $start;

		if ( ! empty( $exclude_id ) ) {
			$where[]  = 'id <> %d';
			$params[] = (int) $exclude_id;
		}

		$sql      = "SELECT COUNT(*) FROM {$table} WHERE " . implode( ' AND ', $where );
		$prepared = $wpdb->prepare( $sql, $params );
		return (int) $wpdb->get_var( $prepared ) > 0;
	}
}
