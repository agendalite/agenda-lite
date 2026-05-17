<?php
/**
 * Payment handlers extracted from Rest.
 *
 * Payment handlers extracted from Rest.
 *
 * @package LiteCal
 */

namespace LiteCal\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.

use LiteCal\Core\Bookings;
use LiteCal\Core\Events;

trait RestPaymentsTrait {

	/**
	 * Webhook dispatcher for payment providers.
	 */
	public static function payments_webhook( $request ) {
		return self::webhook_response( 'ignored' );
	}

	/**
	 * Resume / retry a pending payment.
	 * Resume / retry a pending payment (manual-transfer provider).
	 */
	public static function resume_payment( $request ) {
		$booking_id = (int) $request->get_param( 'booking_id' );
		$provider   = sanitize_text_field( $request->get_param( 'provider' ) );
		if ( $booking_id <= 0 || $provider === '' ) {
			return self::rest_error( 'invalid', 'Datos inválidos', array( 'status' => 400 ) );
		}
		if ( $provider !== 'transfer' ) {
			return self::rest_error( 'forbidden', 'Medio de pago no disponible.', array( 'status' => 403 ) );
		}
		$limit = self::rate_limit( "resume_payment:{$booking_id}", 12, 60 );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}
		$booking = Bookings::get( $booking_id );
		if ( ! $booking ) {
			return self::rest_error( 'not_found', 'Reserva no encontrada', array( 'status' => 404 ) );
		}
		$access = self::assert_booking_access( $request, $booking );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		$request_token = sanitize_text_field( (string) $request->get_param( 'booking_token' ) );
		$booking_token = $request_token !== '' ? $request_token : self::booking_access_token( $booking );
		if ( $booking->payment_status === 'paid' ) {
			return self::rest_response(
				'already_paid',
				'El pago ya fue confirmado.',
				(string) $booking->status,
				array(
					'payment_status' => (string) $booking->payment_status,
				)
			);
		}
		$event = Events::get( (int) $booking->event_id );
		if ( ! $event ) {
			return self::rest_error( 'not_found', 'Servicio no encontrado', array( 'status' => 404 ) );
		}
		$snapshot       = Bookings::decode_snapshot( $booking );
		$amount         = (float) $booking->payment_amount;
		if ( $amount <= 0 ) {
			$event_options        = json_decode( $event->options ?: '[]', true );
			$snapshot_event       = is_array( $snapshot['event'] ?? null ) ? $snapshot['event'] : array();
			$price_mode           = $snapshot_event['price_mode'] ?? ( $event_options['price_mode'] ?? 'total' );
			$partial_percent      = (int) ( $snapshot_event['partial_percent'] ?? ( $event_options['partial_percent'] ?? 30 ) );
			$partial_fixed_amount = (float) ( $snapshot_event['partial_fixed_amount'] ?? ( $event_options['partial_fixed_amount'] ?? 0 ) );
			if ( ! in_array( $partial_percent, array( 10, 20, 30, 40, 50, 60, 70, 80, 90 ), true ) ) {
				$partial_percent = 30;
			}
			$settings  = get_option( 'litecal_settings', array() );
			$tax_model = \LiteCal\Admin\Admin::tax_settings( $settings );
			$amount    = (float) ( $snapshot_event['service_total'] ?? 0 );
			if ( $amount <= 0 ) {
				$base   = \LiteCal\Admin\Admin::calculate_tax_totals( (float) $event->price, $tax_model );
				$amount = (float) ( $base['total'] ?? (float) $event->price );
			}
			if ( $price_mode === 'partial_percent' ) {
				$amount = round( $amount * ( $partial_percent / 100 ), 2 );
			}
			if ( $price_mode === 'partial_fixed' && $partial_fixed_amount > 0 ) {
				$partial = \LiteCal\Admin\Admin::calculate_tax_totals( (float) $partial_fixed_amount, $tax_model );
				$amount  = (float) ( $partial['total'] ?? $partial_fixed_amount );
			}
			if ( $price_mode === 'free' ) {
				$amount = 0;
			}
		}
		$global_currency   = strtoupper( (string) ( $snapshot['event']['currency'] ?? ( $event->currency ?: ( get_option( 'litecal_settings', array() )['currency'] ?? 'CLP' ) ) ) );
		$provider_currency = strtoupper( (string) ( $booking->payment_currency ?: $global_currency ) );
		$provider_amount   = (float) $amount;
		if ( ! empty( $booking->payment_currency ) && (float) $booking->payment_amount > 0 ) {
			$provider_currency = strtoupper( (string) $booking->payment_currency );
			$provider_amount   = (float) $booking->payment_amount;
		}
		if ( $provider_amount <= 0 ) {
			$provider_amount = (float) $amount;
		}
		if ( $provider_amount <= 0 ) {
			return self::rest_error( 'payment_error', 'No se pudo calcular el monto para retomar el pago.', array( 'status' => 400 ) );
		}
		$slug        = $snapshot['event']['slug'] ?? $event->slug;
		$payment_url = add_query_arg(
			array(
				'agendalite_payment' => 'transfer',
				'booking_id'         => $booking->id,
				'booking_token'      => $booking_token,
			),
			home_url( '/' . trim( $slug, '/' ) )
		);
		Bookings::update_payment(
			$booking->id,
			array(
				'payment_status'    => 'pending',
				'payment_provider'  => 'transfer',
				'payment_reference' => ! empty( $booking->payment_reference ) ? $booking->payment_reference : strtoupper( 'TR-' . wp_generate_password( 10, false, false ) ),
				'payment_currency'  => $provider_currency,
				'payment_amount'    => $provider_amount,
				'payment_error'     => '',
			)
		);
		return self::rest_response(
			'payment_resumed',
			'Pago retomado correctamente.',
			'ok',
			array(
				'payment_url' => $payment_url,
			)
		);
	}

	/**
	 * Cancel / abandon a pending payment (user decided not to pay).
	 * This is a generic operation that works with any provider.
	 */
	public static function cancel_payment( $request ) {
		$booking_id = (int) $request->get_param( 'booking_id' );
		$provider   = sanitize_key( (string) $request->get_param( 'provider' ) );
		if ( $booking_id <= 0 || $provider === '' ) {
			return self::rest_error( 'invalid', 'Datos inválidos', array( 'status' => 400 ) );
		}
		if ( $provider !== 'transfer' ) {
			return self::rest_error( 'invalid', 'Proveedor inválido', array( 'status' => 400 ) );
		}
		$limit = self::rate_limit( "cancel_payment:{$booking_id}", 12, 60 );
		if ( is_wp_error( $limit ) ) {
			return $limit;
		}
		$booking = Bookings::get( $booking_id );
		if ( ! $booking ) {
			return self::rest_error( 'not_found', 'Reserva no encontrada', array( 'status' => 404 ) );
		}
		$access = self::assert_booking_access( $request, $booking );
		if ( is_wp_error( $access ) ) {
			return $access;
		}
		if ( $booking->payment_provider && $booking->payment_provider !== $provider ) {
			return self::rest_error( 'invalid', 'Proveedor inválido', array( 'status' => 400 ) );
		}
		if ( in_array( (string) $booking->status, array( 'cancelled', 'deleted', 'expired' ), true ) ) {
			return self::rest_response(
				'payment_cancel_ignored',
				'La reserva ya no está activa.',
				(string) $booking->status,
				array(
					'payment_status' => (string) $booking->payment_status,
				)
			);
		}
		if ( $booking->payment_status === 'paid' ) {
			return self::rest_response(
				'already_paid',
				'El pago ya fue confirmado.',
				(string) $booking->status,
				array(
					'payment_status' => (string) $booking->payment_status,
				)
			);
		}
		$next_status = in_array( (string) $booking->status, array( 'pending', 'confirmed' ), true )
			? (string) $booking->status
			: 'pending';
		Bookings::update_payment(
			$booking_id,
			array(
				'payment_status'     => 'pending',
				'payment_provider'   => $provider,
				'payment_reference'  => $booking->payment_reference,
				'payment_error'      => 'Pago no completado',
				'payment_voided'     => 0,
				'payment_pending_at' => ! empty( $booking->payment_pending_at ) ? $booking->payment_pending_at : current_time( 'mysql' ),
				)
			);
		if ( (string) $booking->status !== $next_status ) {
			Bookings::update_status( $booking_id, $next_status );
		}
		return self::rest_response(
			'payment_cancelled',
			'Pago marcado como no completado.',
			$next_status,
			array(
				'payment_status' => 'pending',
			)
		);
	}

}
