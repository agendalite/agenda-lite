<?php
/**
 * Full public booking template.
 *
 * @package LiteCal
 */

// phpcs:disable Squiz.Commenting,WordPress.NamingConventions.ValidVariableName -- Project style preference: keep concise docs and legacy variable names without functional impact.

// phpcs:disable WordPress.PHP.YodaConditions.NotYoda,Universal.Operators.DisallowShortTernary.Found -- Project style preference; no functional impact.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template-scope variables are local to include context.
// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only request vars used to render booking return state.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$litecal_render_options = isset( $litecal_render_options ) && is_array( $litecal_render_options ) ? $litecal_render_options : array();
$show_timezone          = ! array_key_exists( 'show_timezone', $litecal_render_options ) || ! empty( $litecal_render_options['show_timezone'] );
$show_time_format       = ! array_key_exists( 'show_time_format', $litecal_render_options ) || ! empty( $litecal_render_options['show_time_format'] );
$show_description       = ! array_key_exists( 'show_description', $litecal_render_options ) || ! empty( $litecal_render_options['show_description'] );

$employees = \LiteCal\Core\Events::employees( $event->id );
$event_options = json_decode( $event->options ?: '[]', true );
if ( ! is_array( $event_options ) ) {
	$event_options = array();
}
$resolve_schedule_context = static function ( $employee_item = null ) use ( $event ) {
	return \LiteCal\Core\Helpers::resolve_schedule_context( $employee_item, $event );
};
if ( ! empty( $employees ) ) {
	foreach ( $employees as $employee_item ) {
		if ( ! is_object( $employee_item ) ) {
			continue;
		}
		$employee_item->avatar_url = \LiteCal\Core\Helpers::avatar_url( $employee_item->avatar_url ?? '', 'thumbnail' );
		$employee_schedule_context = $resolve_schedule_context( $employee_item );
		$employee_item->schedule_id = $employee_schedule_context['schedule_id'];
		$employee_item->schedule_days = $employee_schedule_context['schedule_days'];
		$employee_item->schedule_modalities = $employee_schedule_context['schedule_modalities'];
		$employee_item->schedule_timezone = $employee_schedule_context['schedule_timezone'];
	}
}
$custom_fields = json_decode( $event->custom_fields ?: '[]', true );
if ( ! is_array( $custom_fields ) ) {
	$custom_fields = array();
}
	$first_regular_index = null;
foreach ( $custom_fields as $index => $custom_field_item ) {
	if ( ! is_array( $custom_field_item ) ) {
		continue;
	}
	$type = sanitize_key( (string) ( $custom_field_item['type'] ?? 'short_text' ) );
	if ( ! in_array( $type, array( 'section_title', 'section_subtitle', 'separator', 'helper_text' ), true ) ) {
		$first_regular_index = (int) $index;
		break;
	}
}
$base_insert_index = isset( $event_options['base_fields_insert_index'] ) ? (int) $event_options['base_fields_insert_index'] : -1;
if ( $base_insert_index < 0 ) {
	$base_insert_index = $first_regular_index !== null ? $first_regular_index : count( $custom_fields );
}
$base_insert_index        = max( 0, min( count( $custom_fields ), $base_insert_index ) );
$custom_fields_structural = array();
$custom_fields_regular    = array();
foreach ( $custom_fields as $index => $custom_field_item ) {
	if ( ! is_array( $custom_field_item ) ) {
		continue;
	}
	$type = sanitize_key( (string) ( $custom_field_item['type'] ?? 'short_text' ) );
	$zone = sanitize_key( (string) ( $custom_field_item['lc_zone'] ?? '' ) );
	if ( ! in_array( $zone, array( 'before_base', 'after_base' ), true ) ) {
		$zone = ( (int) $index < $base_insert_index ) ? 'before_base' : 'after_base';
	}
	if ( $zone === 'before_base' && in_array( $type, array( 'section_title', 'section_subtitle', 'separator', 'helper_text' ), true ) ) {
		$custom_fields_structural[] = $custom_field_item;
	} else {
		$custom_fields_regular[] = $custom_field_item;
	}
}
$location_ctx           = \LiteCal\Frontend\PublicSite::normalize_event_location( $event );
$location_label         = $location_ctx['label'];
$location_details       = $location_ctx['details'];
$appearance             = get_option( 'litecal_appearance', array() );
$accent                 = $appearance['accent'] ?? '#083a53';
$accent_text            = $appearance['accent_text'] ?? '#ffffff';
$show_powered_by        = isset( $appearance['show_powered_by'] ) && ! empty( $appearance['show_powered_by'] );
$has_multiple_employees = count( $employees ) > 1;
$host                   = $employees[0] ?? null;
$host_name              = $has_multiple_employees
	? __( 'Profesional por definir', 'agenda-lite' )
	: ( $host ? $host->name : '' );
