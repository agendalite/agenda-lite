<?php
/**
 * Canonical client identity and backfill helpers.
 *
 * @package LiteCal
 */

namespace LiteCal\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Uses plugin-owned tables with trusted names.

class Clients {

	private const BACKFILL_THROTTLE_OPTION = 'litecal_clients_backfill_last';
	private const BACKFILL_DONE_OPTION     = 'litecal_clients_backfill_done_at';
	private const IDENTITY_EVENTS_OPTION   = 'litecal_client_identity_events';
	private const RECONCILE_THROTTLE_OPTION = 'litecal_clients_reconcile_last';
	private const BACKFILL_INTERVAL        = 30;

	private static $tables_ready          = null;
	private static $has_bookings_client_id = null;

	private static function table_clients() {
		global $wpdb;
		return $wpdb->prefix . 'litecal_clients';
	}

	private static function table_identifiers() {
		global $wpdb;
		return $wpdb->prefix . 'litecal_client_identifiers';
	}

	private static function table_bookings() {
		global $wpdb;
		return $wpdb->prefix . 'litecal_bookings';
	}

	public static function normalize_email( $email ) {
		return strtolower( trim( sanitize_email( (string) $email ) ) );
	}

	public static function normalize_phone( $phone ) {
		$raw = trim( sanitize_text_field( (string) $phone ) );
		if ( $raw === '' ) {
			return '';
		}
		$has_plus  = strpos( $raw, '+' ) === 0;
		$normalized = preg_replace( '/\D+/', '', $raw );
		$normalized = is_string( $normalized ) ? trim( $normalized ) : '';
		if ( $normalized === '' ) {
			return '';
		}
		if ( $has_plus ) {
			return '+' . $normalized;
		}
		return $normalized;
	}

	public static function normalize_document_identifier( $value ) {
		$raw = strtoupper( trim( sanitize_text_field( (string) $value ) ) );
		if ( $raw === '' ) {
			return '';
		}
		$normalized = preg_replace( '/[^A-Z0-9]/', '', $raw );
		return is_string( $normalized ) ? trim( $normalized ) : '';
	}

	private static function document_field_keys() {
		return array(
			'document',
			'documento',
			'document_number',
			'documento_identidad',
			'identification',
			'identificacion',
			'id_number',
			'national_id',
			'tax_id',
			'rut',
			'dni',
			'nie',
			'nif',
			'cedula',
			'cedula_identidad',
			'cédula',
			'pasaporte',
			'passport',
		);
	}

	private static function document_label_patterns() {
		return array(
			'documento',
			'document',
			'identificacion',
			'identificación',
			'identification',
			'id number',
			'national id',
			'tax id',
			'rut',
			'dni',
			'nie',
			'nif',
			'cedula',
			'cédula',
			'pasaporte',
			'passport',
		);
	}

	private static function extract_document_identifiers( array $custom_fields, array $field_defs = array() ) {
		$defs_by_key = array();
		foreach ( $field_defs as $field_def ) {
			if ( ! is_array( $field_def ) ) {
				continue;
			}
			$key = sanitize_key( (string) ( $field_def['key'] ?? '' ) );
			if ( $key !== '' ) {
				$defs_by_key[ $key ] = $field_def;
			}
		}

		$out = array();
		$document_keys = self::document_field_keys();
		$label_patterns = self::document_label_patterns();
		foreach ( $custom_fields as $key => $value ) {
			$field_key = sanitize_key( (string) $key );
			if ( $field_key === '' || is_array( $value ) ) {
				continue;
			}
			$label = '';
			if ( isset( $defs_by_key[ $field_key ] ) ) {
				$label = strtolower( remove_accents( sanitize_text_field( (string) ( $defs_by_key[ $field_key ]['label'] ?? '' ) ) ) );
			}
			$key_matches = in_array( $field_key, $document_keys, true );
			$label_matches = false;
			foreach ( $label_patterns as $pattern ) {
				if ( $label !== '' && strpos( $label, remove_accents( $pattern ) ) !== false ) {
					$label_matches = true;
					break;
				}
			}
			if ( ! $key_matches && ! $label_matches ) {
				continue;
			}
			$normalized = self::normalize_document_identifier( $value );
			if ( $normalized !== '' ) {
				$out[] = array(
					'type'  => 'document',
					'value' => $normalized,
				);
			}
		}
		return $out;
	}

	private static function identifier_hash( $type, $value ) {
		$type  = sanitize_key( (string) $type );
		$value = trim( (string) $value );
		if ( $type === '' || $value === '' ) {
			return '';
		}
		return hash( 'sha256', $type . '|' . strtolower( $value ) );
	}

