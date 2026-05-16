<?php
/**
 * CSV export helpers extracted from Admin.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- CSV streaming via php://output is intentional.

class ExportService {

	/**
	 * @return resource
	 */
	private static function open_csv_output( $filename, $with_charset = false ) {
		if ( $with_charset ) {
			header( 'Content-Type: text/csv; charset=utf-8' );
		} else {
			header( 'Content-Type: text/csv' );
		}
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		return fopen( 'php://output', 'w' );
	}

	public static function export_bookings( array $bookings, callable $event_getter, callable $provider_meta, callable $status_label, callable $csv_safe ) {
		$out = self::open_csv_output( 'agenda-lite-reservas.csv' );
		fputcsv(
			$out,
			array(
				__( 'ID', 'agenda-lite' ),
				__( 'Servicio', 'agenda-lite' ),
				__( 'Cliente', 'agenda-lite' ),
				__( 'Email', 'agenda-lite' ),
				__( 'Fecha', 'agenda-lite' ),
				__( 'Estado', 'agenda-lite' ),
				__( 'Pago', 'agenda-lite' ),
				__( 'Proveedor', 'agenda-lite' ),
				__( 'Monto', 'agenda-lite' ),
				__( 'Moneda', 'agenda-lite' ),
				__( 'Referencia', 'agenda-lite' ),
				__( 'Error', 'agenda-lite' ),
			)
		);
		foreach ( $bookings as $booking ) {
			$event          = $event_getter( $booking->event_id );
			$provider_data  = $provider_meta( $booking->payment_provider ?: '' );
			$provider_label = ! empty( $booking->payment_provider ) ? (string) ( $provider_data['label'] ?? $booking->payment_provider ) : '';
			fputcsv(
				$out,
				array(
					$csv_safe( (string) $booking->id ),
					$csv_safe( (string) ( $event ? $event->title : '-' ) ),
					$csv_safe( (string) $booking->name ),
					$csv_safe( (string) $booking->email ),
					$csv_safe( (string) $booking->start_datetime ),
					$csv_safe( (string) $status_label( $booking->status, 'booking' ) ),
					$csv_safe( (string) $status_label( $booking->payment_status ?: 'unpaid', 'payment' ) ),
					$csv_safe( (string) $provider_label ),
					$csv_safe( (string) ( $booking->payment_amount ?: '' ) ),
					$csv_safe( (string) ( $booking->payment_currency ?: '' ) ),
					$csv_safe( (string) ( $booking->payment_reference ?: '' ) ),
					$csv_safe( (string) ( $booking->payment_error ?: '' ) ),
				)
			);
		}
		fclose( $out );
		exit;
	}

	public static function export_clients( array $customers, callable $name_parts, callable $abuse_meta, callable $csv_safe ) {
		$out = self::open_csv_output( 'agenda-lite-clientes.csv' );
		fputcsv(
			$out,
			array(
				__( 'Nombre', 'agenda-lite' ),
				__( 'Apellido', 'agenda-lite' ),
				__( 'Email', 'agenda-lite' ),
				__( 'Teléfono', 'agenda-lite' ),
				__( 'Estado', 'agenda-lite' ),
				__( 'Cantidad de reservas', 'agenda-lite' ),
				__( 'Última reserva', 'agenda-lite' ),
			)
		);
		foreach ( (array) $customers as $customer ) {
			$parts = $name_parts( $customer );
			$meta  = $abuse_meta( (string) ( $customer->email_key ?? '' ), true );
			fputcsv(
				$out,
				array(
					$csv_safe( (string) ( $parts['first_name'] ?? '' ) ),
					$csv_safe( (string) ( $parts['last_name'] ?? '' ) ),
					$csv_safe( (string) ( $customer->latest_email ?? $customer->email_key ?? '' ) ),
					$csv_safe( (string) ( $customer->latest_phone ?? '' ) ),
					$csv_safe( (string) ( $meta['label'] ?? __( 'Normal', 'agenda-lite' ) ) ),
					$csv_safe( (string) ( (int) ( $customer->total_bookings ?? 0 ) ) ),
					$csv_safe( (string) ( $customer->last_booking_at ?? '' ) ),
				)
			);
		}
		fclose( $out );
		exit;
	}

	public static function export_payments( array $bookings, callable $event_getter, callable $provider_meta, callable $status_label, callable $csv_safe ) {
		$out = self::open_csv_output( 'agenda-lite-pagos.csv' );
		fputcsv( $out, array( 'ID', 'Servicio', 'Cliente', 'Email', 'Monto', 'Moneda', 'Estado', 'Proveedor', 'Referencia', 'Error', 'Fecha' ) );
		foreach ( $bookings as $booking ) {
			if ( ! empty( $booking->payment_voided ) ) {
				continue;
			}
			if ( empty( $booking->payment_provider ) && empty( $booking->payment_amount ) ) {
				continue;
			}
			$event          = $event_getter( $booking->event_id );
			$provider_data  = $provider_meta( $booking->payment_provider ?: '' );
			$provider_label = ! empty( $booking->payment_provider ) ? (string) ( $provider_data['label'] ?? $booking->payment_provider ) : '';
			fputcsv(
				$out,
				array(
					$csv_safe( (string) $booking->id ),
					$csv_safe( (string) ( $event ? $event->title : '-' ) ),
					$csv_safe( (string) $booking->name ),
					$csv_safe( (string) $booking->email ),
					$csv_safe( (string) ( $booking->payment_amount ?: '' ) ),
					$csv_safe( (string) ( $booking->payment_currency ?: '' ) ),
					$csv_safe( (string) $status_label( $booking->payment_status ?: 'unpaid', 'payment' ) ),
					$csv_safe( (string) $provider_label ),
					$csv_safe( (string) ( $booking->payment_reference ?: '' ) ),
					$csv_safe( (string) ( $booking->payment_error ?: '' ) ),
					$csv_safe( (string) $booking->created_at ),
				)
			);
		}
		fclose( $out );
		exit;
	}

	public static function export_analytics( array $rows, $can_view_email, callable $format_time_short, callable $provider_meta, callable $csv_safe ) {
		$out = self::open_csv_output( 'agenda-lite-analíticas.csv', true );
		fputcsv(
			$out,
			array(
				__( 'ID', 'agenda-lite' ),
				__( 'Fecha', 'agenda-lite' ),
				__( 'Hora', 'agenda-lite' ),
				__( 'Servicio', 'agenda-lite' ),
				__( 'Profesional', 'agenda-lite' ),
				__( 'Estado reserva', 'agenda-lite' ),
				__( 'Estado pago', 'agenda-lite' ),
				__( 'Proveedor', 'agenda-lite' ),
				__( 'Monto', 'agenda-lite' ),
				__( 'Cliente', 'agenda-lite' ),
				__( 'Email', 'agenda-lite' ),
				__( 'Referencia', 'agenda-lite' ),
			)
		);
		foreach ( (array) $rows as $row ) {
			$dt             = strtotime( (string) ( $row['start_datetime'] ?? '' ) );
			$date           = $dt ? wp_date( 'd M Y', $dt, wp_timezone() ) : '-';
			$time           = $dt ? $format_time_short( (string) ( $row['start_datetime'] ?? '' ) ) : '-';
			$provider_data  = $provider_meta( (string) ( $row['payment_provider'] ?? '' ) );
			$provider_label = ! empty( $row['payment_provider'] ) ? (string) ( $provider_data['label'] ?? $row['payment_provider'] ) : '';
			fputcsv(
				$out,
				array(
					$csv_safe( (string) ( (int) ( $row['id'] ?? 0 ) ) ),
					$csv_safe( (string) $date ),
					$csv_safe( (string) $time ),
					$csv_safe( (string) ( $row['event_title'] ?? '' ) ),
					$csv_safe( (string) ( $row['employee_name'] ?? '' ) ),
					$csv_safe( (string) ( $row['status'] ?? '' ) ),
					$csv_safe( (string) ( $row['payment_status'] ?? '' ) ),
					$csv_safe( (string) $provider_label ),
					$csv_safe( (string) ( (float) ( $row['payment_amount'] ?? 0 ) ) ),
					$csv_safe( (string) ( $row['client_name'] ?? '' ) ),
					$csv_safe( $can_view_email ? (string) ( $row['client_email'] ?? '' ) : '' ),
					$csv_safe( (string) ( $row['payment_reference'] ?? '' ) ),
				)
			);
		}
		fclose( $out );
		exit;
	}
}