$host_avatar            = $has_multiple_employees ? '' : ( $host->avatar_url ?? '' );
$host_title             = (string) ( $host->title ?? '' );
$host_parts             = preg_split( '/\s+/', trim( $host_name ) );
$host_initials          = strtoupper( substr( $host_parts[0] ?? '', 0, 1 ) . substr( $host_parts[1] ?? '', 0, 1 ) );
$meet_logo              = '<img class="lc-location-logo" src="' . esc_url( LITECAL_URL . 'assets/logos/googlemeet.svg' ) . '" alt="Google Meet" />';
$zoom_logo              = '<img class="lc-location-logo" src="' . esc_url( LITECAL_URL . 'assets/logos/zoom.svg' ) . '" alt="Zoom" />';
$location_icon          = '';
$base_field_labels      = \LiteCal\Admin\Admin::event_base_field_labels( $event_options );
$host_schedule_context  = $resolve_schedule_context( $host );
$schedule_id            = $host_schedule_context['schedule_id'];
$schedule_days          = $host_schedule_context['schedule_days'];
$schedule_timezone      = $host_schedule_context['schedule_timezone'];
$price_mode             = $event_options['price_mode'] ?? 'free';
$partial_percent        = (int) ( $event_options['partial_percent'] ?? 30 );
$partial_fixed_amount   = (float) ( $event_options['partial_fixed_amount'] ?? 0 );
$price_regular          = $event_options['price_regular'] ?? ( $event->price ?? 0 );
$price_sale             = $event_options['price_sale'] ?? '';
$settings               = get_option( 'litecal_settings', array() );
$currency               = $event->currency ?: ( $settings['currency'] ?? 'CLP' );
$tax_settings           = \LiteCal\Admin\Admin::tax_settings( $settings );
$consent_settings       = \LiteCal\Core\Consent::booking_settings( $settings );
$consent_enabled        = ! empty( $consent_settings['enabled'] );
$consent_required       = ! empty( $consent_settings['required'] );
$consent_text_form      = sanitize_text_field( (string) ( $consent_settings['text'] ?? '' ) );
$consent_text_html      = \LiteCal\Core\Consent::render_text_html( $consent_text_form, (array) ( $consent_settings['documents'] ?? array() ) );
$consent_version_hash   = sanitize_text_field( (string) ( $consent_settings['version_hash'] ?? '' ) );
$consent_required_error = __( 'Debes aceptar el consentimiento para continuar con tu reserva.', 'agenda-lite' );
$consent_documents_active = array_values(
	array_filter(
		(array) ( $consent_settings['documents'] ?? array() ),
		static function ( $document ) {
			return is_array( $document ) && ! empty( $document['url'] ) && ! empty( $document['label'] );
		}
	)
);
$payment_return         = isset( $_GET['agendalite_payment'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['agendalite_payment'] ) ) : '';
$manage_mode            = false;
$manage_action          = '';
$manage_booking_id    = isset( $_GET['booking_id'] ) ? (int) sanitize_text_field( wp_unslash( (string) $_GET['booking_id'] ) ) : 0;
$manage_booking_token = isset( $_GET['booking_token'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['booking_token'] ) ) : '';
$attendance_confirmed = ! empty( $_GET['attendance_confirmed'] );
$is_return_view       = ( $payment_return !== '' && $manage_booking_id > 0 ) || $attendance_confirmed;
$is_manage_view       = $manage_mode && $manage_action !== '' && $manage_booking_id > 0 && $manage_booking_token !== '';
$google_meet_allowed  = (bool) apply_filters( 'litecal_google_meet_location_available', false, $event );
$txt_google_meet      = __( 'Google Meet', 'agenda-lite' );
$txt_presential       = __( 'Presencial', 'agenda-lite' );
$txt_zoom             = __( 'Zoom', 'agenda-lite' );
$allowed_location_modes = \LiteCal\Core\Helpers::allowed_location_modes();
$available_location_modes = \LiteCal\Core\Helpers::effective_event_location_modes(
	$event,
	array_values(
		array_filter(
			(array) $employees,
			static function ( $employee_item ) {
				return is_object( $employee_item );
			}
		)
	),
	$google_meet_allowed,
	defined( 'LITECAL_PRO_PATH' )
);
if ( empty( $available_location_modes ) ) {
	$fallback_location_mode = sanitize_key( (string) ( $location_ctx['key'] ?? 'presencial' ) );
	if ( ! in_array( $fallback_location_mode, $allowed_location_modes, true ) || ( 'google_meet' === $fallback_location_mode && ! $google_meet_allowed ) ) {
		$fallback_location_mode = 'presencial';
	}
	$available_location_modes = array( $fallback_location_mode );
}
if ( ! in_array( $location_ctx['key'], $available_location_modes, true ) ) {
	$location_ctx['key']           = $available_location_modes[0] ?? 'presencial';
	$location_ctx['is_presential'] = 'presencial' === $location_ctx['key'];
	$location_ctx['is_phone']      = false;
	$location_label                = $location_ctx['is_presential'] ? $txt_presential : ( $location_ctx['label'] ?? $txt_presential );
}
$initial_location_modes = array_map(
	static function ( $mode ) use ( $txt_presential, $txt_google_meet, $txt_zoom, $meet_logo, $zoom_logo, $location_details ) {
		$mode = sanitize_key( (string) $mode );
		if ( 'google_meet' === $mode ) {
			return array(
				'key'           => $mode,
				'label'         => $txt_google_meet,
				'icon'          => $meet_logo,
				'is_presential' => false,
				'details'       => '',
			);
		}
		if ( 'zoom' === $mode ) {
			return array(
				'key'           => $mode,
				'label'         => $txt_zoom,
				'icon'          => $zoom_logo,
				'is_presential' => false,
				'details'       => '',
			);
		}
		return array(
			'key'           => 'presencial',
			'label'         => $txt_presential,
			'icon'          => '<i class="ri-map-pin-3-line"></i>',
			'is_presential' => true,
			'details'       => $location_details,
		);
	},
	$available_location_modes
);
/* translators: %s: partial payment amount. */
$txt_partial_note_template = __( 'Pagarás %s del total del servicio para asegurar tu reserva.', 'agenda-lite' );
/* translators: 1: percentage value, 2: total service amount. */
$txt_partial_percent_template = __( 'Este pago corresponde a un anticipo del %1$s%% para confirmar tu reserva sobre un servicio de %2$s.', 'agenda-lite' );
/* translators: 1: fixed partial amount, 2: total service amount. */
$txt_partial_fixed_template  = __( 'Este pago corresponde a un anticipo de %1$s para confirmar tu reserva sobre un servicio de %2$s.', 'agenda-lite' );
$txt_banner_gateway          = __( 'Gracias, estamos validando tu pago.', 'agenda-lite' );
$txt_banner_transfer         = __( 'Reserva pendiente de transferencia bancaria.', 'agenda-lite' );
$txt_transfer_warning        = __( 'Tu reserva quedará Pendiente hasta que confirmemos el pago.', 'agenda-lite' );
$txt_onsite_warning          = __( 'El pago se realizará de forma presencial al momento de la cita.', 'agenda-lite' );
$txt_meet_note               = __( 'Te llegará el enlace por correo al confirmar.', 'agenda-lite' );
$txt_summary                 = __( 'Selecciona una fecha y horario.', 'agenda-lite' );
$txt_step_professional       = __( 'Paso 1 · Profesional', 'agenda-lite' );
$txt_step_1                  = $has_multiple_employees ? __( 'Paso 2 · Fecha', 'agenda-lite' ) : __( 'Paso 1 · Fecha', 'agenda-lite' );
$txt_step_2                  = $has_multiple_employees ? __( 'Paso 3 · Horarios', 'agenda-lite' ) : __( 'Paso 2 · Horarios', 'agenda-lite' );
$txt_step_3                  = $has_multiple_employees ? __( 'Paso 4 · Tus datos', 'agenda-lite' ) : __( 'Paso 3 · Tus datos', 'agenda-lite' );
$txt_select_day              = __( 'Selecciona un día', 'agenda-lite' );
$txt_next                    = __( 'Siguiente', 'agenda-lite' );
$txt_back                    = __( '← Atrás', 'agenda-lite' );
	$txt_name                = $base_field_labels['first_name'] . ' *';
	$txt_last_name           = $base_field_labels['last_name'] . ' *';
	$txt_email               = $base_field_labels['email'] . ' *';
	$txt_phone               = $base_field_labels['phone'] . ' *';
	$txt_timezone            = __( 'Zona horaria', 'agenda-lite' );
	$txt_select_payment      = __( 'Selecciona medio de pago', 'agenda-lite' );
	$txt_coming_soon         = __( 'Próximamente', 'agenda-lite' );
	$txt_confirm             = __( 'Confirmar', 'agenda-lite' );
	$txt_success_title       = __( 'Esta reunión está programada', 'agenda-lite' );
