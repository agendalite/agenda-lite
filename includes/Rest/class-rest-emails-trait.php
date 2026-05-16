<?php
/**
 * Email notifications extracted from Rest.
 *
 * @package LiteCal
 */

namespace LiteCal\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use LiteCal\Core\Bookings;
use LiteCal\Core\Employees;
use LiteCal\Core\Events;

trait RestEmailsTrait {
	private static function send_emails( $event, $payload, $start, $force = false ) {
		$settings  = get_option( 'litecal_settings', array() );
		$from_name = sanitize_text_field( (string) ( $settings['email_from_name'] ?? get_bloginfo( 'name' ) ) );
		$headers   = array(
			'Content-Type: text/html; charset=UTF-8',
		);

		$status           = $payload['status'] ?? 'pending';
		$template_status  = $payload['template_status'] ?? $status;
		$payment_status   = $payload['payment_status'] ?? '';
		$options          = json_decode( $event->options ?: '[]', true );
		$price_mode       = $options['price_mode'] ?? 'free';
		$requires_payment = ! in_array( $price_mode, array( 'free', 'onsite' ), true ) && (float) $event->price > 0;

		$template_key = $template_status;
		if ( $template_status === 'pending' ) {
			$template_key = 'created';
		}
		if ( ! in_array( $template_key, array( 'created', 'confirmed', 'cancelled', 'rescheduled', 'updated', 'payment_failed', 'payment_expired', 'attendance_confirmed', 'reminder' ), true ) ) {
			$template_key = 'created';
		}
		$templates = get_option( 'litecal_email_templates', array() );
		$defaults  = array(
			'created'         => array(
				'client_subject' => '🗓️ Solicitud registrada: {servicio}',
				'client_body'    => 'Hola {cliente},

Recibimos correctamente tu solicitud para {servicio}. Tu reserva quedó en estado {estado}.

Fecha: {fecha_humana}
Hora: {hora_humana}

En cuanto se confirme la gestión del pago y disponibilidad, te enviaremos la confirmación final a este mismo correo.

Saludos,
{organizacion}',
				'admin_subject'  => '🆕 Nueva reserva pendiente: {servicio}',
				'admin_body'     => 'Hola profesional,

Ingresó una nueva reserva en estado {estado}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}

Revisa la reserva para confirmar, reagendar o cancelar según corresponda.

Saludos,
{organizacion}',
			),
			'confirmed'       => array(
				'client_subject' => '🎉 Reserva confirmada: {servicio} — {fecha_humana} {hora_humana}',
				'client_body'    => 'Hola {cliente},

Te confirmamos que tu reserva para {servicio} quedó {estado}.

Detalles de tu reserva

Fecha: {fecha_humana}
Hora: {hora_humana}
{meet_link}

Importante
Te recomendamos estar listo(a) unos minutos antes de la hora indicada.

Saludos cordiales,
{organizacion}',
				'admin_subject'  => '🎉 Reserva confirmada: {servicio} — {fecha_humana} {hora_humana}',
				'admin_body'     => 'Hola {staff_member},

Se confirmó una reserva para {servicio}.

Detalle de la reserva

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado: {estado}
{meet_link}

Queda lista para atención.

Saludos,
{organizacion}',
			),
			'cancelled'       => array(
				'client_subject' => '❌ Reserva cancelada: {servicio} — {fecha_humana} {hora_humana}',
				'client_body'    => 'Hola {cliente},

Tu reserva para {servicio} fue cancelada.

Si quieres una nueva fecha, puedes volver a reservar cuando quieras en nuestro sitio web.

Saludos,
{organizacion}',
				'admin_subject'  => '❌ Reserva cancelada: {servicio} — {fecha_humana} {hora_humana}',
				'admin_body'     => 'Hola {staff_member},

La reserva para {servicio} se marcó como cancelada.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}

Saludos,
{organizacion}',
			),
			'rescheduled'     => array(
				'client_subject' => '🎉 Reserva reagendada: {servicio} — {fecha_humana} {hora_humana}',
				'client_body'    => 'Hola {cliente},

Tu reserva para {servicio} fue reagendada.

Nueva fecha: {fecha_humana}
Nueva hora: {hora_humana}

Importante
Te recomendamos estar listo(a) unos minutos antes de la hora indicada.

Saludos,
{organizacion}',
				'admin_subject'  => '🎉 Reserva reagendada: {servicio} — {fecha_humana} {hora_humana}',
				'admin_body'     => 'Hola {staff_member},

La reserva para {servicio} fue reagendada.

Cliente: {cliente}
Nueva fecha: {fecha_humana}
Nueva hora: {hora_humana}

Saludos,
{organizacion}',
			),
			'updated'         => array(
				'client_subject' => '🎉 Reserva actualizada: {servicio} — {fecha_humana} {hora_humana}',
				'client_body'    => 'Hola {cliente},

Tu reserva para {servicio} fue actualizada.

Fecha: {fecha_humana}
Hora: {hora_humana}
Estado: {estado}

Este correo confirma cambios relevantes en tu reserva, como profesional asignado u otros datos de atención.

Saludos,
{organizacion}',
				'admin_subject'  => '🎉 Reserva actualizada: {servicio} — {fecha_humana} {hora_humana}',
				'admin_body'     => 'Hola {staff_member},

Se actualizó una reserva para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado: {estado}

Revisa los cambios en el detalle de la reserva.

Saludos,
{organizacion}',
			),
			'payment_failed'  => array(
				'client_subject' => '❌ Pago rechazado: {servicio} — {fecha_humana} {hora_humana}',
				'client_body'    => 'Hola {cliente},

No se pudo completar el pago de tu reserva para {servicio}.

Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Si quieres reservar este horario, intenta nuevamente con el mismo u otro medio de pago.

Saludos,
{organizacion}',
				'admin_subject'  => '❌ Pago rechazado: {servicio} — {fecha_humana} {hora_humana}',
				'admin_body'     => 'Hola {staff_member},

Se registró un pago rechazado para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Revisar si requiere seguimiento.

Saludos,
{organizacion}',
			),
			'payment_expired' => array(
				'client_subject' => '❌ Se agotó el tiempo para pagar tu reserva: {servicio} — {fecha_humana} {hora_humana}',
				'client_body'    => 'Hola {cliente},

La orden de pago de tu reserva para {servicio} venció por tiempo de espera.

Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Si quieres una nueva fecha, puedes volver a reservar cuando quieras en nuestro sitio web.

Saludos,
{organizacion}',
				'admin_subject'  => '❌ Se agotó el tiempo para pagar tu reserva: {servicio} — {fecha_humana} {hora_humana}',
				'admin_body'     => 'Hola {staff_member},

Una orden pendiente expiró para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Saludos,
{organizacion}',
			),
			'reminder'        => array(
				'client_subject' => '⏰ Recordatorio: {servicio} — {fecha_humana} {hora_humana}',
				'client_body'    => 'Hola {cliente},

Te recordamos tu reserva de {servicio}.

Fecha: {fecha_humana}
Hora: {hora_humana}
{meet_link}

Importante
Te recomendamos estar listo(a) unos minutos antes de la hora indicada.

Saludos,
{organizacion}',
				'admin_subject'  => '⏰ Recordatorio de atención: {servicio} — {fecha_humana} {hora_humana}',
				'admin_body'     => 'Hola {staff_member},

Este es un recordatorio de tu atención programada para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
{meet_link}

Saludos,
{organizacion}',
			),
			'attendance_confirmed' => array(
				'client_subject' => 'Asistencia confirmada: {servicio} — {fecha_humana} {hora_humana}',
				'client_body'    => 'Hola {cliente},

Confirmamos tu asistencia para {servicio}.

Fecha: {fecha_humana}
Hora: {hora_humana}

Saludos,
{organizacion}',
				'admin_subject'  => 'Asistencia confirmada: {servicio} — {fecha_humana} {hora_humana}',
				'admin_body'     => 'Hola {staff_member},

El cliente confirmó asistencia para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}

Saludos,
{organizacion}',
			),
		);

		$start_dt                = (string) ( $payload['start'] ?? $start );
		$end_dt                  = (string) ( $payload['end'] ?? '' );
		$date_str                = self::internal_format_date( $start_dt, false );
		$time_str                = self::internal_format_time( $start_dt );
		$date_human              = self::internal_format_date( $start_dt, true );
		$time_human              = self::internal_format_time_range( $start_dt, $end_dt );
		$status_labels           = array(
			'pending'         => 'Pendiente',
			'confirmed'       => 'Confirmada',
			'cancelled'       => 'Cancelada',
			'rescheduled'     => 'Reagendada',
			'updated'         => 'Actualizada',
			'payment_failed'  => 'Pago rechazado',
			'payment_expired' => 'Pago expirado',
			'attendance_confirmed' => 'Asistencia confirmada',
		);
		$payment_status_labels   = array(
			'paid'      => 'Aprobado',
			'pending'   => 'Pendiente',
			'unpaid'    => 'No pagado',
			'rejected'  => 'Rechazado',
			'failed'    => 'Rechazado',
			'cancelled' => 'Cancelado',
			'expired'   => 'Cancelado',
		);
		$provider_labels         = array(
			'transfer' => 'Transferencia bancaria',
			'onsite'   => 'Pago presencial',
		);
		$status_label            = $status_labels[ $status ] ?? ucfirst( $status );
		$payment_status_raw      = strtolower( (string) ( $payload['payment_status'] ?? '' ) );
		$payment_status_label    = $payment_status_labels[ $payment_status_raw ] ?? strtoupper( (string) ( $payload['payment_status'] ?? '-' ) );
		$provider_raw            = strtolower( (string) ( $payload['payment_provider'] ?? '' ) );
		$provider_label          = $provider_labels[ $provider_raw ] ?? ( (string) ( $payload['payment_provider'] ?? '-' ) );
		$payment_currency        = strtoupper( (string) ( $payload['payment_currency'] ?? ( $event->currency ?? 'CLP' ) ) );
		$payment_amount          = (float) ( $payload['payment_amount'] ?? 0 );
		$is_free_booking         = ! $requires_payment
			&& $provider_raw === ''
			&& $payment_amount <= 0
			&& trim( (string) ( $payload['payment_reference'] ?? '' ) ) === '';
		$is_free_confirmed       = $template_key === 'confirmed' && $is_free_booking;
		$free_confirmed_defaults = array(
			'client_subject' => '🎉 Reserva confirmada: {servicio} — {fecha_humana} {hora_humana}',
			'client_body'    => 'Hola {cliente},

Te confirmamos que tu reserva para {servicio} quedó {estado}.

Detalles de tu reserva

Fecha: {fecha_humana}
Hora: {hora_humana}
{meet_link}

Importante
Te recomendamos estar listo(a) unos minutos antes de la hora indicada.

Saludos cordiales,
{organizacion}',
			'team_subject'   => '🎉 Reserva confirmada: {servicio} — {fecha_humana} {hora_humana}',
			'team_body'      => 'Hola {staff_member},

Se confirmó una reserva para {servicio}.

Detalle de la reserva

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado: {estado}
{meet_link}

Queda lista para atención.
Saludos,
{organizacion}',
		);
		$payment_amount_label    = $payment_amount > 0
			? wp_strip_all_tags( \LiteCal\Admin\Admin::format_money_label( $payment_amount, $payment_currency ) )
			: '-';
		$payload_snapshot        = is_array( $payload['snapshot'] ?? null ) ? $payload['snapshot'] : array();
		$payload_event_snapshot  = is_array( $payload_snapshot['event'] ?? null ) ? $payload_snapshot['event'] : array();
		$breakdown_currency      = strtoupper( (string) ( $payload_event_snapshot['currency'] ?? $payment_currency ) );
		if ( $breakdown_currency === '' ) {
			$breakdown_currency = 'CLP';
		}
		$payload_tax_snapshot = is_array( $payload_event_snapshot['tax'] ?? null ) ? $payload_event_snapshot['tax'] : array();
		$tax_label_raw        = sanitize_text_field( (string) ( $payload_tax_snapshot['label'] ?? '' ) );
		if ( $tax_label_raw === '' ) {
			$tax_label_raw = __( 'Impuesto', 'agenda-lite' );
		}
		$tax_label_rate         = (float) ( $payload_tax_snapshot['rate'] ?? 0 );
		$tax_label              = $tax_label_rate > 0 ? ( $tax_label_raw . ' (' . number_format_i18n( $tax_label_rate, 2 ) . '%)' ) : $tax_label_raw;
		$tax_enabled            = ! empty( $payload_tax_snapshot['enabled'] );
		$tax_prices_include     = ! empty( $payload_tax_snapshot['prices_include'] );
		$tax_show_breakdown     = ! empty( $payload_tax_snapshot['show_breakdown'] );
		$service_subtotal       = max( 0, (float) ( $payload_event_snapshot['service_subtotal'] ?? 0 ) );
		$service_tax_amount     = max( 0, (float) ( $payload_event_snapshot['tax_amount'] ?? 0 ) );
		$service_total_snapshot = max( 0, (float) ( $payload_event_snapshot['service_total'] ?? 0 ) );
		$service_base_snapshot  = max( 0, (float) ( $payload_event_snapshot['price'] ?? 0 ) );
		$service_subtotal_label = $service_subtotal > 0 ? wp_strip_all_tags( \LiteCal\Admin\Admin::format_money_label( $service_subtotal, $breakdown_currency ) ) : '-';
		$service_tax_label      = ( $service_subtotal > 0 || $service_tax_amount > 0 ) ? wp_strip_all_tags( \LiteCal\Admin\Admin::format_money_label( $service_tax_amount, $breakdown_currency ) ) : '-';
		$service_total_label    = $service_total_snapshot > 0 ? wp_strip_all_tags( \LiteCal\Admin\Admin::format_money_label( $service_total_snapshot, $breakdown_currency ) ) : '-';
		$booking_id             = (int) ( $payload['id'] ?? 0 );
		$payment_reference      = (string) ( $payload['payment_reference'] ?? '-' );
		$client_first_name      = trim( (string) ( $payload['first_name'] ?? '' ) );
		$client_last_name       = trim( (string) ( $payload['last_name'] ?? '' ) );
		$client_email           = trim( (string) ( $payload['email'] ?? '' ) );
		$client_phone           = trim( (string) ( $payload['phone'] ?? '' ) );
		$normalize_meeting_link = static function ( $raw_url ) {
			$value = trim( (string) $raw_url );
			if ( $value === '' ) {
				return '';
			}
			if ( preg_match( '#^https?://#i', $value ) ) {
				return esc_url_raw( $value );
			}
			if ( preg_match( '#^(meet\.google\.com|([a-z0-9-]+\.)?zoom\.us)/#i', $value ) ) {
				return esc_url_raw( 'https://' . $value );
			}
			return '';
		};
		$meet_link              = $normalize_meeting_link( $payload['meet_link'] ?? '' );
		$location_key           = sanitize_key( (string) ( $payload['location_key'] ?? ( $payload_snapshot['event']['location'] ?? '' ) ) );
		$location_details       = trim( (string) ( $payload['location_details'] ?? '' ) );
		$location_details_text  = sanitize_text_field( $location_details );
		$location_details_link  = $normalize_meeting_link( $location_details );
		$is_presential          = in_array( $location_key, array( 'presencial', 'in_person', 'presential' ), true );
		$is_virtual_location    = in_array( $location_key, array( 'google_meet', 'zoom', 'online', 'virtual' ), true );
		$snapshot_event         = is_array( $payload_snapshot['event'] ?? null ) ? $payload_snapshot['event'] : array();
		$snapshot_booking       = is_array( $payload_snapshot['booking'] ?? null ) ? $payload_snapshot['booking'] : array();
		$effective_meet_link    = $meet_link;
		if ( $effective_meet_link === '' ) {
			$effective_meet_link = $normalize_meeting_link( $snapshot_event['calendar_meet_link'] ?? '' );
		}
		if ( $effective_meet_link === '' ) {
			$effective_meet_link = $normalize_meeting_link( $snapshot_event['meet_link'] ?? '' );
		}
		if ( $effective_meet_link === '' ) {
			$effective_meet_link = $normalize_meeting_link( $snapshot_booking['calendar_meet_link'] ?? '' );
		}
		if ( $effective_meet_link === '' ) {
			$effective_meet_link = $normalize_meeting_link( $snapshot_booking['meet_link'] ?? '' );
		}
		if ( $effective_meet_link === '' && $is_virtual_location && $location_details_link !== '' ) {
			$effective_meet_link = $location_details_link;
		}
		$booking_modality = sanitize_key( (string) ( $snapshot_booking['modality'] ?? '' ) );
		$modality_labels  = array(
			'presencial' => __( 'Presencial', 'agenda-lite' ),
			'virtual'    => __( 'Virtual', 'agenda-lite' ),
		);
		$location_line = '';
		if ( $effective_meet_link !== '' ) {
			$location_line = 'Enlace de reunión: ' . $effective_meet_link;
		} elseif ( $is_presential && $location_details_text !== '' ) {
			$location_line = 'Dirección: ' . $location_details_text;
		}
		if ( isset( $modality_labels[ $booking_modality ] ) ) {
			$modality_text = 'Modalidad: ' . $modality_labels[ $booking_modality ];
			$location_line = $location_line !== '' ? ( $location_line . "\n" . $modality_text ) : $modality_text;
		}
		$staff_member = trim( (string) ( $payload['employee']['name'] ?? '' ) );
		if ( $staff_member === '' && ! empty( $event->id ) ) {
			$event_employees_for_name = Events::employees( $event->id );
			foreach ( $event_employees_for_name as $emp_for_name ) {
				$candidate = trim( (string) ( $emp_for_name->name ?? '' ) );
				if ( $candidate !== '' ) {
					$staff_member = $candidate;
					break;
				}
			}
		}
		if ( $staff_member === '' ) {
			$staff_member = __( 'profesional', 'agenda-lite' );
		}
		$meeting_provider             = strtolower( (string) ( $payload['meeting_provider'] ?? '' ) );
		$transfer_payload             = is_array( $payload['transfer'] ?? null ) ? $payload['transfer'] : array();
		$transfer_rows                = is_array( $transfer_payload['rows'] ?? null ) ? $transfer_payload['rows'] : array();
		$transfer_instructions        = trim( (string) ( $transfer_payload['instructions'] ?? '' ) );
		$meeting_provider_labels      = array(
			'google_meet' => 'Google Meet',
			'zoom'        => 'Zoom',
		);
		$meeting_provider_label       = $meeting_provider_labels[ $meeting_provider ] ?? 'Enlace de reunión';
		$event_title                  = $payload['event_title'] ?? ( $event->title ?? '' );
		$manage_link                  = trim( (string) ( $payload['manage_link'] ?? '' ) );
		$reschedule_link              = trim( (string) ( $payload['reschedule_link'] ?? '' ) );
		$cancel_link                  = trim( (string) ( $payload['cancel_link'] ?? '' ) );
		$attendance_confirm_link      = trim( (string) ( $payload['attendance_confirm_link'] ?? '' ) );
		$vars                         = array(
			'{cliente}'         => $payload['name'] ?? '',
			'{servicio}'        => $event_title,
			'{evento}'          => $event_title,
			'{fecha}'           => $date_str,
			'{hora}'            => $time_str,
			'{fecha_humana}'    => $date_human,
			'{hora_humana}'     => $time_human,
			'{estado}'          => $status_label,
			'{estado_pago}'     => $payment_status_label,
			'{organizacion}'    => $from_name,
			'{meet_link}'       => $location_line,
			'{staff_member}'    => $staff_member,
			'{manage_link}'     => $manage_link,
			'{reschedule_link}' => $reschedule_link,
			'{cancel_link}'     => $cancel_link,
			'{attendance_confirm_link}' => $attendance_confirm_link,
		);
		$updated_changes              = is_array( $payload['updated_changes'] ?? null ) ? $payload['updated_changes'] : array();
		$updated_change_keys          = array_fill_keys( array_keys( $updated_changes ), true );
		$is_updated_template          = $template_key === 'updated';
		$is_internal_note_changed     = $is_updated_template && isset( $updated_change_keys['message'] );
		$is_internal_note_only_update = $is_internal_note_changed && count( $updated_change_keys ) === 1;
		$include_payment_rows         = ! $is_free_booking;
		$internal_note_value          = trim( (string) ( $payload['message'] ?? '' ) );
		$payload_custom_defs          = is_array( $payload['custom_fields_def'] ?? null ) ? $payload['custom_fields_def'] : array();
		$payload_custom_values        = is_array( $payload['custom_fields'] ?? null ) ? $payload['custom_fields'] : array();
		$payload_snapshot_custom_defs = is_array( $payload_snapshot['custom_fields_def'] ?? null ) ? $payload_snapshot['custom_fields_def'] : array();
		if ( empty( $payload_custom_defs ) && ! empty( $payload_snapshot_custom_defs ) ) {
			$payload_custom_defs = $payload_snapshot_custom_defs;
		}
		$event_custom_defs_raw = json_decode( (string) ( $event->custom_fields ?? '[]' ), true );
		if ( empty( $payload_custom_defs ) && is_array( $event_custom_defs_raw ) ) {
			$payload_custom_defs = $event_custom_defs_raw;
		}
		$base_insert_index_snapshot      = isset( $payload_snapshot['event']['base_fields_insert_index'] ) ? (int) $payload_snapshot['event']['base_fields_insert_index'] : -1;
		$base_insert_before_key_snapshot = sanitize_key( (string) ( $payload_snapshot['event']['base_fields_insert_before_key'] ?? '' ) );
		$payload_base_labels             = is_array( $payload_snapshot['event']['base_field_labels'] ?? null )
			? $payload_snapshot['event']['base_field_labels']
			: array();
		$base_labels                     = \LiteCal\Admin\Admin::event_base_field_labels( array( 'base_field_labels' => $payload_base_labels ) );
				$apply                   = function ( $text, $audience = 'client' ) use ( $vars, $event_title, $date_human, $time_human, $status_label, $payment_status_label, $provider_label, $payment_amount_label, $payment_reference, $booking_id, $client_first_name, $client_last_name, $client_email, $client_phone, $effective_meet_link, $meeting_provider_label, $transfer_rows, $transfer_instructions, $include_payment_rows, $is_presential, $location_details_text, $staff_member, $is_updated_template, $updated_change_keys, $is_internal_note_changed, $internal_note_value, $template_key, $reschedule_link, $cancel_link, $attendance_confirm_link, $payload_custom_defs, $payload_custom_values, $base_labels, $tax_show_breakdown, $tax_label, $tax_enabled, $tax_label_rate, $tax_prices_include, $service_subtotal_label, $service_tax_label, $service_total_label, $service_total_snapshot, $service_base_snapshot, $payment_amount, $base_insert_index_snapshot, $base_insert_before_key_snapshot, $payment_currency, $breakdown_currency ) {
					$resolved                = str_replace( array_keys( $vars ), array_values( $vars ), (string) $text );
					$resolved                = preg_replace( "/(\r?\n){3,}/", "\n\n", trim( (string) $resolved ) );
					$resolved                = nl2br( esc_html( $resolved ) );
					$fmtVal                  = static function ( $value, $is_changed = false ) {
						$escaped = esc_html( (string) $value );
						return $is_changed ? '<strong>' . $escaped . '</strong>' : $escaped;
					};
					$is_date_or_time_changed = isset( $updated_change_keys['start_datetime'] ) || isset( $updated_change_keys['end_datetime'] );
					$meet_html               = '';
					if ( $effective_meet_link !== '' ) {
						$meet_html = '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $meeting_provider_label ) . '</td><td style="padding:6px 0;text-align:right;"><a href="' . esc_url( $effective_meet_link ) . '" target="_blank" rel="noopener" style="color:#2563eb;text-decoration:underline;">Abrir enlace</a></td></tr>';
					} elseif ( $is_presential && $location_details_text !== '' ) {
						$meet_html = '<tr><td style="padding:6px 0;color:#6b7280;">Dirección</td><td style="padding:6px 0;text-align:right;color:#111827;">' . esc_html( $location_details_text ) . '</td></tr>';
					}
					$compute_tax_totals  = static function ( $amount ) use ( $tax_enabled, $tax_label_rate, $tax_prices_include ) {
						$raw = max( 0, (float) $amount );
						if ( ! $tax_enabled || $tax_label_rate <= 0 ) {
							return array(
								'subtotal'   => round( $raw, 2 ),
								'tax_amount' => 0.0,
								'total'      => round( $raw, 2 ),
							);
						}
						if ( $tax_prices_include ) {
							$divider    = 1 + ( $tax_label_rate / 100 );
							$subtotal   = $divider > 0 ? ( $raw / $divider ) : $raw;
							$tax_amount = $raw - $subtotal;
							return array(
								'subtotal'   => round( $subtotal, 2 ),
								'tax_amount' => round( $tax_amount, 2 ),
								'total'      => round( $raw, 2 ),
							);
						}
						$subtotal   = round( $raw, 2 );
						$tax_amount = round( $subtotal * ( $tax_label_rate / 100 ), 2 );
						return array(
							'subtotal'   => $subtotal,
							'tax_amount' => $tax_amount,
							'total'      => round( $subtotal + $tax_amount, 2 ),
						);
					};
					$show_tax_rows       = $tax_show_breakdown && $tax_enabled && $tax_label_rate > 0;
					$service_base_totals = $compute_tax_totals( $service_base_snapshot );
					$transfer_html       = '';
					if ( ! empty( $transfer_rows ) ) {
						foreach ( $transfer_rows as $row ) {
							$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
							$value = sanitize_text_field( (string) ( $row['value'] ?? '' ) );
							if ( $label === '' || $value === '' ) {
								continue;
							}
							$transfer_html .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $label ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . esc_html( $value ) . '</td></tr>';
						}
						if ( $transfer_instructions !== '' ) {
							$transfer_html .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html__( 'Instrucciones', 'agenda-lite' ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . esc_html( $transfer_instructions ) . '</td></tr>';
						}
					}
					$client_rows = '';
					if ( $audience !== 'invitee' ) {
						if ( $client_first_name !== '' ) {
							$client_rows .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $base_labels['first_name'] ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $client_first_name, $is_updated_template && isset( $updated_change_keys['name'] ) ) . '</td></tr>';
						}
						$booking_id_row = '';
						if ( $audience !== 'invitee' && $booking_id > 0 ) {
							$booking_id_row = '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html__( 'ID de cita', 'agenda-lite' ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;font-weight:600;">#' . esc_html( (string) $booking_id ) . '</td></tr>';
						}
						if ( $client_last_name !== '' ) {
							$client_rows .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $base_labels['last_name'] ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $client_last_name, $is_updated_template && isset( $updated_change_keys['name'] ) ) . '</td></tr>';
						}
						if ( $client_email !== '' ) {
							$client_rows .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $base_labels['email'] ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $client_email, $is_updated_template && isset( $updated_change_keys['email'] ) ) . '</td></tr>';
						}
						if ( $client_phone !== '' ) {
							$client_rows .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $base_labels['phone'] ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $client_phone, $is_updated_template && isset( $updated_change_keys['phone'] ) ) . '</td></tr>';
						}
					}
					$custom_rows_before_base = '';
					$custom_rows_after_base  = '';
					if ( $audience !== 'invitee' && ! empty( $payload_custom_defs ) ) {
						$resolved_base_insert_index = (int) $base_insert_index_snapshot;
						if ( $resolved_base_insert_index < 0 ) {
							$resolved_base_insert_index = count( $payload_custom_defs );
							foreach ( $payload_custom_defs as $index => $def_candidate ) {
								if ( ! is_array( $def_candidate ) ) {
									continue;
								}
								$def_type_candidate = sanitize_key( (string) ( $def_candidate['type'] ?? 'short_text' ) );
								if ( ! self::custom_field_is_structural( $def_type_candidate ) ) {
									$resolved_base_insert_index = (int) $index;
									break;
								}
							}
						}
						if ( $base_insert_before_key_snapshot !== '' ) {
							$matched_indices = array();
							foreach ( $payload_custom_defs as $index => $def_candidate ) {
								if ( ! is_array( $def_candidate ) ) {
									continue;
								}
								$def_key_candidate = sanitize_key( (string) ( $def_candidate['key'] ?? '' ) );
								if ( $def_key_candidate === $base_insert_before_key_snapshot ) {
									$matched_indices[] = (int) $index;
								}
							}
							if ( ! empty( $matched_indices ) ) {
								$target_index             = max( 0, $resolved_base_insert_index );
								$resolved_base_insert_key = (int) $matched_indices[0];
								foreach ( $matched_indices as $matched_index ) {
									if ( abs( (int) $matched_index - $target_index ) < abs( $resolved_base_insert_key - $target_index ) ) {
										$resolved_base_insert_key = (int) $matched_index;
									}
								}
								$resolved_base_insert_index = $resolved_base_insert_key;
							}
						}
						$resolved_base_insert_index = max( 0, min( count( $payload_custom_defs ), (int) $resolved_base_insert_index ) );
						foreach ( $payload_custom_defs as $def_index => $def ) {
							if ( ! is_array( $def ) ) {
								continue;
							}
							$key      = sanitize_key( (string) ( $def['key'] ?? '' ) );
							$type     = sanitize_key( (string) ( $def['type'] ?? 'short_text' ) );
							$label    = sanitize_text_field( (string) ( $def['label'] ?? $key ) );
							$def_zone = sanitize_key( (string) ( $def['lc_zone'] ?? '' ) );
							if ( in_array( $def_zone, array( 'before_base', 'after_base' ), true ) ) {
								$target_bucket = ( $def_zone === 'before_base' ) ? 'before' : 'after';
							} else {
								$target_bucket = ( (int) $def_index < $resolved_base_insert_index ) ? 'before' : 'after';
							}
							if ( $target_bucket === 'before' && ! self::custom_field_is_structural( $type ) ) {
								$target_bucket = 'after';
							}
							if ( self::custom_field_is_structural( $type ) ) {
								if ( $type === 'separator' ) {
									if ( $target_bucket === 'before' ) {
										$custom_rows_before_base .= '<tr><td colspan="2" style="padding:10px 0 6px;"><div style="height:1px;background:#e2e8f0;"></div></td></tr>';
									} else {
										$custom_rows_after_base .= '<tr><td colspan="2" style="padding:10px 0 6px;"><div style="height:1px;background:#e2e8f0;"></div></td></tr>';
									}
								} elseif ( $type === 'section_title' ) {
									if ( $label === '' ) {
										continue;
									}
									if ( $target_bucket === 'before' ) {
										$custom_rows_before_base .= '<tr><td colspan="2" style="padding:10px 0 2px;font-weight:700;color:#0f172a;">' . esc_html( $label ) . '</td></tr>';
									} else {
										$custom_rows_after_base .= '<tr><td colspan="2" style="padding:10px 0 2px;font-weight:700;color:#0f172a;">' . esc_html( $label ) . '</td></tr>';
									}
								} elseif ( $type === 'section_subtitle' ) {
									if ( $label === '' ) {
										continue;
									}
									if ( $target_bucket === 'before' ) {
										$custom_rows_before_base .= '<tr><td colspan="2" style="padding:0 0 6px;color:#475569;">' . esc_html( $label ) . '</td></tr>';
									} else {
										$custom_rows_after_base .= '<tr><td colspan="2" style="padding:0 0 6px;color:#475569;">' . esc_html( $label ) . '</td></tr>';
									}
								} elseif ( $type === 'helper_text' ) {
									if ( $label === '' ) {
										continue;
									}
									if ( $target_bucket === 'before' ) {
										$custom_rows_before_base .= '<tr><td colspan="2" style="padding:0 0 6px;color:#64748b;font-size:12px;">' . esc_html( $label ) . '</td></tr>';
									} else {
										$custom_rows_after_base .= '<tr><td colspan="2" style="padding:0 0 6px;color:#64748b;font-size:12px;">' . esc_html( $label ) . '</td></tr>';
									}
								}
								continue;
							}
							if ( $key === '' ) {
								continue;
							}
							if ( $label === '' ) {
								$label = $key;
							}
							if ( ! array_key_exists( $key, $payload_custom_values ) ) {
								continue;
							}
							$value = $payload_custom_values[ $key ];
							if ( is_array( $value ) ) {
								$value = implode( ', ', array_map( 'sanitize_text_field', $value ) );
							}
							$value = trim( (string) $value );
							if ( $value === '' ) {
								continue;
							}
							if ( $target_bucket === 'before' ) {
								$custom_rows_before_base .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $label ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . esc_html( $value ) . '</td></tr>';
							} else {
								$custom_rows_after_base .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $label ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . esc_html( $value ) . '</td></tr>';
							}
						}
					}
					$payment_rows = '';
					if ( $include_payment_rows && $audience !== 'invitee' ) {
						$section_row = static function ( $label ) {
							return '<tr><td colspan="2" style="padding:10px 0 4px;font-weight:700;color:#0f172a;">' . esc_html( $label ) . '</td></tr>';
						};

						$service_base_subtotal_label = wp_strip_all_tags( \LiteCal\Admin\Admin::format_money_label( (float) $service_base_totals['subtotal'], $breakdown_currency ) );
						$service_base_tax_label      = wp_strip_all_tags( \LiteCal\Admin\Admin::format_money_label( (float) $service_base_totals['tax_amount'], $breakdown_currency ) );
						$service_base_total_label    = wp_strip_all_tags( \LiteCal\Admin\Admin::format_money_label( (float) $service_base_totals['total'], $breakdown_currency ) );
						$pay_now_label               = $service_total_label !== '-' ? $service_total_label : $payment_amount_label;

						$payment_rows .= $section_row( __( 'Servicio base', 'agenda-lite' ) );
						if ( $show_tax_rows ) {
							$payment_rows .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $event_title ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $service_base_subtotal_label, $is_updated_template && isset( $updated_change_keys['payment_amount'] ) ) . '</td></tr>';
							$payment_rows .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $tax_label ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $service_base_tax_label, $is_updated_template && isset( $updated_change_keys['payment_amount'] ) ) . '</td></tr>';
						} else {
							$payment_rows .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $event_title ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $service_base_total_label, $is_updated_template && isset( $updated_change_keys['payment_amount'] ) ) . '</td></tr>';
						}
						$payment_rows .= '<tr><td style="padding:6px 0;color:#6b7280;font-weight:600;">' . esc_html__( 'Total servicio', 'agenda-lite' ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;font-weight:600;">' . $fmtVal( $service_base_total_label, $is_updated_template && isset( $updated_change_keys['payment_amount'] ) ) . '</td></tr>';

						$payment_rows .= $section_row( __( 'Desglose de cobro', 'agenda-lite' ) );
						if ( $show_tax_rows && $service_total_label !== '-' ) {
							$payment_rows .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html__( 'Subtotal', 'agenda-lite' ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $service_subtotal_label, $is_updated_template && isset( $updated_change_keys['payment_amount'] ) ) . '</td></tr>';
							$payment_rows .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html( $tax_label ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $service_tax_label, $is_updated_template && isset( $updated_change_keys['payment_amount'] ) ) . '</td></tr>';
						}
						$payment_rows .= '<tr><td style="padding:6px 0;color:#6b7280;font-weight:600;">' . esc_html__( 'Total', 'agenda-lite' ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;font-weight:600;">' . $fmtVal( $service_total_label, $is_updated_template && isset( $updated_change_keys['payment_amount'] ) ) . '</td></tr>';
						$payment_rows .= '<tr><td style="padding:6px 0;color:#6b7280;font-weight:600;">' . esc_html__( 'A pagar ahora', 'agenda-lite' ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;font-weight:600;">' . $fmtVal( $pay_now_label, $is_updated_template && isset( $updated_change_keys['payment_amount'] ) ) . '</td></tr>';

						$payment_rows .= '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html__( 'Estado pago', 'agenda-lite' ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $payment_status_label, $is_updated_template && isset( $updated_change_keys['payment_status'] ) ) . '</td></tr>'
						. '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html__( 'Método de pago', 'agenda-lite' ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $provider_label, $is_updated_template && isset( $updated_change_keys['payment_provider'] ) ) . '</td></tr>'
						. '<tr><td style="padding:6px 0;color:#6b7280;">' . esc_html__( 'Referencia', 'agenda-lite' ) . '</td><td style="padding:6px 0;text-align:right;color:#111827;word-break:break-all;">' . $fmtVal( $payment_reference, $is_updated_template && isset( $updated_change_keys['payment_reference'] ) ) . '</td></tr>';
					}
					$internal_note_row = '';
					if ( $audience === 'team' && $is_internal_note_changed ) {
						$note_text         = $internal_note_value !== '' ? $internal_note_value : __( 'Sin nota', 'agenda-lite' );
						$internal_note_row = '<tr><td style="padding:6px 0;color:#6b7280;">Nota interna</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $note_text, true ) . '</td></tr>';
					}
					$manage_links_html = '';
					if ( $audience === 'client' && $template_key === 'reminder' && $attendance_confirm_link !== '' ) {
						$buttons .= '<a href="' . esc_url( $attendance_confirm_link ) . '" target="_blank" rel="noopener" style="display:inline-block;padding:9px 14px;border-radius:8px;border:1px solid #16a34a;background:#16a34a;color:#ffffff;text-decoration:none;font-weight:600;">Confirmar asistencia</a>';
					}
					if ( $audience === 'client' && in_array( $template_key, array( 'confirmed', 'rescheduled' ), true ) ) {
						$buttons = '';
						if ( $reschedule_link !== '' ) {
							$buttons .= '<a href="' . esc_url( $reschedule_link ) . '" target="_blank" rel="noopener" style="display:inline-block;padding:9px 14px;border-radius:8px;border:1px solid #d1d5db;color:#111827;text-decoration:none;font-weight:600;">Reagendar</a>';
						}
						if ( $cancel_link !== '' ) {
							$buttons .= '<a href="' . esc_url( $cancel_link ) . '" target="_blank" rel="noopener" style="display:inline-block;padding:9px 14px;border-radius:8px;border:1px solid #ef4444;color:#b91c1c;text-decoration:none;font-weight:600;margin-left:8px;">Cancelar</a>';
						}
						if ( $buttons !== '' ) {
							$manage_links_html = '<div style="margin:14px 0 2px 0;padding:12px;border:1px solid #e5e7eb;border-radius:10px;background:#f8fafc;">'
								. '<div style="font-size:12px;color:#64748b;margin-bottom:8px;">Gestiona tu reserva</div>'
								. $buttons
								. '</div>';
						}
					}
					return '<div style="font-family:Inter,Segoe UI,Arial,sans-serif;color:#111827;line-height:1.45;max-width:640px;margin:0 auto;">'
					. '<div style="background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;padding:20px;">'
					. '<div style="font-size:14px;margin-bottom:14px;color:#334155;">' . $resolved . '</div>'
					. $manage_links_html
					. '<div style="border-top:1px solid #e5e7eb;margin:14px 0;"></div>'
					. '<table role="presentation" style="width:100%;border-collapse:collapse;font-size:13px;">'
					. $booking_id_row
					. '<tr><td style="padding:6px 0;color:#6b7280;">Servicio</td><td style="padding:6px 0;text-align:right;color:#111827;font-weight:600;">' . esc_html( $event_title ) . '</td></tr>'
					. '<tr><td style="padding:6px 0;color:#6b7280;">Profesional</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $staff_member !== '' ? $staff_member : '-', $is_updated_template && isset( $updated_change_keys['employee_id'] ) ) . '</td></tr>'
					. '<tr><td style="padding:6px 0;color:#6b7280;">Fecha</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $date_human, $is_updated_template && $is_date_or_time_changed ) . '</td></tr>'
					. '<tr><td style="padding:6px 0;color:#6b7280;">Hora</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $time_human, $is_updated_template && $is_date_or_time_changed ) . '</td></tr>'
					. '<tr><td style="padding:6px 0;color:#6b7280;">Estado reserva</td><td style="padding:6px 0;text-align:right;color:#111827;">' . $fmtVal( $status_label, $is_updated_template && isset( $updated_change_keys['status'] ) ) . '</td></tr>'
					. $custom_rows_before_base
					. $client_rows
						. $custom_rows_after_base
						. $internal_note_row
						. $meet_html
						. $transfer_html
						. $payment_rows
						. '</table>'
					. '</div>'
					. '</div>';
				};
		$apply_subject                   = function ( $text ) use ( $vars ) {
			$text = str_replace( array_keys( $vars ), array_values( $vars ), $text );
			return sanitize_text_field( $text );
		};
		$legacy_template_upgrade         = function ( $audience, $key, $subject, $body ) {
			$normalize = static function ( $value ) {
				return preg_replace( "/\r\n|\r/", "\n", trim( (string) $value ) );
			};
			$map       = array(
				'cancelled'       => array(
					'client' => array(
						'subject_old' => '❌ Reserva cancelada: {servicio}',
						'subject_new' => '❌ Reserva cancelada: {servicio} — {fecha_humana} {hora_humana}',
						'body_old'    => 'Hola {cliente},

Tu reserva para {servicio} fue cancelada.

Si quieres una nueva fecha, puedes volver a reservar cuando quieras o responder este correo.

Saludos,
{organizacion}',
						'body_new'    => 'Hola {cliente},

Tu reserva para {servicio} fue cancelada.

Si quieres una nueva fecha, puedes volver a reservar cuando quieras en nuestro sitio web.

Saludos,
{organizacion}',
					),
					'team'   => array(
						'subject_old' => '❌ Reserva cancelada: {servicio}',
						'subject_new' => '❌ Reserva cancelada: {servicio} — {fecha_humana} {hora_humana}',
						'body_old'    => 'Hola profesional,

La reserva para {servicio} se marcó como cancelada.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}

Saludos,
{organizacion}',
						'body_new'    => 'Hola {staff_member},

La reserva para {servicio} se marcó como cancelada.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}

Saludos,
{organizacion}',
					),
				),
				'rescheduled'     => array(
					'client' => array(
						'subject_old' => '🔁 Reserva reagendada: {servicio}',
						'subject_new' => '🎉 Reserva reagendada: {servicio} — {fecha_humana} {hora_humana}',
						'body_old'    => 'Hola {cliente},

Tu reserva para {servicio} fue reagendada.

Nueva fecha: {fecha_humana}
Nueva hora: {hora_humana}

Si necesitas otro ajuste, responde este correo y te ayudamos.

Saludos,
{organizacion}',
						'body_new'    => 'Hola {cliente},

Tu reserva para {servicio} fue reagendada.

Nueva fecha: {fecha_humana}
Nueva hora: {hora_humana}

Importante
Te recomendamos estar listo(a) unos minutos antes de la hora indicada.

Saludos,
{organizacion}',
					),
					'team'   => array(
						'subject_old' => '🔁 Reserva reagendada: {servicio}',
						'subject_new' => '🎉 Reserva reagendada: {servicio} — {fecha_humana} {hora_humana}',
						'body_old'    => 'Hola profesional,

La reserva para {servicio} fue reagendada.

Cliente: {cliente}
Nueva fecha: {fecha_humana}
Nueva hora: {hora_humana}

Saludos,
{organizacion}',
						'body_new'    => 'Hola {staff_member},

La reserva para {servicio} fue reagendada.

Cliente: {cliente}
Nueva fecha: {fecha_humana}
Nueva hora: {hora_humana}

Saludos,
{organizacion}',
					),
				),
				'updated'         => array(
					'client' => array(
						'subject_old' => '✏️ Reserva actualizada: {servicio}',
						'subject_new' => '🎉 Reserva actualizada: {servicio} — {fecha_humana} {hora_humana}',
					),
					'team'   => array(
						'subject_old' => '✏️ Reserva actualizada: {servicio}',
						'subject_new' => '🎉 Reserva actualizada: {servicio} — {fecha_humana} {hora_humana}',
						'body_old'    => 'Hola profesional,

Se actualizó una reserva para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado: {estado}

Revisa los cambios en el detalle de la reserva.

Saludos,
{organizacion}',
						'body_new'    => 'Hola {staff_member},

Se actualizó una reserva para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado: {estado}

Revisa los cambios en el detalle de la reserva.

Saludos,
{organizacion}',
					),
				),
				'payment_failed'  => array(
					'client' => array(
						'subject_old' => '⚠️ No se pudo completar el pago: {servicio}',
						'subject_new' => '❌ Pago rechazado: {servicio} — {fecha_humana} {hora_humana}',
					),
					'team'   => array(
						'subject_old' => '⚠️ Pago rechazado: {servicio}',
						'subject_new' => '❌ Pago rechazado: {servicio} — {fecha_humana} {hora_humana}',
						'body_old'    => 'Hola profesional,

Se registró un pago rechazado para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Revisar si requiere seguimiento.

Saludos,
{organizacion}',
						'body_new'    => 'Hola {staff_member},

Se registró un pago rechazado para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Revisar si requiere seguimiento.

Saludos,
{organizacion}',
					),
				),
				'payment_expired' => array(
					'client' => array(
						'subject_old' => '⌛ Orden expirada: {servicio}',
						'subject_new' => '❌ Se agotó el tiempo para pagar tu reserva: {servicio} — {fecha_humana} {hora_humana}',
						'body_old'    => 'Hola {cliente},

La orden de pago de tu reserva para {servicio} venció por tiempo de espera.

Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Puedes reservar nuevamente cuando quieras.

Saludos,
{organizacion}',
						'body_new'    => 'Hola {cliente},

La orden de pago de tu reserva para {servicio} venció por tiempo de espera.

Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Si quieres una nueva fecha, puedes volver a reservar cuando quieras en nuestro sitio web.

Saludos,
{organizacion}',
					),
					'team'   => array(
						'subject_old' => '⌛ Orden expirada: {servicio}',
						'subject_new' => '❌ Se agotó el tiempo para pagar tu reserva: {servicio} — {fecha_humana} {hora_humana}',
						'body_old'    => 'Hola profesional,

Una orden pendiente expiró para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Saludos,
{organizacion}',
						'body_new'    => 'Hola {staff_member},

Una orden pendiente expiró para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Saludos,
{organizacion}',
					),
				),
			);
			$def       = $map[ $key ][ $audience ] ?? null;
			if ( ! $def ) {
				return array( $subject, $body );
			}
			if ( ! empty( $def['subject_old'] ) && $normalize( $subject ) === $normalize( $def['subject_old'] ) ) {
				$subject = $def['subject_new'] ?? $subject;
			}
			if ( ! empty( $def['body_old'] ) && $normalize( $body ) === $normalize( $def['body_old'] ) ) {
				$body = $def['body_new'] ?? $body;
			}
			return array( $subject, $body );
		};

			$status_flags  = get_option( 'litecal_email_template_status', array() );
			$client_active = ! isset( $status_flags[ $template_key . '_client' ] ) || (int) $status_flags[ $template_key . '_client' ] === 1;
			$team_active   = ! isset( $status_flags[ $template_key . '_team' ] ) || (int) $status_flags[ $template_key . '_team' ] === 1;
			$sent_any      = false;
			if ( $template_key === 'attendance_confirmed' ) {
				$client_active = false;
			}

			if ( $client_active && ! empty( $payload['email'] ) && ! $is_internal_note_only_update ) {
				if ( $is_free_confirmed ) {
					$subject = $templates['confirmed_free_client_subject'] ?? $free_confirmed_defaults['client_subject'];
					$body    = $templates['confirmed_free_client_body'] ?? $free_confirmed_defaults['client_body'];
				} else {
					$subject = $templates[ $template_key . '_client_subject' ] ?? '';
					$body    = $templates[ $template_key . '_client_body' ] ?? '';
					if ( trim( $subject ) === '' ) {
						$subject = $defaults[ $template_key ]['client_subject'];
					}
					if ( trim( $body ) === '' ) {
						$body = $defaults[ $template_key ]['client_body'];
					}
				}
				[$subject, $body] = $legacy_template_upgrade( 'client', $template_key, $subject, $body );
				$client_sent      = wp_mail( $payload['email'], $apply_subject( $subject ), $apply( $body, 'client' ), $headers );
				if ( ! $client_sent ) {
					self::debug_log(
						'email_client_failed',
						array(
							'booking_id'   => (string) ( $payload['id'] ?? '' ),
							'to'           => (string) $payload['email'],
							'template_key' => $template_key,
						)
					);
				} else {
					$sent_any = true;
					self::debug_log(
						'email_client_sent',
						array(
							'booking_id'   => (string) ( $payload['id'] ?? '' ),
							'to'           => (string) $payload['email'],
							'template_key' => $template_key,
						)
					);
				}
			} else {
				self::debug_log(
					'email_client_skipped',
					array(
						'booking_id'         => (string) ( $payload['id'] ?? '' ),
						'template_key'       => $template_key,
						'client_active'      => $client_active ? '1' : '0',
						'has_email'          => ! empty( $payload['email'] ) ? '1' : '0',
						'internal_note_only' => $is_internal_note_only_update ? '1' : '0',
					)
				);
			}

			$team_email = $payload['employee']['email'] ?? '';
			if ( empty( $team_email ) && ! empty( $event->id ) ) {
				$event_employees = Events::employees( $event->id );
				foreach ( $event_employees as $emp ) {
					if ( ! empty( $emp->email ) ) {
						$team_email = $emp->email;
						break;
					}
				}
			}
			if ( $team_active && ! empty( $team_email ) ) {
				if ( $is_free_confirmed ) {
					$subject = $templates['confirmed_free_team_subject'] ?? $free_confirmed_defaults['team_subject'];
					$body    = $templates['confirmed_free_team_body'] ?? $free_confirmed_defaults['team_body'];
				} else {
					$subject = $templates[ $template_key . '_team_subject' ] ?? ( $templates[ $template_key . '_admin_subject' ] ?? '' );
					$body    = $templates[ $template_key . '_team_body' ] ?? ( $templates[ $template_key . '_admin_body' ] ?? '' );
					if ( trim( $subject ) === '' ) {
						$subject = $defaults[ $template_key ]['admin_subject'];
					}
					if ( trim( $body ) === '' ) {
						$body = $defaults[ $template_key ]['admin_body'];
					}
				}
				[$subject, $body] = $legacy_template_upgrade( 'team', $template_key, $subject, $body );
				$team_sent        = wp_mail( $team_email, $apply_subject( $subject ), $apply( $body, 'team' ), $headers );
				if ( ! $team_sent ) {
					self::debug_log(
						'email_team_failed',
						array(
							'booking_id'   => (string) ( $payload['id'] ?? '' ),
							'to'           => (string) $team_email,
							'template_key' => $template_key,
						)
					);
				} else {
					$sent_any = true;
					self::debug_log(
						'email_team_sent',
						array(
							'booking_id'   => (string) ( $payload['id'] ?? '' ),
							'to'           => (string) $team_email,
							'template_key' => $template_key,
						)
					);
				}
			} else {
				self::debug_log(
					'email_team_skipped',
					array(
						'booking_id'     => (string) ( $payload['id'] ?? '' ),
						'template_key'   => $template_key,
						'team_active'    => $team_active ? '1' : '0',
						'has_team_email' => ! empty( $team_email ) ? '1' : '0',
					)
				);
			}
			return $sent_any;
		}

		public static function notify_booking_status( $booking_id, $status = null, $force = false ) {
		$booking = Bookings::get( (int) $booking_id );
		if ( ! $booking ) {
			return;
		}
		$sync_status = in_array( (string) $status, array( 'updated', 'payment_failed', 'payment_expired' ), true )
			? $booking->status
			: ( $status ?: $booking->status );
		try {
			\LiteCal\Modules\Calendar\GoogleCalendar\GoogleCalendarModule::sync_booking( $booking->id, $sync_status );
		} catch ( \Throwable $e ) {
			self::debug_log(
				'calendar_sync_exception',
				array(
					'booking_id' => (string) $booking->id,
					'status'     => (string) $sync_status,
					'error'      => $e->getMessage(),
				)
			);
		}
		$booking = Bookings::get( (int) $booking_id );
		$event   = Events::get( (int) $booking->event_id );
		if ( ! $event ) {
			return;
		}
		$snapshot        = Bookings::decode_snapshot( $booking );
		$employee        = $booking->employee_id ? Employees::get( (int) $booking->employee_id ) : null;
		$notify_status   = $status ?: $booking->status;
			$reschedule_link = '';
			$cancel_link     = '';
			$manage_link     = '';
		$attendance_confirm_link = '';
		$payload         = array(
			'id'                => (int) $booking->id,
			'name'              => $booking->name,
			'email'             => $booking->email,
			'phone'             => $booking->phone,
			'message'           => $booking->message,
			'start'             => $booking->start_datetime,
			'end'               => $booking->end_datetime,
			'status'            => in_array( $notify_status, array( 'updated', 'payment_failed', 'payment_expired' ), true ) ? $booking->status : $notify_status,
			'template_status'   => $notify_status,
			'payment_status'    => $booking->payment_status,
			'payment_provider'  => $booking->payment_provider,
			'payment_amount'    => (float) $booking->payment_amount,
			'payment_currency'  => $booking->payment_currency,
			'payment_reference' => $booking->payment_reference,
			'meet_link'         => $booking->calendar_meet_link ?? '',
			'meeting_provider'  => sanitize_key( (string) ( $booking->video_provider ?? ( $snapshot['event']['location'] ?? ( $event->location ?? '' ) ) ) ),
			'location_key'      => sanitize_key( (string) ( $snapshot['event']['location'] ?? ( $event->location ?? '' ) ) ),
			'location_details'  => (string) ( $snapshot['event']['location_details'] ?? ( $event->location_details ?? '' ) ),
			'event_title'       => $snapshot['event']['title'] ?? ( $event->title ?? '' ),
			'first_name'        => $snapshot['booking']['first_name'] ?? '',
			'last_name'         => $snapshot['booking']['last_name'] ?? '',
			'custom_fields'     => $booking->custom_fields ? json_decode( $booking->custom_fields, true ) : array(),
			'custom_fields_def' => is_array( $snapshot['custom_fields_def'] ?? null ) ? $snapshot['custom_fields_def'] : array(),
			'transfer'          => ( is_array( $snapshot['transfer'] ?? null ) ? $snapshot['transfer'] : array() ),
			'snapshot'          => $snapshot,
			'manage_link'       => $manage_link,
			'reschedule_link'   => $reschedule_link,
			'cancel_link'       => $cancel_link,
			'attendance_confirm_link' => $attendance_confirm_link,
		);
		if ( $employee ) {
			$payload['employee'] = array(
				'id'    => (int) $employee->id,
				'name'  => $employee->name,
				'email' => $employee->email,
			);
		}
		if ( $notify_status === 'updated' && ! empty( $booking->snapshot_history ) ) {
			$history = Bookings::decode_snapshot_history( $booking );
			if ( is_array( $history ) ) {
				for ( $index = count( $history ) - 1; $index >= 0; $index-- ) {
					$entry = $history[ $index ] ?? null;
					if ( ! is_array( $entry ) ) {
						continue;
					}
					$changes = $entry['changes'] ?? null;
					if ( is_array( $changes ) && ! empty( $changes ) ) {
						$payload['updated_changes'] = $changes;
						break;
					}
				}
			}
		}
		try {
			self::send_emails( $event, $payload, $booking->start_datetime, $force );
		} catch ( \Throwable $e ) {
			self::debug_log(
				'send_emails_exception',
				array(
					'booking_id' => (string) $booking->id,
					'status'     => (string) $notify_status,
					'error'      => $e->getMessage(),
				)
			);
		}
	}
}