	private static function has_bookings_client_id() {
		if ( self::$has_bookings_client_id !== null ) {
			return self::$has_bookings_client_id;
		}
		global $wpdb;
		$table                         = self::table_bookings();
		$column                        = $wpdb->get_var( "SHOW COLUMNS FROM {$table} LIKE 'client_id'" );
		self::$has_bookings_client_id = ! empty( $column );
		return self::$has_bookings_client_id;
	}

	public static function tables_ready() {
		if ( self::$tables_ready !== null ) {
			return self::$tables_ready;
		}
		global $wpdb;
		$clients      = self::table_clients();
		$identifiers  = self::table_identifiers();
		$clients_ok   = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $clients ) ) === $clients;
		$ident_ok     = (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $identifiers ) ) === $identifiers;
		self::$tables_ready = $clients_ok && $ident_ok;
		return self::$tables_ready;
	}

	public static function find_client_id_by_identifier( $type, $value ) {
		$type  = sanitize_key( (string) $type );
		$value = trim( (string) $value );
		if ( $type === '' || $value === '' || ! self::tables_ready() ) {
			return 0;
		}
		$hash = self::identifier_hash( $type, $value );
		if ( $hash === '' ) {
			return 0;
		}
		global $wpdb;
		$table = self::table_identifiers();
		$id    = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT client_id FROM {$table} WHERE id_type = %s AND id_hash = %s LIMIT 1",
				$type,
				$hash
			)
		);
		return $id > 0 ? $id : 0;
	}

	private static function find_client_id_by_canonical_contact( $type, $value, $exclude_client_id = 0 ) {
		$type              = sanitize_key( (string) $type );
		$exclude_client_id = (int) $exclude_client_id;
		if ( ! self::tables_ready() ) {
			return 0;
		}
		$is_email = false;
		if ( $type === 'email' ) {
			$value  = self::normalize_email( $value );
			$is_email = true;
		} elseif ( $type === 'phone' ) {
			$value  = self::normalize_phone( $value );
		} else {
			return 0;
		}
		if ( $value === '' ) {
			return 0;
		}

		global $wpdb;
		$table = esc_sql( self::table_clients() );
		if ( $exclude_client_id > 0 && $is_email ) {
			$id = (int) $wpdb->get_var(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from the plugin clients table and is escaped before interpolation.
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE canonical_email = %s AND status <> 'merged' AND id <> %d ORDER BY COALESCE(last_booking_at, created_at) DESC, id ASC LIMIT 1",
					$value,
					$exclude_client_id
				)
			);
		} elseif ( $exclude_client_id > 0 ) {
			$id = (int) $wpdb->get_var(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from the plugin clients table and is escaped before interpolation.
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE canonical_phone = %s AND status <> 'merged' AND id <> %d ORDER BY COALESCE(last_booking_at, created_at) DESC, id ASC LIMIT 1",
					$value,
					$exclude_client_id
				)
			);
		} elseif ( $is_email ) {
			$id = (int) $wpdb->get_var(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from the plugin clients table and is escaped before interpolation.
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE canonical_email = %s AND status <> 'merged' ORDER BY COALESCE(last_booking_at, created_at) DESC, id ASC LIMIT 1",
					$value
				)
			);
		} else {
			$id = (int) $wpdb->get_var(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from the plugin clients table and is escaped before interpolation.
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE canonical_phone = %s AND status <> 'merged' ORDER BY COALESCE(last_booking_at, created_at) DESC, id ASC LIMIT 1",
					$value
				)
			);
		}
		return $id > 0 ? $id : 0;
	}

	private static function create_client( array $args ) {
		if ( ! self::tables_ready() ) {
			return 0;
		}
		global $wpdb;
		$table       = self::table_clients();
		$now         = current_time( 'mysql' );
		$full_name   = sanitize_text_field( (string) ( $args['full_name'] ?? '' ) );
		$first_name  = sanitize_text_field( (string) ( $args['first_name'] ?? '' ) );
		$last_name   = sanitize_text_field( (string) ( $args['last_name'] ?? '' ) );
		$email       = self::normalize_email( $args['email'] ?? '' );
		$phone       = self::normalize_phone( $args['phone'] ?? '' );
		$source      = sanitize_key( (string) ( $args['source'] ?? 'booking' ) );
		if ( $source === '' ) {
			$source = 'booking';
		}
		$last_booking_at = sanitize_text_field( (string) ( $args['last_booking_at'] ?? '' ) );
		if ( $last_booking_at === '' ) {
			$last_booking_at = $now;
		}

		$existing_id = $email !== '' ? self::find_client_id_by_canonical_contact( 'email', $email ) : 0;
		if ( $existing_id <= 0 && $email === '' && $phone !== '' ) {
			$existing_id = self::find_client_id_by_canonical_contact( 'phone', $phone );
		}
		if ( $existing_id > 0 ) {
			self::update_client(
				$existing_id,
				array(
					'email'           => $email,
					'phone'           => $phone,
					'full_name'       => $full_name,
					'first_name'      => $first_name,
					'last_name'       => $last_name,
					'last_booking_at' => $last_booking_at,
				)
			);
			return $existing_id;
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'canonical_email' => $email !== '' ? $email : null,
				'canonical_phone' => $phone !== '' ? $phone : null,
				'full_name'       => $full_name !== '' ? $full_name : null,
				'first_name'      => $first_name !== '' ? $first_name : null,
				'last_name'       => $last_name !== '' ? $last_name : null,
				'source'          => $source,
				'status'          => 'active',
				'last_booking_at' => $last_booking_at,
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);

		if ( false === $inserted ) {
			return 0;
		}

		return (int) $wpdb->insert_id;
	}

	private static function update_client( $client_id, array $args ) {
		$client_id = (int) $client_id;
		if ( $client_id <= 0 || ! self::tables_ready() ) {
			return;
		}
		global $wpdb;
		$table = self::table_clients();
		$now   = current_time( 'mysql' );
		$current = $wpdb->get_row(
			$wpdb->prepare( "SELECT canonical_email, canonical_phone, full_name, first_name, last_name FROM {$table} WHERE id = %d LIMIT 1", $client_id ),
			ARRAY_A
		);
		$current = is_array( $current ) ? $current : array();

		$update = array(
			'updated_at' => $now,
		);

		$email = self::normalize_email( $args['email'] ?? '' );
		if ( $email !== '' && trim( (string) ( $current['canonical_email'] ?? '' ) ) === '' ) {
			$update['canonical_email'] = $email;
		}
		$phone = self::normalize_phone( $args['phone'] ?? '' );
		if ( $phone !== '' && trim( (string) ( $current['canonical_phone'] ?? '' ) ) === '' ) {
			$update['canonical_phone'] = $phone;
		}
		$full_name = sanitize_text_field( (string) ( $args['full_name'] ?? '' ) );
		if ( $full_name !== '' && trim( (string) ( $current['full_name'] ?? '' ) ) === '' ) {
			$update['full_name'] = $full_name;
		}
		$first_name = sanitize_text_field( (string) ( $args['first_name'] ?? '' ) );
		if ( $first_name !== '' && trim( (string) ( $current['first_name'] ?? '' ) ) === '' ) {
			$update['first_name'] = $first_name;
		}
		$last_name = sanitize_text_field( (string) ( $args['last_name'] ?? '' ) );
		if ( $last_name !== '' && trim( (string) ( $current['last_name'] ?? '' ) ) === '' ) {
			$update['last_name'] = $last_name;
		}
		$last_booking_at = sanitize_text_field( (string) ( $args['last_booking_at'] ?? '' ) );
		if ( $last_booking_at !== '' ) {
			$update['last_booking_at'] = $last_booking_at;
		}

		$wpdb->update( $table, $update, array( 'id' => $client_id ) );
	}

	public static function get( $client_id ) {
		$client_id = (int) $client_id;
		if ( $client_id <= 0 || ! self::tables_ready() ) {
			return null;
		}
		global $wpdb;
		$table = self::table_clients();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $client_id ), ARRAY_A );
	}

	public static function set_primary_contact( $client_id, $type, $value ) {
		$client_id = (int) $client_id;
		$type      = sanitize_key( (string) $type );
		if ( $client_id <= 0 || ! self::tables_ready() ) {
			return new \WP_Error( 'invalid_client', __( 'Cliente inválido.', 'agenda-lite' ) );
		}

		if ( $type === 'email' ) {
			$column = 'canonical_email';
			$value  = self::normalize_email( $value );
		} elseif ( $type === 'phone' ) {
			$column = 'canonical_phone';
			$value  = self::normalize_phone( $value );
		} else {
			return new \WP_Error( 'invalid_contact_type', __( 'Tipo de contacto inválido.', 'agenda-lite' ) );
		}
		if ( $value === '' ) {
			return new \WP_Error( 'invalid_contact_value', __( 'Dato de contacto inválido.', 'agenda-lite' ) );
		}

		global $wpdb;
		$table  = self::table_clients();
		$exists = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE id = %d LIMIT 1",
				$client_id
			)
		);
		if ( $exists <= 0 ) {
			return new \WP_Error( 'client_not_found', __( 'Cliente no encontrado.', 'agenda-lite' ) );
		}

		$conflict = self::find_client_id_by_canonical_contact( $type, $value, $client_id );
		if ( $conflict > 0 ) {
			return new \WP_Error( 'contact_belongs_to_other_client', __( 'Este dato ya pertenece a otro cliente. Revisa posibles duplicados antes de cambiarlo.', 'agenda-lite' ) );
		}

		$updated = $wpdb->update(
			$table,
			array(
				$column     => $value,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $client_id )
		);
		if ( false === $updated ) {
			return new \WP_Error( 'contact_update_failed', __( 'No se pudo actualizar el cliente.', 'agenda-lite' ) );
		}

		Bookings::bump_cache_version();
		self::upsert_identifier( $client_id, $type, $value, true );
		return true;
	}

	private static function booking_row_matches_contact( $row, $type, $value ) {
		if ( $type === 'email' ) {
			return self::normalize_email( $row->email ?? '' ) === $value;
		}
		if ( $type === 'phone' ) {
			return self::normalize_phone( $row->phone ?? '' ) === $value;
		}
		return false;
	}

	private static function update_last_booking_at_from_bookings( $client_id ) {
		$client_id = (int) $client_id;
		if ( $client_id <= 0 || ! self::has_bookings_client_id() ) {
			return;
		}
		global $wpdb;
		$bookings_table = self::table_bookings();
		$clients_table  = self::table_clients();
		$last_booking_at = (string) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(COALESCE(NULLIF(start_datetime, '0000-00-00 00:00:00'), created_at)) FROM {$bookings_table} WHERE client_id = %d",
				$client_id
			)
		);
		$wpdb->update(
			$clients_table,
			array(
				'last_booking_at' => $last_booking_at !== '' ? $last_booking_at : null,
				'updated_at'      => current_time( 'mysql' ),
			),
			array( 'id' => $client_id )
		);
	}

	private static function record_identity_event( array $event ) {
		$events = get_option( self::IDENTITY_EVENTS_OPTION, array() );
		$events = is_array( $events ) ? $events : array();
		array_unshift(
			$events,
			array_merge(
				array(
					'created_at' => current_time( 'mysql' ),
				),
				$event
			)
		);
		$events = array_slice( $events, 0, 100 );
		update_option( self::IDENTITY_EVENTS_OPTION, $events, false );
	}

	public static function unlink_contact( $client_id, $type, $value, $actor_user_id = 0 ) {
		$client_id = (int) $client_id;
		$type      = sanitize_key( (string) $type );
		if ( $client_id <= 0 || ! self::tables_ready() || ! self::has_bookings_client_id() ) {
			return new \WP_Error( 'invalid_client', __( 'Cliente inválido.', 'agenda-lite' ) );
		}

		if ( $type === 'email' ) {
			$value  = self::normalize_email( $value );
			$column = 'canonical_email';
		} elseif ( $type === 'phone' ) {
			$value  = self::normalize_phone( $value );
			$column = 'canonical_phone';
		} else {
			return new \WP_Error( 'invalid_contact_type', __( 'Tipo de contacto inválido.', 'agenda-lite' ) );
		}
		if ( $value === '' ) {
			return new \WP_Error( 'invalid_contact_value', __( 'Dato de contacto inválido.', 'agenda-lite' ) );
		}

		$client = self::get( $client_id );
		if ( ! is_array( $client ) ) {
			return new \WP_Error( 'client_not_found', __( 'Cliente no encontrado.', 'agenda-lite' ) );
		}
		$current_primary = $type === 'email'
			? self::normalize_email( $client[ $column ] ?? '' )
			: self::normalize_phone( $client[ $column ] ?? '' );
		if ( $current_primary === $value ) {
			return new \WP_Error( 'cannot_unlink_primary_contact', __( 'Primero marca otro dato como principal y luego desvincula este.', 'agenda-lite' ) );
		}

		$can_unlink = apply_filters( 'litecal_clients_can_unlink_contact', true, $client_id, $type, $value, $actor_user_id );
		if ( is_wp_error( $can_unlink ) ) {
			return $can_unlink;
		}
		if ( ! $can_unlink ) {
			return new \WP_Error( 'unlink_contact_blocked', __( 'No se puede desvincular este dato automáticamente.', 'agenda-lite' ) );
		}

		global $wpdb;
		$bookings_table = self::table_bookings();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, name, email, phone, start_datetime, created_at FROM {$bookings_table} WHERE client_id = %d ORDER BY COALESCE(NULLIF(start_datetime, '0000-00-00 00:00:00'), created_at) DESC, id DESC",
				$client_id
			)
		);
		$rows = is_array( $rows ) ? $rows : array();
		if ( count( $rows ) < 2 ) {
			return new \WP_Error( 'not_enough_history_to_unlink', __( 'No hay suficiente historial para separar este dato.', 'agenda-lite' ) );
		}

		$move_ids       = array();
		$remaining_ids  = array();
		$representative = null;
		foreach ( $rows as $row ) {
			if ( self::booking_row_matches_contact( $row, $type, $value ) ) {
				$move_ids[] = (int) ( $row->id ?? 0 );
				if ( $representative === null ) {
					$representative = $row;
				}
			} else {
				$remaining_ids[] = (int) ( $row->id ?? 0 );
			}
		}
		$move_ids      = array_values( array_filter( array_unique( $move_ids ) ) );
		$remaining_ids = array_values( array_filter( array_unique( $remaining_ids ) ) );
		if ( empty( $move_ids ) || $representative === null ) {
			return new \WP_Error( 'contact_not_found_in_history', __( 'Ese dato no tiene reservas asociadas para separar.', 'agenda-lite' ) );
		}
		if ( empty( $remaining_ids ) ) {
			return new \WP_Error( 'cannot_empty_client_history', __( 'No puedes separar el único historial de este cliente.', 'agenda-lite' ) );
		}

		$name_parts = preg_split( '/\s+/', trim( sanitize_text_field( (string) ( $representative->name ?? '' ) ) ) );
		$name_parts = is_array( $name_parts ) ? array_values( array_filter( $name_parts ) ) : array();
		$target_id = self::find_client_id_by_canonical_contact( $type, $value, $client_id );
		if ( $target_id <= 0 ) {
			$target_id = self::create_client(
				array(
					'email'           => $type === 'email' ? $value : '',
					'phone'           => $type === 'phone' ? $value : '',
					'full_name'       => sanitize_text_field( (string) ( $representative->name ?? '' ) ),
					'first_name'      => $name_parts[0] ?? '',
					'last_name'       => count( $name_parts ) > 1 ? implode( ' ', array_slice( $name_parts, 1 ) ) : '',
					'last_booking_at' => sanitize_text_field( (string) ( $representative->start_datetime ?? $representative->created_at ?? '' ) ),
					'source'          => 'booking',
				)
			);
		}
		if ( $target_id <= 0 ) {
			return new \WP_Error( 'target_client_create_failed', __( 'No se pudo crear el cliente separado.', 'agenda-lite' ) );
		}

		$placeholders = implode( ',', array_fill( 0, count( $move_ids ), '%d' ) );
		$params       = array_merge( array( $target_id ), $move_ids );
		$updated      = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$bookings_table} SET client_id = %d WHERE id IN ({$placeholders})",
				$params
			)
		);
		if ( false === $updated ) {
			return new \WP_Error( 'booking_reassign_failed', __( 'No se pudieron mover las reservas asociadas.', 'agenda-lite' ) );
		}

		self::upsert_identifier( $target_id, $type, $value, true );
		self::update_last_booking_at_from_bookings( $client_id );
		self::update_last_booking_at_from_bookings( $target_id );
		Bookings::bump_cache_version();

		self::record_identity_event(
			array(
				'action'           => 'contact_unlinked',
				'source_client_id' => $client_id,
				'target_client_id' => $target_id,
				'type'             => $type,
				'value'            => $value,
				'booking_ids'      => $move_ids,
				'actor_user_id'    => (int) $actor_user_id,
			)
		);

		do_action( 'litecal_client_contact_unlinked', $client_id, $target_id, $type, $value, $move_ids, $actor_user_id );

		return array(
			'ok'               => true,
			'source_client_id' => $client_id,
			'target_client_id' => $target_id,
			'moved_count'      => count( $move_ids ),
		);
	}

	private static function move_identifiers_to_target( $source_client_id, $target_client_id ) {
		global $wpdb;
		$table = self::table_identifiers();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, id_type, id_hash FROM {$table} WHERE client_id = %d",
				$source_client_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return 0;
		}
		$now   = current_time( 'mysql' );
		$moved = 0;
		foreach ( $rows as $row ) {
			$id      = (int) ( $row['id'] ?? 0 );
			$id_type = sanitize_key( (string) ( $row['id_type'] ?? '' ) );
			$id_hash = sanitize_text_field( (string) ( $row['id_hash'] ?? '' ) );
			if ( $id <= 0 || $id_type === '' || $id_hash === '' ) {
				continue;
			}
			$exists = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE client_id = %d AND id_type = %s AND id_hash = %s LIMIT 1",
					$target_client_id,
					$id_type,
					$id_hash
				)
			);
			if ( $exists > 0 ) {
				$wpdb->delete( $table, array( 'id' => $id ) );
			} else {
				$wpdb->update( $table, array( 'client_id' => $target_client_id, 'updated_at' => $now ), array( 'id' => $id ) );
				++$moved;
			}
		}
		return $moved;
	}

	private static function merge_contact_data( array $source, array $target ) {
		$updates = array( 'updated_at' => current_time( 'mysql' ) );
		foreach ( array( 'canonical_email', 'canonical_phone', 'full_name', 'first_name', 'last_name', 'last_booking_at' ) as $key ) {
			$source_value = isset( $source[ $key ] ) ? trim( (string) $source[ $key ] ) : '';
			$target_value = isset( $target[ $key ] ) ? trim( (string) $target[ $key ] ) : '';
			if ( $target_value === '' && $source_value !== '' ) {
				$updates[ $key ] = $source[ $key ];
			}
			if ( $key === 'last_booking_at' && $source_value !== '' && ( $target_value === '' || strcmp( $source_value, $target_value ) > 0 ) ) {
				$updates[ $key ] = $source[ $key ];
			}
		}
		return $updates;
	}

	public static function merge_clients( $source_client_id, $target_client_id ) {
		$source_client_id = (int) $source_client_id;
		$target_client_id = (int) $target_client_id;
		if ( $source_client_id <= 0 || $target_client_id <= 0 || $source_client_id === $target_client_id || ! self::tables_ready() ) {
			return array( 'ok' => false, 'message' => __( 'Clientes inválidos para fusionar.', 'agenda-lite' ) );
		}
		$source = self::get( $source_client_id );
		$target = self::get( $target_client_id );
		if ( ! is_array( $source ) || ! is_array( $target ) ) {
			return array( 'ok' => false, 'message' => __( 'No se encontraron los clientes seleccionados.', 'agenda-lite' ) );
		}
		if ( (string) ( $source['status'] ?? '' ) === 'merged' ) {
			return array( 'ok' => false, 'message' => __( 'El cliente origen ya estaba fusionado.', 'agenda-lite' ) );
		}

		global $wpdb;
		$now = current_time( 'mysql' );
		if ( self::has_bookings_client_id() ) {
			$wpdb->update( self::table_bookings(), array( 'client_id' => $target_client_id ), array( 'client_id' => $source_client_id ) );
		}
		$identifier_count = self::move_identifiers_to_target( $source_client_id, $target_client_id );
		$contact_updates  = self::merge_contact_data( $source, $target );
		if ( count( $contact_updates ) > 1 ) {
			$wpdb->update( self::table_clients(), $contact_updates, array( 'id' => $target_client_id ) );
		}
		$wpdb->update(
			self::table_clients(),
			array(
				'status'     => 'merged',
				'updated_at' => $now,
			),
			array( 'id' => $source_client_id )
		);
		Bookings::bump_cache_version();

		do_action( 'litecal_clients_merged', $source_client_id, $target_client_id );

		return array(
			'ok'                => true,
			'identifiers_moved' => $identifier_count,
		);
	}

	private static function reconcile_duplicate_contact_groups( $column, $limit, &$merged_count ) {
		$column = in_array( $column, array( 'canonical_email', 'canonical_phone' ), true ) ? $column : '';
		$limit  = max( 1, min( 50, (int) $limit ) );
		if ( $column === '' || ! self::tables_ready() ) {
			return;
		}

		global $wpdb;
		$table         = self::table_clients();
		$bookings      = self::table_bookings();
		$contact_values = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT {$column}
				FROM {$table}
				WHERE {$column} IS NOT NULL AND TRIM({$column}) <> '' AND status <> 'merged'
				GROUP BY {$column}
				HAVING COUNT(*) > 1
				LIMIT %d",
				$limit
			)
		);
		if ( ! is_array( $contact_values ) ) {
			return;
		}

		foreach ( $contact_values as $contact_value ) {
			$contact_value = trim( (string) $contact_value );
			if ( $contact_value === '' ) {
				continue;
			}
			$clients = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT c.id, COUNT(b.id) AS booking_count, COALESCE(c.last_booking_at, c.created_at) AS last_seen
					FROM {$table} c
					LEFT JOIN {$bookings} b ON b.client_id = c.id
					WHERE c.{$column} = %s AND c.status <> 'merged'
					GROUP BY c.id
					ORDER BY booking_count DESC, last_seen DESC, c.id ASC",
					$contact_value
				),
				ARRAY_A
			);
			$clients = is_array( $clients ) ? $clients : array();
			if ( count( $clients ) < 2 ) {
				continue;
			}

			$target_id = (int) ( $clients[0]['id'] ?? 0 );
			if ( $target_id <= 0 ) {
				continue;
			}
			foreach ( array_slice( $clients, 1 ) as $source ) {
				$source_id = (int) ( $source['id'] ?? 0 );
				if ( $source_id <= 0 || $source_id === $target_id ) {
					continue;
				}
				$result = self::merge_clients( $source_id, $target_id );
				if ( ! empty( $result['ok'] ) ) {
					++$merged_count;
					self::record_identity_event(
						array(
							'action'           => 'duplicate_contact_reconciled',
							'source_client_id' => $source_id,
							'target_client_id' => $target_id,
							'type'             => $column === 'canonical_email' ? 'email' : 'phone',
							'value'            => $contact_value,
						)
					);
				}
			}
		}
	}

	public static function reconcile_exact_duplicates( $limit = 20, $force = false ) {
		if ( ! self::tables_ready() || ! self::has_bookings_client_id() ) {
			return 0;
		}
		$now  = time();
		$last = (int) get_option( self::RECONCILE_THROTTLE_OPTION, 0 );
		if ( ! $force && $last > 0 && ( $now - $last ) < self::BACKFILL_INTERVAL ) {
			return 0;
		}
		update_option( self::RECONCILE_THROTTLE_OPTION, $now, false );

		$merged_count = 0;
		self::reconcile_duplicate_contact_groups( 'canonical_email', $limit, $merged_count );
		if ( $merged_count > 0 ) {
			Bookings::bump_cache_version();
		}
		return $merged_count;
	}

	public static function upsert_identifier( $client_id, $type, $value, $is_primary = false ) {
		$client_id = (int) $client_id;
		$type      = sanitize_key( (string) $type );
		$value     = trim( (string) $value );
		if ( $client_id <= 0 || $type === '' || $value === '' || ! self::tables_ready() ) {
			return;
		}

		$hash = self::identifier_hash( $type, $value );
		if ( $hash === '' ) {
			return;
		}

		global $wpdb;
		$table = self::table_identifiers();
		$now   = current_time( 'mysql' );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (client_id, id_type, id_value, id_hash, is_primary, created_at, updated_at)
				VALUES (%d, %s, %s, %s, %d, %s, %s)
				ON DUPLICATE KEY UPDATE
					client_id = VALUES(client_id),
					id_value = VALUES(id_value),
					is_primary = GREATEST(is_primary, VALUES(is_primary)),
					updated_at = VALUES(updated_at)",
				$client_id,
				$type,
				$value,
				$hash,
				! empty( $is_primary ) ? 1 : 0,
				$now,
				$now
			)
		);
	}

	public static function resolve_or_create_from_booking( array $booking ) {
		if ( ! self::tables_ready() ) {
			return 0;
		}

		$email = self::normalize_email( $booking['email'] ?? '' );
		$phone = self::normalize_phone( $booking['phone'] ?? '' );
		if ( $email === '' && $phone === '' ) {
			return 0;
		}

		$email_id = $email !== '' ? self::find_client_id_by_identifier( 'email', $email ) : 0;
		$phone_id = $phone !== '' ? self::find_client_id_by_identifier( 'phone', $phone ) : 0;
		$strong_identifiers = array();
		if ( ! empty( $booking['identifiers'] ) && is_array( $booking['identifiers'] ) ) {
			foreach ( $booking['identifiers'] as $identifier ) {
				if ( ! is_array( $identifier ) ) {
					continue;
				}
				$type = sanitize_key( (string) ( $identifier['type'] ?? '' ) );
				$value = trim( (string) ( $identifier['value'] ?? '' ) );
				if ( $type === '' || $value === '' ) {
					continue;
				}
				if ( $type === 'document' ) {
					$value = self::normalize_document_identifier( $value );
				}
				if ( $value !== '' ) {
					$strong_identifiers[] = array(
						'type'  => $type,
						'value' => $value,
					);
				}
			}
		}
		$custom_fields = isset( $booking['custom_fields'] ) && is_array( $booking['custom_fields'] ) ? $booking['custom_fields'] : array();
		$field_defs = isset( $booking['custom_field_defs'] ) && is_array( $booking['custom_field_defs'] ) ? $booking['custom_field_defs'] : array();
		$strong_identifiers = array_merge( $strong_identifiers, self::extract_document_identifiers( $custom_fields, $field_defs ) );
		$document_id = 0;
		foreach ( $strong_identifiers as $identifier ) {
			$document_id = self::find_client_id_by_identifier( $identifier['type'], $identifier['value'] );
			if ( $document_id > 0 ) {
				break;
			}
		}

		$client_id = 0;
		if ( $document_id > 0 ) {
			$client_id = $document_id;
		} elseif ( $email_id > 0 ) {
			$client_id = $email_id;
		} elseif ( $email === '' && $phone_id > 0 ) {
			$client_id = $phone_id;
		}
		if ( $document_id > 0 ) {
			foreach ( array( $email_id, $phone_id ) as $matched_id ) {
				$matched_id = (int) $matched_id;
				if ( $matched_id > 0 && $matched_id !== $client_id ) {
					self::merge_clients( $matched_id, $client_id );
				}
			}
		}

		$full_name = sanitize_text_field( (string) ( $booking['name'] ?? '' ) );
		$first     = sanitize_text_field( (string) ( $booking['first_name'] ?? '' ) );
		$last      = sanitize_text_field( (string) ( $booking['last_name'] ?? '' ) );
		$at        = sanitize_text_field( (string) ( $booking['last_booking_at'] ?? $booking['start_datetime'] ?? '' ) );
		if ( $at === '' ) {
			$at = current_time( 'mysql' );
		}

		if ( $client_id <= 0 ) {
			$client_id = self::create_client(
				array(
					'email'           => $email,
					'phone'           => $phone,
					'full_name'       => $full_name,
					'first_name'      => $first,
					'last_name'       => $last,
					'last_booking_at' => $at,
					'source'          => 'booking',
				)
			);
		} else {
			self::update_client(
				$client_id,
				array(
					'email'           => $email,
					'phone'           => $phone,
					'full_name'       => $full_name,
					'first_name'      => $first,
					'last_name'       => $last,
					'last_booking_at' => $at,
				)
			);
		}

		if ( $client_id <= 0 ) {
			return 0;
		}

		if ( $email !== '' ) {
			self::upsert_identifier( $client_id, 'email', $email, true );
		}
		if ( $phone !== '' ) {
			self::upsert_identifier( $client_id, 'phone', $phone, true );
		}
		foreach ( $strong_identifiers as $identifier ) {
			self::upsert_identifier( $client_id, $identifier['type'], $identifier['value'], true );
		}

		/**
		 * Fires when a canonical client has been resolved for a booking payload.
		 *
		 * This hook is designed as an extension point for Pro modules (e.g. clinical profile layer)
		 * while keeping Free code isolated from premium implementations.
		 *
		 * @param int   $client_id Canonical client identifier.
		 * @param array $booking   Sanitized booking identity payload.
		 */
		do_action( 'litecal_client_resolved', $client_id, $booking );

		return $client_id;
	}

	public static function assign_booking_client_id( $booking_id, $client_id ) {
		$booking_id = (int) $booking_id;
		$client_id  = (int) $client_id;
		if ( $booking_id <= 0 || $client_id <= 0 || ! self::has_bookings_client_id() ) {
			return false;
		}
		global $wpdb;
		$table = self::table_bookings();
		return $wpdb->update( $table, array( 'client_id' => $client_id ), array( 'id' => $booking_id ) );
	}

	public static function repair_missing_booking_client_ids( $batch_size = 50 ) {
		$batch_size = max( 1, min( 200, (int) $batch_size ) );
		if ( ! self::tables_ready() || ! self::has_bookings_client_id() ) {
			return 0;
		}

		global $wpdb;
		$table = self::table_bookings();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, name, email, phone, start_datetime, created_at
				FROM {$table}
				WHERE (client_id IS NULL OR client_id = 0)
					AND status <> 'deleted'
					AND TRIM(COALESCE(email, '')) <> ''
				ORDER BY id DESC
				LIMIT %d",
				$batch_size
			)
		);
		$rows = is_array( $rows ) ? $rows : array();
		$fixed = 0;
		foreach ( $rows as $row ) {
			$name = sanitize_text_field( (string) ( $row->name ?? '' ) );
			$parts = preg_split( '/\s+/', trim( $name ) );
			$parts = is_array( $parts ) ? array_values( array_filter( $parts ) ) : array();
			$client_id = self::resolve_or_create_from_booking(
				array(
					'email'           => (string) ( $row->email ?? '' ),
					'phone'           => (string) ( $row->phone ?? '' ),
					'name'            => $name,
					'first_name'      => $parts[0] ?? '',
					'last_name'       => count( $parts ) > 1 ? implode( ' ', array_slice( $parts, 1 ) ) : '',
					'last_booking_at' => (string) ( $row->start_datetime ?? $row->created_at ?? '' ),
				)
			);
			if ( $client_id > 0 && false !== self::assign_booking_client_id( (int) ( $row->id ?? 0 ), $client_id ) ) {
				++$fixed;
			}
		}
		if ( $fixed > 0 ) {
			Bookings::bump_cache_version();
		}
		return $fixed;
	}

	public static function maybe_backfill_bookings( $batch_size = 20 ) {
		$batch_size = max( 1, min( 200, (int) $batch_size ) );
		if ( ! self::tables_ready() || ! self::has_bookings_client_id() ) {
			return;
		}

		$last = (int) get_option( self::BACKFILL_THROTTLE_OPTION, 0 );
		$now  = time();
		if ( $last > 0 && ( $now - $last ) < self::BACKFILL_INTERVAL ) {
			return;
		}
		update_option( self::BACKFILL_THROTTLE_OPTION, $now, false );

		global $wpdb;
		$table = self::table_bookings();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, name, email, phone, start_datetime, created_at
				FROM {$table}
				WHERE client_id IS NULL
					AND status <> 'deleted'
					AND COALESCE(email, '') <> ''
				ORDER BY id ASC
				LIMIT %d",
				$batch_size
			)
		);

		if ( empty( $rows ) ) {
			update_option( self::BACKFILL_DONE_OPTION, current_time( 'mysql' ), false );
			return;
		}

		foreach ( $rows as $row ) {
			$client_id = self::resolve_or_create_from_booking(
				array(
					'email'           => (string) ( $row->email ?? '' ),
					'phone'           => (string) ( $row->phone ?? '' ),
					'name'            => (string) ( $row->name ?? '' ),
					'last_booking_at' => (string) ( $row->start_datetime ?? $row->created_at ?? '' ),
				)
			);
			if ( $client_id > 0 ) {
				self::assign_booking_client_id( (int) ( $row->id ?? 0 ), $client_id );
			}
		}
	}
}