$txt_success_message         = __( 'Hemos enviado un correo con los detalles.', 'agenda-lite' );
$txt_restart                 = __( 'Hacer otra reserva', 'agenda-lite' );
$txt_retry_payment           = __( 'Retomar pago', 'agenda-lite' );
$txt_manage_loading          = __( 'Cargando datos de tu reserva...', 'agenda-lite' );
$txt_manage_reschedule_title = __( 'Reagendar reserva', 'agenda-lite' );
$txt_manage_cancel_title     = __( 'Cancelar reserva', 'agenda-lite' );
$base_tax_totals             = \LiteCal\Admin\Admin::calculate_tax_totals( (float) ( $event->price ?? 0 ), $tax_settings );
$checkout_amount             = (float) ( $base_tax_totals['total'] ?? (float) ( $event->price ?? 0 ) );
if ( $price_mode === 'partial_percent' ) {
	$checkout_amount = round( $checkout_amount * ( $partial_percent / 100 ), 2 );
} elseif ( $price_mode === 'partial_fixed' && $partial_fixed_amount > 0 ) {
	$fixed_tax_totals = \LiteCal\Admin\Admin::calculate_tax_totals( (float) $partial_fixed_amount, $tax_settings );
	$checkout_amount  = min( (float) $checkout_amount, (float) ( $fixed_tax_totals['total'] ?? (float) $partial_fixed_amount ) );
} elseif ( $price_mode === 'free' ) {
	$checkout_amount = 0;
}
	$payment_methods = \LiteCal\Admin\Admin::payment_methods_for_event( $currency, $event_options, $checkout_amount );
if ( $location_ctx['key'] === 'google_meet' && $google_meet_allowed ) {
	$location_icon = $meet_logo;
} elseif ( $location_ctx['key'] === 'zoom' ) {
	$location_icon = $zoom_logo;
} elseif ( $location_ctx['is_presential'] ) {
	$location_icon = '<i class="ri-map-pin-3-line"></i>';
} elseif ( $location_ctx['is_phone'] ) {
	$location_icon = '<i class="ri-phone-line"></i>';
} else {
	$location_icon = '<i class="ri-video-line"></i>';
}
$location_label = $location_ctx['key'] === 'google_meet' && $google_meet_allowed ? $txt_google_meet : $location_label;
if ( $location_ctx['key'] === 'google_meet' && ! $google_meet_allowed ) {
	$location_label = $txt_presential;
	$location_icon  = '<i class="ri-map-pin-3-line"></i>';
}
$price_display         = \LiteCal\Admin\Admin::format_money_label( $event->price ?? 0, $currency );
$price_regular_display = \LiteCal\Admin\Admin::format_money_label( $price_regular, $currency );
$price_sale_display    = $price_sale !== '' ? \LiteCal\Admin\Admin::format_money_label( $price_sale, $currency ) : '';
$tax_price_hint        = '';
$tax_hint_suffix       = '';
$tax_is_exclusive      = false;
if ( ! empty( $tax_settings['enabled'] ) && (float) ( $tax_settings['rate'] ?? 0 ) > 0 ) {
	$tax_include_hint = sanitize_text_field( (string) ( $tax_settings['hint_include'] ?? '' ) );
	$tax_exclude_hint = sanitize_text_field( (string) ( $tax_settings['hint_exclude'] ?? '' ) );
	if ( $tax_include_hint === '' ) {
		$tax_include_hint = __( 'IVA incluido', 'agenda-lite' );
	}
	if ( $tax_exclude_hint === '' ) {
		$tax_exclude_hint = __( '+ IVA', 'agenda-lite' );
	}
	if ( ! empty( $tax_settings['prices_include'] ) ) {
		$tax_price_hint = $tax_include_hint;
	} else {
		$tax_price_hint   = $tax_exclude_hint;
		$tax_is_exclusive = true;
	}
}
if ( $tax_price_hint !== '' ) {
	$tax_hint_suffix = ' ' . $tax_price_hint;
}
$partial_note       = '';
$partial_note_short = '';
if ( $price_mode === 'partial_percent' && (float) $event->price > 0 ) {
	$partial_short_amount = (float) $checkout_amount;
	if ( $tax_is_exclusive ) {
		$partial_short_amount = round( ( (float) $event->price ) * ( $partial_percent / 100 ), 2 );
	}
	$partial_note_short = sprintf(
		$txt_partial_note_template,
		\LiteCal\Admin\Admin::format_money_label( $partial_short_amount, $currency ) . $tax_hint_suffix
	);
	$partial_note       = sprintf(
		$txt_partial_percent_template,
		$partial_percent,
		\LiteCal\Admin\Admin::format_money_label( $event->price, $currency ) . $tax_hint_suffix
	);
}
if ( $price_mode === 'partial_fixed' && $partial_fixed_amount > 0 ) {
	$partial_short_amount = (float) $checkout_amount;
	if ( $tax_is_exclusive ) {
		$partial_short_amount = min( (float) $event->price, (float) $partial_fixed_amount );
	}
	$partial_note_short = sprintf(
		$txt_partial_note_template,
		\LiteCal\Admin\Admin::format_money_label( $partial_short_amount, $currency ) . $tax_hint_suffix
	);
	$partial_note       = sprintf(
		$txt_partial_fixed_template,
		\LiteCal\Admin\Admin::format_money_label( $partial_fixed_amount, $currency ) . $tax_hint_suffix,
		\LiteCal\Admin\Admin::format_money_label( $event->price, $currency ) . $tax_hint_suffix
	);
}
$onsite_note = $price_mode === 'onsite' && (float) $event->price > 0 ? $txt_onsite_warning : '';
?>
<main class="lc-main" role="main" style="--lc-accent:<?php echo esc_attr( $accent ); ?>;--lc-accent-text:<?php echo esc_attr( $accent_text ); ?>;">
	<div class="lc-wrap <?php echo $is_return_view ? 'is-return-view' : ''; ?>">
	<div class="lc-card" data-lc-card>
		<div class="lc-panel lc-panel-left">
		<?php if ( $host ) : ?>
			<div class="lc-host-mini" data-lc-host <?php echo $has_multiple_employees ? 'style="display:none;"' : ''; ?>>
			<img data-lc-host-avatar src="<?php echo esc_url( $host_avatar ); ?>" alt="<?php echo esc_attr( $host_name ); ?>" width="40" height="40" loading="eager" decoding="async" <?php echo empty( $host_avatar ) ? 'style="display:none;"' : ''; ?> />
			<span class="lc-host-fallback" data-lc-host-fallback <?php echo ! empty( $host_avatar ) ? 'style="display:none;"' : ''; ?>><?php echo esc_html( $host_initials ?: '•' ); ?></span>
			<span>
				<span data-lc-host-name><?php echo esc_html( $host_name ); ?></span>
				<small class="lc-host-title" data-lc-host-title <?php echo empty( $host_title ) || $has_multiple_employees ? 'style="display:none;"' : ''; ?>><?php echo esc_html( $host_title ); ?></small>
				<?php if ( $has_multiple_employees ) : ?>
				<a href="#" class="lc-host-change" data-lc-change-employee hidden><?php echo esc_html__( 'Cambiar profesional', 'agenda-lite' ); ?></a>
				<?php endif; ?>
			</span>
			</div>
		<?php endif; ?>
		<?php if ( $attendance_confirmed ) : ?>
			<div class="lc-return-banner"><?php echo esc_html__( 'Asistencia confirmada. Avisamos al profesional encargado de tu reserva.', 'agenda-lite' ); ?></div>
		<?php elseif ( $payment_return && $payment_return !== 'transfer' ) : ?>
			<div class="lc-return-banner"><?php echo esc_html( $txt_banner_gateway ); ?></div>
		<?php elseif ( $payment_return === 'transfer' ) : ?>
			<div class="lc-return-banner"><?php echo esc_html( $txt_banner_transfer ); ?></div>
		<?php endif; ?>
		<?php if ( $is_manage_view ) : ?>
			<div class="lc-manage-box" data-lc-manage-box>
			<div class="lc-step"><?php echo esc_html( $manage_action === 'cancel' ? $txt_manage_cancel_title : $txt_manage_reschedule_title ); ?></div>
			<div class="lc-manage-current" data-lc-manage-current><?php echo esc_html( $txt_manage_loading ); ?></div>
			<div class="lc-manage-policy" data-lc-manage-policy></div>
			<label><?php echo esc_html__( 'Motivo (opcional)', 'agenda-lite' ); ?></label>
			<select class="lc-manage-select" data-lc-manage-reason>
				<option value=""><?php echo esc_html__( 'Seleccionar motivo', 'agenda-lite' ); ?></option>
				<option value="no_puedo"><?php echo esc_html__( 'No puedo asistir', 'agenda-lite' ); ?></option>
				<option value="me_equivoque"><?php echo esc_html__( 'Me equivoqué al reservar', 'agenda-lite' ); ?></option>
				<option value="cambio_planes"><?php echo esc_html__( 'Cambio de planes', 'agenda-lite' ); ?></option>
				<option value="otro"><?php echo esc_html__( 'Otro', 'agenda-lite' ); ?></option>
			</select>
			<?php if ( $manage_action === 'cancel' ) : ?>
				<div class="lc-manage-actions">
				<button class="lc-btn lc-btn-danger" type="button" data-lc-manage-cancel><?php echo esc_html__( 'Confirmar cancelación', 'agenda-lite' ); ?></button>
				</div>
			<?php endif; ?>
			</div>
		<?php endif; ?>
		<h1 class="lc-title"><?php echo esc_html( $event->title ); ?></h1>
		<?php
		$show_tax_hint_inline = ! empty( $tax_price_hint ) && in_array( $price_mode, array( 'total', 'partial_percent', 'partial_fixed', 'onsite' ), true ) && (float) $event->price > 0;
		?>
		<?php if ( $price_mode === 'total' && (float) $event->price > 0 ) : ?>
			<?php if ( ! empty( $price_sale_display ) ) : ?>
			<div class="lc-payment-summary-row">
				<div class="lc-payment-summary"><s><?php echo esc_html( $price_regular_display ); ?></s></div>
				<div class="lc-payment-summary">
					<?php echo esc_html( $price_sale_display ); ?>
					<?php if ( $show_tax_hint_inline ) : ?>
						<small class="lc-payment-tax-inline"><?php echo esc_html( $tax_price_hint ); ?></small>
					<?php endif; ?>
				</div>
			</div>
			<?php else : ?>
			<div class="lc-payment-summary">
				<?php echo esc_html( $price_display ); ?>
				<?php if ( $show_tax_hint_inline ) : ?>
					<small class="lc-payment-tax-inline"><?php echo esc_html( $tax_price_hint ); ?></small>
				<?php endif; ?>
			</div>
			<?php endif; ?>
		<?php elseif ( in_array( $price_mode, array( 'partial_percent', 'partial_fixed' ), true ) && (float) $event->price > 0 ) : ?>
			<?php if ( ! empty( $price_sale_display ) ) : ?>
			<div class="lc-payment-summary-row">
				<div class="lc-payment-summary"><s><?php echo esc_html( $price_regular_display ); ?></s></div>
				<div class="lc-payment-summary">
					<?php echo esc_html( $price_sale_display ); ?>
					<?php if ( $show_tax_hint_inline ) : ?>
						<small class="lc-payment-tax-inline"><?php echo esc_html( $tax_price_hint ); ?></small>
					<?php endif; ?>
				</div>
			</div>
			<?php else : ?>
			<div class="lc-payment-summary">
				<?php echo esc_html( $price_display ); ?>
				<?php if ( $show_tax_hint_inline ) : ?>
					<small class="lc-payment-tax-inline"><?php echo esc_html( $tax_price_hint ); ?></small>
				<?php endif; ?>
			</div>
			<?php endif; ?>
			<?php if ( ! empty( $partial_note_short ) ) : ?>
			<div class="lc-payment-note-top"><?php echo esc_html( $partial_note_short ); ?></div>
			<?php endif; ?>
		<?php elseif ( $price_mode === 'onsite' && (float) $event->price > 0 ) : ?>
			<?php if ( ! empty( $price_sale_display ) ) : ?>
			<div class="lc-payment-summary-row">
				<div class="lc-payment-summary"><s><?php echo esc_html( $price_regular_display ); ?></s></div>
				<div class="lc-payment-summary">
					<?php echo esc_html( $price_sale_display ); ?>
					<?php if ( $show_tax_hint_inline ) : ?>
						<small class="lc-payment-tax-inline"><?php echo esc_html( $tax_price_hint ); ?></small>
					<?php endif; ?>
				</div>
			</div>
			<?php else : ?>
			<div class="lc-payment-summary">
				<?php echo esc_html( $price_display ); ?>
				<?php if ( $show_tax_hint_inline ) : ?>
					<small class="lc-payment-tax-inline"><?php echo esc_html( $tax_price_hint ); ?></small>
				<?php endif; ?>
			</div>
			<?php endif; ?>
			<div class="lc-payment-note-top"><?php echo esc_html( $onsite_note ); ?></div>
		<?php endif; ?>
		<?php if ( $show_description ) : ?>
		<div class="lc-desc"><?php echo wp_kses_post( wpautop( (string) ( $event->description ?? '' ) ) ); ?></div>
		<?php endif; ?>
		<?php if ( $has_multiple_employees ) : ?>
			<div class="lc-employee-step" data-lc-employee-step<?php echo ( $is_manage_view && $manage_action === 'reschedule' ) ? ' hidden' : ''; ?>>
			<div class="lc-step"><?php echo esc_html( $txt_step_professional ); ?></div>
			<div class="lc-employee-step-title"><?php echo esc_html__( 'Selecciona el profesional', 'agenda-lite' ); ?></div>
			<div class="lc-employee-step-list">
				<?php foreach ( $employees as $employee ) : ?>
					<?php
					$employee_name     = (string) ( $employee->name ?? '' );
					$employee_title    = (string) ( $employee->title ?? '' );
					$employee_avatar   = (string) ( $employee->avatar_url ?? '' );
					$employee_parts    = preg_split( '/\s+/', trim( $employee_name ) );
					$employee_initials = strtoupper( substr( $employee_parts[0] ?? '', 0, 1 ) . substr( $employee_parts[1] ?? '', 0, 1 ) );
					?>
				<button
					type="button"
					class="lc-employee-step-item"
					data-lc-employee-card="<?php echo esc_attr( (int) $employee->id ); ?>">
					<span class="lc-employee-step-avatar">
					<?php if ( ! empty( $employee_avatar ) ) : ?>
						<img src="<?php echo esc_url( $employee_avatar ); ?>" alt="<?php echo esc_attr( $employee_name ); ?>" width="40" height="40" loading="lazy" decoding="async" />
					<?php else : ?>
						<span class="lc-host-fallback"><?php echo esc_html( $employee_initials ?: '•' ); ?></span>
					<?php endif; ?>
					</span>
					<span class="lc-employee-step-meta">
					<strong><?php echo esc_html( $employee_name ); ?></strong>
					<?php if ( ! empty( $employee_title ) ) : ?>
						<small><?php echo esc_html( $employee_title ); ?></small>
					<?php else : ?>
						<small class="is-empty"><?php echo esc_html__( 'Profesional', 'agenda-lite' ); ?></small>
					<?php endif; ?>
					</span>
				</button>
				<?php endforeach; ?>
			</div>
			</div>
		<?php endif; ?>
		<div class="lc-meta">
			<div><i class="ri-time-line"></i> <?php echo esc_html( $event->duration ); ?> <?php echo esc_html__( 'min', 'agenda-lite' ); ?></div>
			<div class="lc-location-row" data-lc-location-meta>
			<?php if ( count( $initial_location_modes ) > 1 ) : ?>
			<div class="lc-location-row-label"><strong><?php echo esc_html__( 'Modalidad', 'agenda-lite' ); ?></strong></div>
			<?php endif; ?>
			<?php foreach ( $initial_location_modes as $location_mode_item ) : ?>
			<div class="lc-location-row-item">
				<span class="lc-location-row-main"><?php echo wp_kses_post( $location_mode_item['icon'] ); ?> <?php echo esc_html( $location_mode_item['label'] ); ?></span>
				<?php if ( ! empty( $location_mode_item['is_presential'] ) && ! empty( $location_mode_item['details'] ) ) : ?>
				<div class="lc-location-address"><i class="ri-map-2-line"></i> <?php echo esc_html( $location_mode_item['details'] ); ?></div>
				<?php endif; ?>
			</div>
			<?php endforeach; ?>
			</div>
			<?php if ( $show_timezone ) : ?>
			<div class="lc-timezone-select-wrap">
				<label for="lc-timezone-select"><?php echo esc_html( $txt_timezone ); ?></label>
				<select id="lc-timezone-select" data-lc-timezone-select data-lc-default-timezone="<?php echo esc_attr( $schedule_timezone ); ?>"></select>
			</div>
			<?php endif; ?>
		</div>
		<div class="lc-summary" data-lc-summary><?php echo esc_html( $txt_summary ); ?></div>
	</div>

		<div class="lc-panel lc-panel-middle lc-stage lc-stage-select" data-lc-stage="select">
		<div class="lc-step"><?php echo esc_html( $txt_step_1 ); ?></div>
		<div class="lc-calendar" data-lc-calendar></div>
		</div>

		<div class="lc-panel lc-panel-right lc-stage lc-stage-select" data-lc-stage="select">
		<div class="lc-step"><?php echo esc_html( $txt_step_2 ); ?></div>
		<div class="lc-slots-header">
			<div class="lc-slots-date" data-lc-selected-date><?php echo esc_html( $txt_select_day ); ?></div>
			<?php if ( $show_time_format ) : ?>
			<div class="lc-time-toggle" data-lc-time-toggle>
			<button type="button" class="lc-time-option" data-lc-time-format="12h">12h</button>
			<button type="button" class="lc-time-option" data-lc-time-format="24h">24h</button>
			</div>
			<?php endif; ?>
		</div>
		<div class="lc-slots" data-lc-slots></div>
		<div class="lc-cal-create-slot-picked" data-lc-create-slot-picked><?php echo esc_html( $txt_summary ); ?></div>
		<button class="lc-btn lc-next" type="button" data-lc-next disabled><?php echo esc_html( $txt_next ); ?></button>
		</div>

		<div class="lc-panel lc-panel-right lc-stage lc-stage-form" data-lc-stage="form">
		<div class="lc-form-header">
			<button class="lc-link" type="button" data-lc-back><?php echo esc_html( $txt_back ); ?></button>
			<div class="lc-step"><?php echo esc_html( $txt_step_3 ); ?></div>
		</div>
		<form class="lc-form" data-lc-form enctype="multipart/form-data">
			<?php foreach ( $custom_fields_structural as $field ) : ?>
				<?php
				if ( ! is_array( $field ) ) {
					continue;
				}
				$field_type = sanitize_key( (string) ( $field['type'] ?? 'short_text' ) );
				$enabled    = ! isset( $field['enabled'] ) || $field['enabled'];
				if ( ! $enabled ) {
					continue;
				}
				$field_key = sanitize_key( (string) ( $field['key'] ?? '' ) );
				if ( $field_key === '' ) {
					continue;
				}
				$label = sanitize_text_field( (string) ( $field['label'] ?? $field_key ) );
				?>
				<div class="lc-custom-field-block lc-custom-field-block--<?php echo esc_attr( $field_type ); ?>" data-lc-custom-field-block data-lc-custom-key-ref="<?php echo esc_attr( $field_key ); ?>" data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>">
					<?php if ( $field_type === 'section_title' ) : ?>
						<h3 class="lc-form-section-title"><?php echo esc_html( $label ); ?></h3>
					<?php elseif ( $field_type === 'section_subtitle' ) : ?>
						<p class="lc-form-section-subtitle"><?php echo esc_html( $label ); ?></p>
					<?php elseif ( $field_type === 'separator' ) : ?>
						<hr class="lc-form-separator" />
					<?php elseif ( $field_type === 'helper_text' ) : ?>
						<p class="lc-form-helper"><?php echo esc_html( $label ); ?></p>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
			<label><?php echo esc_html( $txt_name ); ?></label>
			<input name="first_name" data-lc-system-key="first_name" required />
			<label><?php echo esc_html( $txt_last_name ); ?></label>
			<input name="last_name" data-lc-system-key="last_name" required />
			<label><?php echo esc_html( $txt_email ); ?></label>
			<input name="email" type="email" data-lc-system-key="email" required />
			<label><?php echo esc_html( $txt_phone ); ?></label>
			<input name="phone" type="tel" class="lc-phone-input lc-phone-field" data-lc-system-key="phone" required />
			<?php foreach ( $custom_fields_regular as $field ) : ?>
				<?php
				if ( ! is_array( $field ) ) {
					continue;
				}
				$field_key = sanitize_key( (string) ( $field['key'] ?? '' ) );
				if ( $field_key === '' ) {
					continue;
				}
				$field_type = sanitize_key( (string) ( $field['type'] ?? 'short_text' ) );
				$label      = sanitize_text_field( (string) ( $field['label'] ?? $field_key ) );
				$enabled    = ! isset( $field['enabled'] ) || $field['enabled'];
				if ( ! $enabled ) {
					continue;
				}
				$is_required   = ! empty( $field['required'] );
				$required      = $is_required ? 'required' : '';
				$required_attr = $is_required ? ' required data-lc-base-required="1"' : ' data-lc-base-required="0"';
				$is_structural = in_array( $field_type, array( 'section_title', 'section_subtitle', 'separator', 'helper_text' ), true );
				$show_star     = ! $is_structural && $is_required;
				$has_cond_rule = ! empty( $field['conditional_enabled'] ) && ! empty( $field['conditional_source_key'] ) && isset( $field['conditional_value'] ) && $field['conditional_value'] !== '';
				$cond_attrs    = '';
				if ( $has_cond_rule ) {
					$cond_operator = sanitize_key( (string) ( $field['conditional_operator'] ?? 'eq' ) );
					if ( ! in_array( $cond_operator, array( 'eq', 'contains' ), true ) ) {
						$cond_operator = 'eq';
					}
					$cond_action = sanitize_key( (string) ( $field['conditional_action'] ?? 'show' ) );
					if ( ! in_array( $cond_action, array( 'show', 'hide', 'required' ), true ) ) {
						$cond_action = 'show';
					}
					$cond_attrs .= ' data-lc-conditional-enabled="1"';
					$cond_attrs .= ' data-lc-conditional-source="' . esc_attr( sanitize_key( (string) $field['conditional_source_key'] ) ) . '"';
					$cond_attrs .= ' data-lc-conditional-operator="' . esc_attr( $cond_operator ) . '"';
					$cond_attrs .= ' data-lc-conditional-value="' . esc_attr( (string) $field['conditional_value'] ) . '"';
					$cond_attrs .= ' data-lc-conditional-action="' . esc_attr( $cond_action ) . '"';
				}
				?>
			<div class="lc-custom-field-block lc-custom-field-block--<?php echo esc_attr( $field_type ); ?>" data-lc-custom-field-block data-lc-custom-key-ref="<?php echo esc_attr( $field_key ); ?>" data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>"<?php echo $cond_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped attributes above. ?>>
				<?php if ( $field_type === 'section_title' ) : ?>
				<h3 class="lc-form-section-title"><?php echo esc_html( $label ); ?></h3>
			<?php elseif ( $field_type === 'section_subtitle' ) : ?>
				<p class="lc-form-section-subtitle"><?php echo esc_html( $label ); ?></p>
			<?php elseif ( $field_type === 'separator' ) : ?>
				<hr class="lc-form-separator" />
			<?php elseif ( $field_type === 'helper_text' ) : ?>
				<p class="lc-form-helper"><?php echo esc_html( $label ); ?></p>
			<?php elseif ( $field_key === 'phone' || $field_type === 'phone' ) : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<input name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>" type="tel" class="lc-phone-input lc-phone-field" placeholder="9 1234 5678"<?php echo $required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?> />
			<?php elseif ( $field_key === 'company' ) : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<input name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>" placeholder="<?php echo esc_attr__( 'Empresa', 'agenda-lite' ); ?>"<?php echo $required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?> />
			<?php elseif ( $field_key === 'message' || $field_type === 'long_text' ) : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<textarea name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>"<?php echo $required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?>></textarea>
			<?php elseif ( $field_type === 'address' ) : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<textarea name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>"<?php echo $required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?>></textarea>
			<?php elseif ( $field_type === 'number' ) : ?>
				<?php
				$min_attr        = isset( $field['min_value'] ) && $field['min_value'] !== '' ? ' min="' . esc_attr( (string) $field['min_value'] ) . '"' : '';
				$max_attr        = isset( $field['max_value'] ) && $field['max_value'] !== '' ? ' max="' . esc_attr( (string) $field['max_value'] ) . '"' : '';
				$number_msg_attr = ! empty( $field['validation_message'] ) ? ' data-lc-number-message="' . esc_attr( (string) $field['validation_message'] ) . '"' : '';
				?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<input name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>" type="number" step="any" placeholder="<?php echo esc_attr__( '0', 'agenda-lite' ); ?>"<?php echo $required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?><?php echo $min_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute built from escaped value. ?><?php echo $max_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute built from escaped value. ?><?php echo $number_msg_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute built from escaped value. ?> />
			<?php elseif ( $field_type === 'url' ) : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<input name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>" type="url" placeholder="https://..."<?php echo $required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?> />
			<?php elseif ( $field_type === 'select' || $field_type === 'multiselect' ) : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<select name="custom_<?php echo esc_attr( $field_key ); ?><?php echo $field_type === 'multiselect' ? '[]' : ''; ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>" <?php echo $field_type === 'multiselect' ? 'multiple' : ''; ?><?php echo $required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?>>
				<?php foreach ( ( $field['options'] ?? array() ) as $opt ) : ?>
					<option value="<?php echo esc_attr( $opt ); ?>"><?php echo esc_html( $opt ); ?></option>
				<?php endforeach; ?>
				</select>
			<?php elseif ( $field_type === 'checkbox_group' ) : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<div class="lc-field-group">
				<?php foreach ( ( $field['options'] ?? array() ) as $opt ) : ?>
					<label class="lc-inline-option"><input type="checkbox" name="custom_<?php echo esc_attr( $field_key ); ?>[]" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>" value="<?php echo esc_attr( $opt ); ?>" data-lc-base-required="<?php echo $is_required ? '1' : '0'; ?>"> <?php echo esc_html( $opt ); ?></label>
				<?php endforeach; ?>
				</div>
			<?php elseif ( $field_type === 'radio_group' ) : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<div class="lc-field-group">
				<?php foreach ( ( $field['options'] ?? array() ) as $opt ) : ?>
					<label class="lc-inline-option"><input type="radio" name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>" value="<?php echo esc_attr( $opt ); ?>" data-lc-base-required="<?php echo $is_required ? '1' : '0'; ?>"> <?php echo esc_html( $opt ); ?></label>
				<?php endforeach; ?>
				</div>
			<?php elseif ( $field_type === 'checkbox' ) : ?>
				<label class="lc-inline-option"><input type="checkbox" name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>" value="true" data-lc-base-required="<?php echo $is_required ? '1' : '0'; ?>"> <?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
			<?php elseif ( $field_type === 'multiple_emails' ) : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<input name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>" placeholder="<?php echo esc_attr__( 'emails separados por coma', 'agenda-lite' ); ?>"<?php echo $required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?> />
			<?php elseif ( $field_type === 'email' ) : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
			<input name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>" type="email" placeholder="<?php echo esc_attr__( 'email@ejemplo.com', 'agenda-lite' ); ?>"<?php echo $required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?> />
			<?php else : ?>
				<label><?php echo esc_html( $label ); ?><?php echo $show_star ? ' *' : ''; ?></label>
				<input name="custom_<?php echo esc_attr( $field_key ); ?>" data-lc-custom-input data-lc-custom-type="<?php echo esc_attr( $field_type ); ?>" data-lc-custom-key="<?php echo esc_attr( $field_key ); ?>"<?php echo $required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?> />
			<?php endif; ?>
			</div>
			<?php endforeach; ?>
				<?php if ( in_array( $price_mode, array( 'total', 'partial_percent', 'partial_fixed' ), true ) && (float) $event->price > 0 && ! empty( $payment_methods ) ) : ?>
			<div class="lc-payment-choice">
				<label><?php echo esc_html( $txt_select_payment ); ?></label>
				<div class="lc-payment-options">
					<?php $first_available = true; ?>
					<?php foreach ( $payment_methods as $method ) : ?>
						<?php
						$disabled = empty( $method['available'] );
						$checked  = ( ! $disabled && $first_available ) ? 'checked' : '';
						if ( ! $disabled && $first_available ) {
							$first_available = false;
						}
						?>
					<label class="lc-payment-option <?php echo $disabled ? 'is-disabled' : ''; ?>" data-lc-payment-option data-lc-payment-key="<?php echo esc_attr( $method['key'] ); ?>">
					<input class="lc-payment-radio" type="radio" name="payment_provider" value="<?php echo esc_attr( $method['key'] ); ?>" <?php echo esc_attr( $checked ); ?> <?php echo $disabled ? 'disabled' : ''; ?> />
					<span class="lc-payment-brand">
						<?php if ( ! empty( $method['logo'] ) ) : ?>
						<img src="<?php echo esc_url( $method['logo'] ); ?>" alt="<?php echo esc_attr( $method['label'] ); ?>" />
						<?php else : ?>
						<i class="<?php echo esc_attr( $method['icon'] ?? 'ri-bank-card-line' ); ?>"></i>
						<?php endif; ?>
						<span class="lc-payment-text">
						<span class="lc-payment-title-row">
							<strong><?php echo esc_html( $method['label'] ); ?></strong>
								<?php $badge_text = isset( $method['badge'] ) ? (string) $method['badge'] : ''; ?>
								<small class="lc-payment-convert-badge" data-lc-payment-convert-badge<?php echo $badge_text === '' ? ' hidden aria-hidden="true"' : ''; ?>><?php echo esc_html( $badge_text ); ?></small>
						</span>
						<small><?php echo esc_html( $method['desc'] ); ?></small>
						</span>
					</span>
						<?php
						if ( $disabled ) :
							?>
						<small class="lc-disabled-note"><?php echo esc_html( $txt_coming_soon ); ?></small><?php endif; ?>
					</label>
				<?php endforeach; ?>
				</div>
				<div class="lc-transfer-warning" data-lc-transfer-warning hidden><?php echo esc_html( $txt_transfer_warning ); ?></div>
			</div>
			<?php endif; ?>
			<?php if ( ! empty( $partial_note ) ) : ?>
			<div class="lc-payment-note"><?php echo esc_html( $partial_note ); ?></div>
			<?php endif; ?>
				<?php if ( ! empty( $onsite_note ) ) : ?>
				<div class="lc-payment-note"><?php echo esc_html( $onsite_note ); ?></div>
				<?php endif; ?>
				<?php if ( $consent_enabled ) : ?>
				<?php $consent_required_attr = $consent_required ? ' required' : ''; ?>
				<div class="lc-consent-block" data-lc-consent-block>
					<div class="lc-consent-options">
						<label class="lc-extra-option lc-consent-option">
							<input
								class="lc-extra-checkbox lc-consent-checkbox"
								type="checkbox"
								name="booking_consent_accepted"
								value="1"
								data-lc-consent-input
								data-lc-consent-required="<?php echo $consent_required ? '1' : '0'; ?>"
								data-lc-consent-message="<?php echo esc_attr( $consent_required_error ); ?>"
								data-lc-consent-version="<?php echo esc_attr( $consent_version_hash ); ?>"<?php echo $consent_required_attr; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static required attribute string. ?>
							/>
							<span class="lc-extra-brand lc-consent-brand">
								<span class="lc-extra-text lc-consent-text"><?php echo wp_kses_post( $consent_text_html ); ?><?php echo $consent_required ? ' *' : ''; ?></span>
							</span>
						</label>
					</div>
				</div>
				<?php endif; ?>
				<div class="lc-form-actions">
				<button class="lc-btn" type="submit" data-lc-submit><?php echo esc_html( $txt_confirm ); ?></button>
				</div>
		</form>
		</div>

		<div class="lc-panel lc-panel-right lc-stage lc-stage-success" data-lc-stage="success">
		<div class="lc-success">
			<div class="lc-success-icon">✓</div>
			<h2 data-lc-success-title><?php echo esc_html( $txt_success_title ); ?></h2>
			<p data-lc-success-message><?php echo esc_html( $txt_success_message ); ?></p>
			<div class="lc-success-card" data-lc-success-summary style="display:none;"></div>
			<div class="lc-receipt" data-lc-receipt></div>
			<div class="lc-receipt-actions" style="position: static;margin-top: 12px;display:flex;gap: 0px;justify-content: space-evenly;">
			<button class="lc-btn" type="button" data-lc-restart><?php echo esc_html( $txt_restart ); ?></button>
			<button class="lc-btn" type="button" data-lc-retry-payment style="display:none;"><?php echo esc_html( $txt_retry_payment ); ?></button>
			</div>
		</div>
		</div>
	</div>
	<?php if ( $show_powered_by ) : ?>
	<div class="lc-footer">
		<span><?php echo esc_html__( 'Desarrollado por', 'agenda-lite' ); ?></span>
		<a href="https://www.agendalite.com/" target="_blank" rel="noopener noreferrer" aria-label="<?php echo esc_attr__( 'Agenda Lite', 'agenda-lite' ); ?>">
			<img class="lc-footer-logo" src="<?php echo esc_url( LITECAL_URL . 'assets/admin/powerby.svg' ); ?>" alt="<?php echo esc_attr__( 'Agenda Lite', 'agenda-lite' ); ?>" />
		</a>
	</div>
	<?php endif; ?>
	</div>
	<?php
	$event_options      = json_decode( $event->options ?: '[]', true );
	$settings           = get_option( 'litecal_settings', array() );
	// Enriquecer event con location_modes para el chooser dinámico del frontend.
	$event_for_js       = clone $event;
	$event_for_js->location_modes   = array_values( $available_location_modes );
	$event_for_js->location_details = (string) ( $event->location_details ?? '' );
	$event_bootstrap    = array(
		'event'                  => $event_for_js,
		'employees'              => $employees,
		'has_multiple_employees' => $has_multiple_employees,
		'schedule_days'          => array_values( array_map( 'intval', (array) $schedule_days ) ),
		'time_off'               => array(),
		'settings'               => array(
			'time_format'       => $settings['time_format'] ?? '12h',
			'schedule_timezone' => $schedule_timezone,
		),
		'limits'                 => array(
			'notice_hours' => (int) ( $event_options['notice_hours'] ?? 0 ),
		),
			'payment'                => array(
			'mode'                 => $price_mode,
			'price'                => (float) $event->price,
			'base_price'           => (float) $event->price,
			'partial_percent'      => $partial_percent,
			'partial_fixed_amount' => $partial_fixed_amount,
			'currency'             => $currency,
			'tax'                  => array(
				'enabled'        => ! empty( $tax_settings['enabled'] ) ? 1 : 0,
				'label'          => (string) ( $tax_settings['label'] ?? __( 'Impuesto', 'agenda-lite' ) ),
				'rate'           => (float) ( $tax_settings['rate'] ?? 0 ),
				'prices_include' => ! empty( $tax_settings['prices_include'] ) ? 1 : 0,
				'show_breakdown' => ! empty( $tax_settings['show_breakdown'] ) ? 1 : 0,
				'hint_include'   => (string) ( $tax_settings['hint_include'] ?? __( 'IVA incluido', 'agenda-lite' ) ),
				'hint_exclude'   => (string) ( $tax_settings['hint_exclude'] ?? __( '+ IVA', 'agenda-lite' ) ),
			),
				'methods'              => $payment_methods,
			),
			'consent'                => array(
				'enabled'  => $consent_enabled ? 1 : 0,
				'required' => $consent_required ? 1 : 0,
				'version'  => $consent_version_hash,
			),
			'manage'                 => array(
			'enabled'       => $is_manage_view ? 1 : 0,
			'action'        => $manage_action,
			'booking_id'    => $manage_booking_id,
			'booking_token' => $manage_booking_token,
		),
	);
	$event_bootstrap_js = 'window.litecalEvent=' . wp_json_encode( $event_bootstrap ) . ';';
	if ( wp_script_is( 'litecal-public', 'registered' ) || wp_script_is( 'litecal-public', 'enqueued' ) ) {
		wp_add_inline_script( 'litecal-public', $event_bootstrap_js, 'before' );
	} elseif ( function_exists( 'wp_print_inline_script_tag' ) ) {
		wp_print_inline_script_tag( $event_bootstrap_js );
	}
	?>
</main>
