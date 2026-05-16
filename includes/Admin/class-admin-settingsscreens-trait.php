<?php
/**
 * Admin settings/integrations screens extracted from Admin.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reads request vars for admin UI state and list filters.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom Agenda Lite tables via $wpdb->prefix.

use LiteCal\Core\Helpers;
use LiteCal\Core\Employees;

trait AdminSettingsScreensTrait {
	private static function integrations_secret_is_sealed( $value ) {
		return strpos( (string) $value, 'litecal-sec:v1:' ) === 0;
	}

	private static function integrations_secret_key() {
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

	private static function integrations_open_secret( $value ) {
		$value = (string) $value;
		if ( $value === '' || ! self::integrations_secret_is_sealed( $value ) ) {
			return $value;
		}
		$key = self::integrations_secret_key();
		if ( $key === '' ) {
			return '';
		}
		$payload = substr( $value, strlen( 'litecal-sec:v1:' ) );
		if ( strpos( $payload, 'sodium:' ) === 0 ) {
			if ( ! function_exists( 'sodium_crypto_secretbox_open' ) || ! defined( 'SODIUM_CRYPTO_SECRETBOX_NONCEBYTES' ) ) {
				return '';
			}
			$raw = base64_decode( substr( $payload, 7 ), true );
			if ( ! is_string( $raw ) || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
				return '';
			}
			$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $key );
			return is_string( $plain ) ? $plain : '';
		}
		if ( strpos( $payload, 'gcm:' ) === 0 ) {
			if ( ! function_exists( 'openssl_decrypt' ) ) {
				return '';
			}
			$raw = base64_decode( substr( $payload, 4 ), true );
			if ( ! is_string( $raw ) || strlen( $raw ) <= 28 ) {
				return '';
			}
			$iv     = substr( $raw, 0, 12 );
			$tag    = substr( $raw, 12, 16 );
			$cipher = substr( $raw, 28 );
			$plain  = openssl_decrypt( $cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
			return is_string( $plain ) ? $plain : '';
		}
		return '';
	}

	public static function integrations() {
		$options = get_option( 'litecal_integrations', array() );
		self::shell_start( 'integrations' );
			echo '<div class="lc-admin">';
			echo '<h1>' . esc_html__( 'Integraciones', 'agenda-lite' ) . '</h1>';
			echo '<p class="description">' . esc_html__( 'Conecta Agenda Lite con los servicios disponibles para seguridad, medición y pagos manuales. Activa solo lo que uses, configura tus credenciales y ofrece una experiencia de reservas más fluida para tus clientes.', 'agenda-lite' ) . '</p>';
				echo wp_kses( self::pro_feature_hint_html( __( 'Las integraciones adicionales de pagos online, calendario y videollamadas pueden ampliarse desde Funciones adicionales.', 'agenda-lite' ) ), self::pro_hint_allowed_html() );
			echo '<div class="lc-panel lc-integrations-shell">';

		$integrations = array(
			array(
				'key'      => 'recaptcha',
				'label'    => __( 'reCAPTCHA v3', 'agenda-lite' ),
				'desc'     => __( 'Protege los formularios con reCAPTCHA v3. Activa la integración y agrega las llaves para validar el envío de reservas.', 'agenda-lite' ),
				'category' => __( 'Seguridad', 'agenda-lite' ),
				'logo'     => LITECAL_URL . 'assets/logos/recaptchav3.svg',
				'active'   => ! empty( $options['recaptcha_enabled'] ),
				'config'   => function () use ( $options ) {
					echo '<label class="lc-toggle-row lc-toggle-row-left">';
					echo '<span class="lc-switch"><input type="checkbox" name="recaptcha_enabled" value="1" ' . checked( 1, $options['recaptcha_enabled'] ?? 0, false ) . '><span></span></span>';
					echo '<span>' . esc_html__( 'Activar integración', 'agenda-lite' ) . '</span>';
					echo '</label>';
					echo '<label>' . esc_html__( 'Site Key', 'agenda-lite' ) . '</label><input name="recaptcha_site_key" value="' . esc_attr( $options['recaptcha_site_key'] ?? '' ) . '" />';
					$recaptcha_secret_key = self::integrations_open_secret( $options['recaptcha_secret_key'] ?? '' );
					echo '<label>' . esc_html__( 'Secret Key', 'agenda-lite' ) . '</label><input name="recaptcha_secret_key" value="' . esc_attr( $recaptcha_secret_key ) . '" />';
					echo '<p class="description">' . esc_html__( 'Solo reCAPTCHA v3. Activa la integración únicamente si tienes llaves válidas de Google reCAPTCHA.', 'agenda-lite' ) . '</p>';
				},
			),
			array(
				'key'      => 'google_tag_manager',
				'label'    => __( 'Google Tag Manager', 'agenda-lite' ),
				'desc'     => __( 'Inserta tu contenedor de Google Tag Manager para medir conversiones y reservas.', 'agenda-lite' ),
				'category' => __( 'Marketing', 'agenda-lite' ),
				'logo'     => LITECAL_URL . 'assets/logos/googletagmanager.svg',
				'active'   => ! empty( $options['gtm_enabled'] ) && ! empty( $options['gtm_container_id'] ),
				'config'   => function () use ( $options ) {
					echo '<label class="lc-toggle-row lc-toggle-row-left">';
					echo '<span class="lc-switch"><input type="checkbox" name="gtm_enabled" value="1" ' . checked( 1, $options['gtm_enabled'] ?? 0, false ) . '><span></span></span>';
					echo '<span>' . esc_html__( 'Activar integración', 'agenda-lite' ) . '</span>';
					echo '</label>';
					echo '<label>' . esc_html__( 'ID del contenedor', 'agenda-lite' ) . '</label>';
					echo '<input name="gtm_container_id" value="' . esc_attr( $options['gtm_container_id'] ?? '' ) . '" placeholder="GTM-XXXXXXX" />';
					echo '<p class="description">' . esc_html__( 'Formato esperado: GTM-XXXXXXX. Se cargará en páginas públicas de Agenda Lite.', 'agenda-lite' ) . '</p>';
				},
			),
			array(
				'key'      => 'google_analytics',
				'label'    => __( 'Google Analytics', 'agenda-lite' ),
				'desc'     => __( 'Conecta tu Measurement ID para medir visitas y conversiones en las páginas públicas de Agenda Lite.', 'agenda-lite' ),
				'category' => __( 'Marketing', 'agenda-lite' ),
				'logo'     => LITECAL_URL . 'assets/logos/googleanalytics.svg',
				'active'   => ! empty( $options['ga_enabled'] ) && ! empty( $options['ga_measurement_id'] ),
				'config'   => function () use ( $options ) {
					echo '<label class="lc-toggle-row lc-toggle-row-left">';
					echo '<span class="lc-switch"><input type="checkbox" name="ga_enabled" value="1" ' . checked( 1, $options['ga_enabled'] ?? 0, false ) . '><span></span></span>';
					echo '<span>' . esc_html__( 'Activar integración', 'agenda-lite' ) . '</span>';
					echo '</label>';
					echo '<label>' . esc_html__( 'Measurement ID', 'agenda-lite' ) . '</label>';
					echo '<input name="ga_measurement_id" value="' . esc_attr( $options['ga_measurement_id'] ?? '' ) . '" placeholder="G-XXXXXXXXXX" />';
					echo '<p class="description">' . esc_html__( 'Formato esperado: G-XXXXXXXXXX.', 'agenda-lite' ) . '</p>';
				},
			),
			array(
				'key'      => 'google_ads',
				'label'    => __( 'Google Ads', 'agenda-lite' ),
				'desc'     => __( 'Conecta tu Tag ID de Google Ads para medir conversiones publicitarias en Agenda Lite.', 'agenda-lite' ),
				'category' => __( 'Marketing', 'agenda-lite' ),
				'logo'     => LITECAL_URL . 'assets/logos/googleads.svg',
				'active'   => ! empty( $options['gads_enabled'] ) && ! empty( $options['gads_tag_id'] ),
				'config'   => function () use ( $options ) {
					echo '<label class="lc-toggle-row lc-toggle-row-left">';
					echo '<span class="lc-switch"><input type="checkbox" name="gads_enabled" value="1" ' . checked( 1, $options['gads_enabled'] ?? 0, false ) . '><span></span></span>';
					echo '<span>' . esc_html__( 'Activar integración', 'agenda-lite' ) . '</span>';
					echo '</label>';
					echo '<label>' . esc_html__( 'Tag ID', 'agenda-lite' ) . '</label>';
					echo '<input name="gads_tag_id" value="' . esc_attr( $options['gads_tag_id'] ?? '' ) . '" placeholder="AW-123456789" />';
					echo '<p class="description">' . esc_html__( 'Formato esperado: AW-123456789.', 'agenda-lite' ) . '</p>';
				},
			),
			array(
				'key'      => 'meta_pixel',
				'label'    => __( 'Meta Pixel', 'agenda-lite' ),
				'desc'     => __( 'Conecta tu Pixel de Meta para medir reservas y conversiones.', 'agenda-lite' ),
				'category' => __( 'Marketing', 'agenda-lite' ),
				'logo'     => LITECAL_URL . 'assets/logos/meta.svg',
				'active'   => ! empty( $options['meta_pixel_enabled'] ) && ! empty( $options['meta_pixel_id'] ),
				'config'   => function () use ( $options ) {
					$meta_value = trim( (string) ( $options['meta_pixel_input'] ?? ( $options['meta_pixel_id'] ?? '' ) ) );
					echo '<label class="lc-toggle-row lc-toggle-row-left">';
					echo '<span class="lc-switch"><input type="checkbox" name="meta_pixel_enabled" value="1" ' . checked( 1, $options['meta_pixel_enabled'] ?? 0, false ) . '><span></span></span>';
					echo '<span>' . esc_html__( 'Activar integración', 'agenda-lite' ) . '</span>';
					echo '</label>';
					echo '<label>' . esc_html__( 'Código o Pixel ID', 'agenda-lite' ) . '</label>';
					echo '<textarea name="meta_pixel_input" rows="4" placeholder="1541170397675880 o pega el código completo de Meta Pixel">' . esc_textarea( $meta_value ) . '</textarea>';
					echo '<p class="description">' . esc_html__( 'Puedes pegar solo el Pixel ID o el bloque completo de Meta Pixel. Agenda Lite extrae el ID automáticamente.', 'agenda-lite' ) . '</p>';
				},
			),
			array(
				'key'      => 'payments_transfer',
				'label'    => __( 'Transferencia bancaria', 'agenda-lite' ),
				'desc'     => __( 'Permite reservas con pago manual por transferencia. Las reservas quedan pendientes hasta validación manual del pago.', 'agenda-lite' ),
				'category' => __( 'Pagos', 'agenda-lite' ),
				'logo'     => LITECAL_URL . 'assets/logos/banco.svg',
				'active'   => ! empty( $options['payments_transfer'] ),
				'config'   => function () use ( $options ) {
					$transfer_active = ! empty( $options['payments_transfer'] );
					echo '<label class="lc-toggle-row lc-toggle-row-left">';
					echo '<span class="lc-switch"><input type="checkbox" name="payments_transfer" value="1" data-lc-transfer-toggle data-lc-initial-active="' . ( $transfer_active ? '1' : '0' ) . '" ' . checked( 1, $options['payments_transfer'] ?? 0, false ) . '><span></span></span>';
					echo '<span>' . esc_html__( 'Activar integración', 'agenda-lite' ) . '</span>';
					echo '</label>';
					echo '<label>' . esc_html__( 'Titular / Beneficiario', 'agenda-lite' ) . '</label><input name="transfer_holder" value="' . esc_attr( $options['transfer_holder'] ?? '' ) . '" />';
					echo '<label>' . esc_html__( 'Banco', 'agenda-lite' ) . '</label><input name="transfer_bank" value="' . esc_attr( $options['transfer_bank'] ?? '' ) . '" />';
					echo '<label>' . esc_html__( 'País', 'agenda-lite' ) . '</label><input name="transfer_country" value="' . esc_attr( $options['transfer_country'] ?? '' ) . '" />';
					echo '<label>' . esc_html__( 'Moneda', 'agenda-lite' ) . '</label><input name="transfer_currency" value="' . esc_attr( $options['transfer_currency'] ?? '' ) . '" placeholder="CLP / USD" />';
					echo '<label>' . esc_html__( 'N° de cuenta', 'agenda-lite' ) . '</label><input name="transfer_account_number" value="' . esc_attr( $options['transfer_account_number'] ?? '' ) . '" />';
					echo '<label>' . esc_html__( 'Tipo de cuenta', 'agenda-lite' ) . '</label><input name="transfer_account_type" value="' . esc_attr( $options['transfer_account_type'] ?? '' ) . '" placeholder="' . esc_attr__( 'Corriente / Ahorro', 'agenda-lite' ) . '" />';
						echo '<label>' . esc_html__( 'Correo de confirmación (opcional)', 'agenda-lite' ) . '</label><input name="transfer_confirmation_email" value="' . esc_attr( $options['transfer_confirmation_email'] ?? '' ) . '" />';
						echo '<label>' . esc_html__( 'Datos adicionales (IBAN / SWIFT / ABA / etc.)', 'agenda-lite' ) . '</label>';
						echo '<textarea name="transfer_extra_fields" rows="4" placeholder="' . esc_attr__( "Ejemplo:\nIBAN: ...\nSWIFT: ...", 'agenda-lite' ) . '">' . esc_textarea( $options['transfer_extra_fields'] ?? '' ) . '</textarea>';
						echo '<label>' . esc_html__( 'Instrucciones para el cliente', 'agenda-lite' ) . '</label>';
						echo '<textarea name="transfer_instructions" rows="4" placeholder="' . esc_attr__( 'Indica cómo reportar el pago y qué referencia usar.', 'agenda-lite' ) . '">' . esc_textarea( $options['transfer_instructions'] ?? '' ) . '</textarea>';
						echo '<p class="description">' . esc_html__( 'Las reservas por transferencia quedan en estado Pendiente hasta que confirmes el pago o canceles la reserva manualmente.', 'agenda-lite' ) . '</p>';
				},
			),
		);

		$selected_integration = sanitize_key( wp_unslash( $_GET['integration'] ?? '' ) );
		$selected_app         = null;
		foreach ( $integrations as $app_item ) {
			if ( ! empty( $app_item['coming_soon'] ) ) {
				continue;
			}
			if ( $app_item['key'] === $selected_integration ) {
				$selected_app = $app_item;
				break;
			}
		}

		if ( is_array( $selected_app ) ) {
			echo '<div class="lc-panel lc-integration-sheet">';
			echo '<div class="lc-integration-sheet-header">';
			echo '<div class="lc-integration-sheet-title">';
			if ( ! empty( $selected_app['logo'] ) ) {
				echo '<img class="lc-integration-logo" src="' . esc_url( $selected_app['logo'] ) . '" alt="' . esc_attr( $selected_app['label'] ) . '" />';
			} else {
				echo '<span class="lc-integration-logo lc-integration-logo-icon"><i class="' . esc_attr( $selected_app['icon'] ?? 'ri-plug-line' ) . '"></i></span>';
			}
			echo '<div>';
			echo '<strong>' . esc_html( $selected_app['label'] ) . '</strong>';
			echo '<div class="lc-integration-desc">' . esc_html( $selected_app['desc'] ) . '</div>';
			echo '</div>';
			echo '</div>';
			echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'integrations' ) ) . '">' . esc_html__( 'Volver al listado', 'agenda-lite' ) . '</a>';
			echo '</div>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="lc-integration-sheet-form">';
			wp_nonce_field( 'litecal_save_settings' );
			echo '<input type="hidden" name="action" value="litecal_save_settings" />';
			echo '<input type="hidden" name="tab" value="integrations" />';
			echo '<input type="hidden" name="integration_scope" value="' . esc_attr( $selected_app['key'] ) . '" />';
			echo '<div class="lc-integration-sheet-body">';
			if ( ! empty( $selected_app['config'] ) && is_callable( $selected_app['config'] ) ) {
				call_user_func( $selected_app['config'] );
			}
			echo '</div>';
			echo '<div class="lc-integration-sheet-actions">';
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Guardar cambios', 'agenda-lite' ) . '</button>';
			echo '</div>';
			echo '</form>';
			echo '</div>';
		} else {
			$category_order = array(
				'pagos'      => 1,
				'marketing'  => 2,
				'seguridad'  => 3,
				'calendario' => 4,
				'video'      => 5,
				'salud'      => 6,
			);
			usort(
				$integrations,
				static function ( $a, $b ) use ( $category_order ) {
					$cat_a  = sanitize_key( remove_accents( (string) ( $a['category'] ?? '' ) ) );
					$cat_b  = sanitize_key( remove_accents( (string) ( $b['category'] ?? '' ) ) );
					$rank_a = $category_order[ $cat_a ] ?? 99;
					$rank_b = $category_order[ $cat_b ] ?? 99;
					if ( $rank_a !== $rank_b ) {
						return $rank_a <=> $rank_b;
					}
					return strcasecmp( (string) ( $a['label'] ?? '' ), (string) ( $b['label'] ?? '' ) );
				}
			);
			echo '<div class="lc-integrations-grid">';
			foreach ( $integrations as $app ) {
				$active         = ! empty( $app['active'] );
				$is_coming_soon = ! empty( $app['coming_soon'] );
				echo '<div class="lc-integration-card ' . ( $active ? 'is-active' : '' ) . ( $is_coming_soon ? ' is-coming-soon' : '' ) . '">';
				echo '<div class="lc-integration-head">';
				if ( ! empty( $app['logo'] ) ) {
					echo '<img class="lc-integration-logo" src="' . esc_url( $app['logo'] ) . '" alt="' . esc_attr( $app['label'] ) . '" />';
				} else {
					echo '<span class="lc-integration-logo lc-integration-logo-icon"><i class="' . esc_attr( $app['icon'] ?? 'ri-plug-line' ) . '"></i></span>';
				}
				echo '<div>';
				echo '<div class="lc-integration-title">' . esc_html( $app['label'] ) . '</div>';
				echo '<div class="lc-integration-desc">' . esc_html( $app['desc'] ) . '</div>';
				echo '<div class="lc-integration-meta"><span>' . esc_html__( 'Autor: Agenda Lite', 'agenda-lite' ) . '</span><span class="lc-integration-tag lc-event-tag lc-event-tag--location">' . esc_html( $app['category'] ) . '</span>';
				echo '</div>';
				echo '</div>';
				$status_label = $is_coming_soon ? esc_html__( 'Próximamente', 'agenda-lite' ) : ( $active ? esc_html__( 'Activado', 'agenda-lite' ) : esc_html__( 'Desactivado', 'agenda-lite' ) );
				echo '<div class="lc-integration-status ' . esc_attr( ( $active ? 'is-active' : 'is-inactive' ) . ( $is_coming_soon ? ' is-coming-soon' : '' ) ) . '"><span class="dot"></span>' . esc_html( $status_label ) . '</div>';
				echo '</div>';
				echo '<div class="lc-integration-actions">';
				if ( $is_coming_soon ) {
					echo '<button class="button" type="button" disabled aria-disabled="true">' . esc_html__( 'Próximamente', 'agenda-lite' ) . '</button>';
				} else {
					$integration_url = Helpers::admin_url( 'integrations' ) . '&integration=' . rawurlencode( $app['key'] );
					echo '<a class="button" href="' . esc_url( $integration_url ) . '">' . esc_html__( 'Configurar', 'agenda-lite' ) . '</a>';
				}
				echo '</div>';
				echo '</div>';
			}
			echo '</div>';
		}

		echo '</div>';
		echo '</div>';
		self::shell_end();
	}

	public static function upgrade() {
		if ( class_exists( '\\LiteCalPro\\Licensing\\AdminPage' ) ) {
			try {
				\LiteCalPro\Licensing\AdminPage::render();
				return;
			} catch ( \Throwable $e ) {
					if ( function_exists( 'error_log' ) ) {
						error_log( '[AgendaLite][Add-ons] add-on page fallback: ' . sanitize_text_field( $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Logged only when add-on page throws runtime exception.
				}
				self::flash_notice( esc_html__( 'No se pudo cargar la página solicitada.', 'agenda-lite' ), 'error' );
			}
		}
		$features = array(
			__( 'Multimoneda', 'agenda-lite' ),
			__( 'Pagos online nacionales: Flow, Webpay, Mercado Pago', 'agenda-lite' ),
			__( 'Pagos online internacionales: PayPal, Stripe Checkout', 'agenda-lite' ),
			__( 'Sincronización con Google Calendar', 'agenda-lite' ),
			__( 'Sincronización con Google Meet', 'agenda-lite' ),
			__( 'Sincronización con Zoom', 'agenda-lite' ),
			__( 'Ficha clínica para pacientes, evoluciones y documentos', 'agenda-lite' ),
			__( 'Sobrecupos y horarios extra por profesional', 'agenda-lite' ),
			__( 'Múltiples profesionales por servicio', 'agenda-lite' ),
			__( 'Configuraciones avanzadas por servicio', 'agenda-lite' ),
			__( 'Permitir acompanantes en reservas', 'agenda-lite' ),
			__( 'Autogestión avanzada (reagendar/cancelar con reglas)', 'agenda-lite' ),
			__( 'Límites avanzados (por día y reservas futuras)', 'agenda-lite' ),
			__( 'Recordatorios avanzados por servicio', 'agenda-lite' ),
			__( 'Actualizaciones privadas del complemento', 'agenda-lite' ),
		);
		self::shell_start( 'upgrade' );
		echo '<div class="lc-admin">';
		echo '<div class="lc-upgrade-showcase">';
		echo '<div class="lc-upgrade-showcase__media">';
		echo '<img src="' . esc_url( self::pro_upgrade_image_url() ) . '" alt="' . esc_attr__( 'Agenda Lite', 'agenda-lite' ) . '" loading="eager" decoding="async" />';
		echo '</div>';
		echo '<h1 class="lc-upgrade-showcase__title">' . esc_html__( 'Funciones adicionales', 'agenda-lite' ) . '</h1>';
		echo '<p class="lc-upgrade-showcase__message">' . esc_html__( 'Conoce funciones adicionales para sumar integraciones y flujos avanzados a Agenda Lite.', 'agenda-lite' ) . '</p>';
		echo wp_kses( '<p class="description lc-pro-feature-hint">' . self::pro_upgrade_text_html( __( 'Revisa las funciones adicionales disponibles para Agenda Lite.', 'agenda-lite' ) ) . ' <a class="lc-pro-inline-link" href="' . esc_url( self::pro_upgrade_external_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Ver funciones adicionales', 'agenda-lite' ) . '</a></p>', self::pro_hint_allowed_html() );
		echo '<ul class="lc-upgrade-showcase__list">';
		foreach ( $features as $feature_text ) {
			echo '<li class="lc-upgrade-showcase__item"><span class="lc-upgrade-showcase__dot is-on"></span><span class="lc-upgrade-showcase__text">' . esc_html( $feature_text ) . '</span><span class="lc-upgrade-showcase__state">' . esc_html__( 'Función adicional', 'agenda-lite' ) . '</span></li>';
		}
		echo '</ul>';
		echo '</div>';
		self::shell_end();
	}

	public static function settings() {
		$settings     = get_option( 'litecal_settings', array() );
		$from_name    = $settings['email_from_name'] ?? get_bloginfo( 'name' );
		$from_email   = $settings['email_from_email'] ?? get_option( 'admin_email' );
		$currency     = $settings['currency'] ?? 'USD';
		$tax_settings = self::tax_settings( $settings );
		$tax_enabled  = ! empty( $tax_settings['enabled'] );
		$consent_settings = \LiteCal\Core\Consent::booking_settings( $settings );
		$consent_enabled  = ! empty( $consent_settings['enabled'] );
		$consent_required = ! empty( $consent_settings['required'] );
		$consent_text     = sanitize_text_field( (string) ( $consent_settings['text'] ?? '' ) );
		$consent_policy_doc = \LiteCal\Core\Consent::get_document( $consent_settings['documents'] ?? array(), 'policy' );
		$consent_terms_doc  = \LiteCal\Core\Consent::get_document( $consent_settings['documents'] ?? array(), 'terms' );
		$consent_privacy_page_id = absint( (int) ( is_array( $consent_policy_doc ) ? ( $consent_policy_doc['page_id'] ?? 0 ) : 0 ) );
		$consent_terms_page_id   = absint( (int) ( is_array( $consent_terms_doc ) ? ( $consent_terms_doc['page_id'] ?? 0 ) : 0 ) );
		if ( $consent_privacy_page_id <= 0 ) {
			$consent_privacy_page_id = absint( (int) ( $settings['booking_consent_privacy_page_id'] ?? 0 ) );
		}
		if ( $consent_terms_page_id <= 0 ) {
			$consent_terms_page_id = absint( (int) ( $settings['booking_consent_terms_page_id'] ?? 0 ) );
		}
		$consent_version     = sanitize_text_field( (string) ( $consent_settings['version_hash'] ?? '' ) );
		$time_format  = $settings['time_format'] ?? '12h';
		$asset_mode   = sanitize_key( (string) ( $settings['asset_mode'] ?? 'cdn_fallback' ) );
		if ( ! in_array( $asset_mode, array( 'cdn_fallback', 'local_only' ), true ) ) {
			$asset_mode = 'cdn_fallback';
		}
		$trust_cloudflare_proxy    = ! empty( $settings['trust_cloudflare_proxy'] );
		$revoke_caps_on_deactivate = ! empty( $settings['revoke_caps_on_deactivate'] );
		$seo_brand                 = $settings['seo_brand'] ?? get_bloginfo( 'name' );
		$seo_fallback_description  = $settings['seo_fallback_description'] ?? '';
		$seo_default_image         = $settings['seo_default_image'] ?? '';
		$smtp_host                 = $settings['smtp_host'] ?? '';
		$smtp_port                 = $settings['smtp_port'] ?? '';
		$smtp_user                 = $settings['smtp_user'] ?? '';
		$smtp_pass                 = $settings['smtp_pass'] ?? '';
		$smtp_encryption           = $settings['smtp_encryption'] ?? 'none';
		$appearance                = get_option( 'litecal_appearance', array() );
		$accent                    = $appearance['accent'] ?? '#083a53';
		$accent_text               = $appearance['accent_text'] ?? '#ffffff';
		$templates                 = get_option( 'litecal_email_templates', array() );
		$tab                       = sanitize_text_field( wp_unslash( $_GET['tab'] ?? 'general' ) );
		if ( $tab === 'public_page' ) {
			$tab = 'seo';
		}
		if ( $tab === 'appearance' ) {
			$tab = 'general';
		}
		$allowed_tabs = array( 'general', 'seo', 'security', 'self_service', 'smtp', 'templates', 'advanced' );
		if ( ! in_array( $tab, $allowed_tabs, true ) ) {
			$tab = 'general';
		}
		$template_edit = sanitize_text_field( wp_unslash( $_GET['template'] ?? '' ) );
		$audience      = sanitize_text_field( wp_unslash( $_GET['audience'] ?? 'client' ) );
		if ( ! in_array( $audience, array( 'client', 'team' ), true ) ) {
			$audience = 'client';
		}

		self::shell_start( 'settings' );
		echo '<div class="lc-admin">';
		echo '<div class="lc-detail-header">';
		echo '<div><div class="lc-detail-title">' . esc_html__( 'Ajustes', 'agenda-lite' ) . '</div><p class="description lc-detail-description">' . esc_html__( 'Configura preferencias generales, seguridad, correos y personalización de Agenda Lite.', 'agenda-lite' ) . '</p></div>';
		echo '<div class="lc-detail-actions">';
		echo '<button class="button button-primary" type="submit" form="lc-settings-form">' . esc_html__( 'Guardar', 'agenda-lite' ) . '</button>';
		echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'settings' ) ) . '">' . esc_html__( 'Cancelar', 'agenda-lite' ) . '</a>';
		echo '</div>';
		echo '</div>';
		echo '<div class="lc-detail-layout">';
		echo '<aside class="lc-subnav">';
			$tabs = array(
				'general'   => array(
					'label' => __( 'General', 'agenda-lite' ),
					'desc'  => __( 'Preferencias básicas', 'agenda-lite' ),
					'icon'  => 'ri-settings-3-line',
			),
			'seo'       => array(
				'label' => __( 'SEO', 'agenda-lite' ),
				'desc'  => __( 'Metadatos del plugin', 'agenda-lite' ),
				'icon'  => 'ri-search-eye-line',
			),
			'security'  => array(
				'label' => __( 'Seguridad antiabuso', 'agenda-lite' ),
				'desc'  => __( 'Límites y verificación', 'agenda-lite' ),
				'icon'  => 'ri-shield-check-line',
			),
			'self_service' => array(
				'label' => __( 'Autogestión', 'agenda-lite' ),
				'desc'  => __( 'Políticas de reservas del cliente', 'agenda-lite' ),
				'icon'  => 'ri-user-settings-line',
			),
			'smtp'      => array(
				'label' => __( 'SMTP', 'agenda-lite' ),
				'desc'  => __( 'Configura el envío de correos', 'agenda-lite' ),
				'icon'  => 'ri-mail-settings-line',
			),
				'templates' => array(
					'label' => __( 'Plantillas de correos', 'agenda-lite' ),
					'desc'  => __( 'Mensajes para clientes y profesionales', 'agenda-lite' ),
					'icon'  => 'ri-draft-line',
				),
				'advanced'  => array(
					'label' => __( 'Avanzado', 'agenda-lite' ),
					'desc'  => __( 'Operación y seguridad técnica', 'agenda-lite' ),
					'icon'  => 'ri-tools-line',
				),
		);
		foreach ( $tabs as $key => $info ) {
			$active = $tab === $key ? 'is-active' : '';
			$url    = Helpers::admin_url( 'settings' ) . '&tab=' . $key;
			echo '<a class="lc-subnav-item ' . esc_attr( $active ) . '" href="' . esc_url( $url ) . '">';
			echo '<span class="lc-subnav-title"><i class="' . esc_attr( $info['icon'] ) . ' lc-subnav-icon"></i>' . esc_html( $info['label'] ) . '</span>';
			echo '<small>' . esc_html( $info['desc'] ) . '</small>';
			echo '</a>';
		}
		echo '</aside>';
		echo '<div>';
		echo '<form id="lc-settings-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'litecal_save_settings' );
		echo '<input type="hidden" name="action" value="litecal_save_settings" />';
		echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';

		if ( $tab === 'templates' ) {
			$legacy_template_keys = array(
				'created_client_subject',
				'created_client_body',
				'created_team_subject',
				'created_team_body',
				'created_admin_subject',
				'created_admin_body',
				'payment_failed_client_subject',
				'payment_failed_client_body',
				'payment_failed_team_subject',
				'payment_failed_team_body',
				'payment_failed_admin_subject',
				'payment_failed_admin_body',
			);
			$legacy_status_keys   = array( 'created_client', 'created_team', 'payment_failed_client', 'payment_failed_team' );
			foreach ( $legacy_template_keys as $legacy_key ) {
				if ( isset( $templates[ $legacy_key ] ) ) {
					unset( $templates[ $legacy_key ] );
				}
			}
			$tpl                   = $templates;
			$statuses              = get_option( 'litecal_email_template_status', array() );
			foreach ( $legacy_status_keys as $legacy_status_key ) {
				if ( isset( $statuses[ $legacy_status_key ] ) ) {
					unset( $statuses[ $legacy_status_key ] );
				}
			}
			$sections = array(
				'confirmed'       => array(
					'label' => __( 'Reserva confirmada', 'agenda-lite' ),
					'desc'  => __( 'Notificación cuando se confirma una cita.', 'agenda-lite' ),
				),
				'cancelled'       => array(
					'label' => __( 'Reserva cancelada', 'agenda-lite' ),
					'desc'  => __( 'Aviso al cancelar una reserva.', 'agenda-lite' ),
				),
				'rescheduled'     => array(
					'label' => __( 'Reserva reagendada', 'agenda-lite' ),
					'desc'  => __( 'Aviso cuando cambia fecha u hora.', 'agenda-lite' ),
				),
				'updated'         => array(
					'label' => __( 'Reserva actualizada', 'agenda-lite' ),
					'desc'  => __( 'Aviso cuando cambia profesional u otros datos relevantes.', 'agenda-lite' ),
				),
				'payment_expired' => array(
					'label' => __( 'Pago expirado', 'agenda-lite' ),
					'desc'  => __( 'Aviso cuando vence el tiempo de pago.', 'agenda-lite' ),
				),
			);
			if ( $template_edit && isset( $sections[ $template_edit ] ) ) {
				$label           = $sections[ $template_edit ]['label'];
				$get             = function ( $key, $fallback ) use ( $tpl ) {
					$val = $tpl[ $key ] ?? '';
					return $val !== '' ? $val : $fallback;
				};
				$template_locked = false;
				echo '<div class="lc-card">';
				$audience_label = $audience === 'client'
					? __( 'Cliente', 'agenda-lite' )
					: ( $audience === 'team' ? __( 'Profesional', 'agenda-lite' ) : __( 'Cuenta', 'agenda-lite' ) );
				echo '<div class="lc-inline-title"><strong>' . esc_html( $label ) . ' · ' . esc_html( $audience_label ) . '</strong></div>';
				$template_tokens        = array(
					'{cliente}'      => __( 'Cliente', 'agenda-lite' ),
					'{staff_member}' => __( 'Profesional', 'agenda-lite' ),
					'{servicio}'     => __( 'Servicio', 'agenda-lite' ),
					'{fecha_humana}' => __( 'Fecha', 'agenda-lite' ),
					'{hora_humana}'  => __( 'Hora', 'agenda-lite' ),
					'{estado}'       => __( 'Estado reserva', 'agenda-lite' ),
					'{estado_pago}'  => __( 'Estado pago', 'agenda-lite' ),
					'{meet_link}'    => __( 'Enlace reunión', 'agenda-lite' ),
					'{organizacion}' => __( 'Organización', 'agenda-lite' ),
				);
				$template_builder_html  = '<div class="lc-template-builder" data-lc-template-builder>';
				$template_builder_html .= '<div class="lc-template-builder-head">';
				$template_builder_html .= '<p class="description lc-template-builder-note">' . esc_html__( 'Arrastra las variables para ordenarlas o suéltalas sobre el asunto y el mensaje. También puedes hacer clic para insertarlas donde tengas el cursor.', 'agenda-lite' ) . '</p>';
				$template_builder_html .= '<div class="lc-template-token-palette" data-lc-template-palette>';
				foreach ( $template_tokens as $token => $token_label ) {
					$template_builder_html .= '<button type="button" class="lc-template-token" draggable="true" data-lc-template-token="' . esc_attr( $token ) . '"><span class="lc-template-token-code">' . esc_html( $token ) . '</span><span class="lc-template-token-label">' . esc_html( $token_label ) . '</span></button>';
				}
				$template_builder_html .= '</div>';
				$template_builder_html .= '</div>';
				$template_builder_html .= '</div>';
					$defaults = array(
					'confirmed'       => array(
						'client_subject' => __( '🎉 Reserva confirmada: {servicio} — {fecha_humana} {hora_humana}', 'agenda-lite' ),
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
						'admin_subject'  => __( '🎉 Reserva confirmada: {servicio} — {fecha_humana} {hora_humana}', 'agenda-lite' ),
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
						'client_subject' => __( '❌ Reserva cancelada: {servicio} — {fecha_humana} {hora_humana}', 'agenda-lite' ),
						'client_body'    => 'Hola {cliente},

Tu reserva para {servicio} fue cancelada.

Si quieres una nueva fecha, puedes volver a reservar cuando quieras en nuestro sitio web.

Un saludo,
{organizacion}',
						'admin_subject'  => __( '❌ Reserva cancelada: {servicio} — {fecha_humana} {hora_humana}', 'agenda-lite' ),
						'admin_body'     => 'Hola {staff_member},

La reserva para {servicio} se marcó como cancelada.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}

Saludos,
{organizacion}',
					),
					'rescheduled'     => array(
						'client_subject' => __( '🎉 Reserva reagendada: {servicio} — {fecha_humana} {hora_humana}', 'agenda-lite' ),
						'client_body'    => 'Hola {cliente},

Tu reserva para {servicio} fue reagendada.

Nueva fecha: {fecha_humana}
Nueva hora: {hora_humana}

Importante
Te recomendamos estar listo(a) unos minutos antes de la hora indicada.

Un saludo,
{organizacion}',
						'admin_subject'  => __( '🎉 Reserva reagendada: {servicio} — {fecha_humana} {hora_humana}', 'agenda-lite' ),
						'admin_body'     => 'Hola {staff_member},

La reserva para {servicio} fue reagendada.

Cliente: {cliente}
Nueva fecha: {fecha_humana}
Nueva hora: {hora_humana}

Saludos,
{organizacion}',
					),
					'updated'         => array(
						'client_subject' => __( '🎉 Reserva actualizada: {servicio} — {fecha_humana} {hora_humana}', 'agenda-lite' ),
						'client_body'    => 'Hola {cliente},

Tu reserva para {servicio} fue actualizada.

Fecha: {fecha_humana}
Hora: {hora_humana}
Estado: {estado}

Este correo confirma cambios relevantes en tu reserva, como profesional asignado u otros datos de atención.

Un saludo,
{organizacion}',
						'admin_subject'  => __( '🎉 Reserva actualizada: {servicio} — {fecha_humana} {hora_humana}', 'agenda-lite' ),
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
					'payment_expired' => array(
						'client_subject' => __( '❌ Se agotó el tiempo para pagar tu reserva: {servicio} — {fecha_humana} {hora_humana}', 'agenda-lite' ),
						'client_body'    => 'Hola {cliente},

La orden de pago de tu reserva para {servicio} venció por tiempo de espera.

Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Si quieres una nueva fecha, puedes volver a reservar cuando quieras en nuestro sitio web.

Un saludo,
{organizacion}',
						'admin_subject'  => __( '❌ Se agotó el tiempo para pagar tu reserva: {servicio} — {fecha_humana} {hora_humana}', 'agenda-lite' ),
						'admin_body'     => 'Hola {staff_member},

Una orden pendiente expiró para {servicio}.

Cliente: {cliente}
Fecha: {fecha_humana}
Hora: {hora_humana}
Estado del pago: {estado_pago}

Saludos,
{organizacion}',
					),
					);
				$def      = $defaults[ $template_edit ];
				if ( $audience === 'client' ) {
					echo '<label>' . esc_html__( 'Asunto', 'agenda-lite' ) . '</label>';
					echo '<input name="templates[' . esc_attr( $template_edit ) . '][client_subject]" value="' . esc_attr( $get( $template_edit . '_client_subject', $def['client_subject'] ) ) . '" data-lc-template-field' . disabled( $template_locked, true, false ) . ( $template_locked ? ' aria-disabled="true"' : '' ) . ' />';
					echo '<label>' . esc_html__( 'Mensaje', 'agenda-lite' ) . '</label>';
					echo '<textarea name="templates[' . esc_attr( $template_edit ) . '][client_body]" rows="6" data-lc-template-field' . disabled( $template_locked, true, false ) . ( $template_locked ? ' aria-disabled="true"' : '' ) . '>' . esc_textarea( $get( $template_edit . '_client_body', $def['client_body'] ) ) . '</textarea>';
				} elseif ( $audience === 'team' ) {
					$admin_subject = $get( $template_edit . '_team_subject', $get( $template_edit . '_admin_subject', $def['admin_subject'] ) );
					$admin_body    = $get( $template_edit . '_team_body', $get( $template_edit . '_admin_body', $def['admin_body'] ) );
					echo '<label>' . esc_html__( 'Asunto', 'agenda-lite' ) . '</label>';
					echo '<input name="templates[' . esc_attr( $template_edit ) . '][team_subject]" value="' . esc_attr( $admin_subject ) . '" data-lc-template-field' . disabled( $template_locked, true, false ) . ( $template_locked ? ' aria-disabled="true"' : '' ) . ' />';
					echo '<label>' . esc_html__( 'Mensaje', 'agenda-lite' ) . '</label>';
					echo '<textarea name="templates[' . esc_attr( $template_edit ) . '][team_body]" rows="6" data-lc-template-field' . disabled( $template_locked, true, false ) . ( $template_locked ? ' aria-disabled="true"' : '' ) . '>' . esc_textarea( $admin_body ) . '</textarea>';
				}
				echo $template_builder_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup built from fixed internal tokens and escaped labels above.
				echo '</div>';
			} else {
					echo '<div class="lc-card lc-event-list">';
					echo '<div class="lc-event-list-header"><span>' . esc_html__( 'Plantillas de correo', 'agenda-lite' ) . '</span></div>';
						echo wp_kses( self::pro_feature_hint_html( __( 'Los recordatorios de reservas pueden configurarse desde Funciones adicionales.', 'agenda-lite' ) ), self::pro_hint_allowed_html() );
						$groups = array(
						'client' => array(
							'label' => __( 'Cliente', 'agenda-lite' ),
							'icon'  => 'ri-user-line',
						),
						'team'   => array(
							'label' => __( 'Profesional', 'agenda-lite' ),
							'icon'  => 'ri-team-line',
						),
					);
					foreach ( $groups as $group_key => $group ) {
						echo '<div class="lc-template-group">';
						echo '<div class="lc-template-group-title"><i class="' . esc_attr( $group['icon'] ) . '"></i>' . esc_html( $group['label'] ) . '</div>';
						foreach ( $sections as $key => $info ) {
							$status_key = $key . '_' . $group_key;
							$is_active  = ! isset( $statuses[ $status_key ] ) || (int) $statuses[ $status_key ] === 1;
							echo '<div class="lc-event-item">';
							echo '<div class="lc-event-info">';
							echo '<div class="lc-inline-title"><strong>' . esc_html( $info['label'] ) . '</strong></div>';
							echo '<div class="lc-event-sub">' . esc_html( $info['desc'] ) . '</div>';
							echo '</div>';
							echo '<div class="lc-event-actions">';
							echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;">';
							wp_nonce_field( 'litecal_toggle_template' );
							echo '<input type="hidden" name="action" value="litecal_toggle_template" />';
							echo '<input type="hidden" name="template" value="' . esc_attr( $status_key ) . '" />';
							echo '<label class="lc-toggle-row lc-toggle-row-left">';
							echo '<input type="hidden" name="active" value="0" />';
							echo '<span class="lc-switch"><input type="checkbox" name="active" value="1" ' . checked( true, $is_active, false ) . ' data-lc-auto-submit><span></span></span>';
							echo '<span>' . ( $is_active ? esc_html__( 'Activo', 'agenda-lite' ) : esc_html__( 'Inactivo', 'agenda-lite' ) ) . '</span>';
							echo '</label>';
							echo '</form>';
							echo '<a class="button" href="' . esc_url( Helpers::admin_url( 'settings' ) . '&tab=templates&template=' . $key . '&audience=' . $group_key ) . '">' . esc_html__( 'Editar', 'agenda-lite' ) . '</a>';
							echo '</div>';
							echo '</div>';
						}
						echo '</div>';
					}
					echo '</div>';
			}
		} elseif ( $tab === 'appearance' ) {
			$show_powered_by = isset( $appearance['show_powered_by'] ) && ! empty( $appearance['show_powered_by'] );
			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Apariencia', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'Define los colores principales del calendario y los botones.', 'agenda-lite' ) . '</p>';
			echo '<label>' . esc_html__( 'Color principal', 'agenda-lite' ) . '</label>';
			echo '<div class="lc-color-row">';
			echo '<span class="lc-pickr-mount" data-lc-pickr-mount><button type="button" class="lc-pickr-trigger" data-lc-pickr-trigger aria-label="' . esc_attr__( 'Seleccionar color principal', 'agenda-lite' ) . '"></button><input class="lc-pickr-native" type="color" value="' . esc_attr( $accent ) . '" data-lc-pickr-native tabindex="-1" aria-hidden="true" /></span>';
			echo '<input class="lc-color-input lc-color-input--picker" type="text" name="accent" value="' . esc_attr( $accent ) . '" data-default-color="#083a53" data-lc-color-input />';
			echo '<span class="lc-color-value" data-lc-color-value>' . esc_html( $accent ) . '</span>';
			echo '</div>';
			echo '<label>' . esc_html__( 'Color de texto en botones', 'agenda-lite' ) . '</label>';
			echo '<div class="lc-color-row">';
			echo '<span class="lc-pickr-mount" data-lc-pickr-mount><button type="button" class="lc-pickr-trigger" data-lc-pickr-trigger aria-label="' . esc_attr__( 'Seleccionar color de texto en botones', 'agenda-lite' ) . '"></button><input class="lc-pickr-native" type="color" value="' . esc_attr( $accent_text ) . '" data-lc-pickr-native tabindex="-1" aria-hidden="true" /></span>';
			echo '<input class="lc-color-input lc-color-input--picker" type="text" name="accent_text" value="' . esc_attr( $accent_text ) . '" data-default-color="#ffffff" data-lc-color-input />';
			echo '<span class="lc-color-value" data-lc-color-value>' . esc_html( $accent_text ) . '</span>';
			echo '</div>';
			echo '<label class="lc-check-row">';
			echo '<input type="hidden" name="show_powered_by" value="0" />';
			echo '<input type="checkbox" name="show_powered_by" value="1" ' . checked( $show_powered_by, true, false ) . ' />';
			echo '<span>' . esc_html__( 'Mostrar “Desarrollado por” debajo del calendario', 'agenda-lite' ) . '</span>';
			echo '</label>';
			echo '<p class="description">' . esc_html__( 'Actívalo si deseas mostrar la marca en el frontend.', 'agenda-lite' ) . '</p>';
			echo '</div>';
		} elseif ( $tab === 'seo' ) {
			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'SEO', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'SEO automático por servicio. Estos valores se usan como respaldo cuando falte información.', 'agenda-lite' ) . '</p>';
			echo '<label>' . esc_html__( 'Imagen SEO global (OG)', 'agenda-lite' ) . '</label>';
			echo '<input type="hidden" name="seo_default_image" value="' . esc_attr( $seo_default_image ) . '" data-lc-seo-image-input />';
			echo '<div class="lc-media-row lc-seo-media-row lc-seo-native-row">';
			echo '<div class="lc-media-preview lc-seo-media-preview lc-seo-native-preview" data-lc-seo-image-preview>';
			if ( ! empty( $seo_default_image ) ) {
				echo '<img src="' . esc_url( $seo_default_image ) . '" alt="' . esc_attr__( 'Imagen SEO', 'agenda-lite' ) . '" />';
			} else {
				echo '<span>' . esc_html__( 'Sin imagen', 'agenda-lite' ) . '</span>';
			}
			echo '</div>';
			echo '<div class="lc-seo-native-links">';
			echo '<a href="#" data-lc-seo-image-upload>' . esc_html__( 'Elegir imagen desde la biblioteca', 'agenda-lite' ) . '</a>';
			echo '<span aria-hidden="true">·</span>';
			echo '<a href="#" data-lc-seo-image-clear>' . esc_html__( 'Quitar imagen', 'agenda-lite' ) . '</a>';
			echo '</div>';
			echo '</div>';
			echo '<label>' . esc_html__( 'Título SEO base (marca/sitio)', 'agenda-lite' ) . '</label>';
			echo '<div class="lc-seo-input-wrap" data-lc-seo-length data-min="30" data-good-max="60" data-warn-max="70">';
			echo '<input name="seo_brand" value="' . esc_attr( $seo_brand ) . '" data-lc-seo-length-input />';
			echo '<div class="lc-seo-length-meter"><span data-lc-seo-length-fill></span></div>';
			echo '<div class="lc-seo-length-meta"><span data-lc-seo-length-status>' . esc_html__( 'Sin texto', 'agenda-lite' ) . '</span><strong data-lc-seo-length-count>0</strong></div>';
			echo '</div>';
			echo '<label>' . esc_html__( 'Descripción SEO global de respaldo', 'agenda-lite' ) . '</label>';
			echo '<div class="lc-seo-input-wrap" data-lc-seo-length data-min="120" data-good-max="155" data-warn-max="175">';
			echo '<textarea name="seo_fallback_description" rows="4" placeholder="' . esc_attr__( 'Describe brevemente tu servicio para usarlo como respaldo SEO.', 'agenda-lite' ) . '" data-lc-seo-length-input>' . esc_textarea( $seo_fallback_description ) . '</textarea>';
			echo '<div class="lc-seo-length-meter"><span data-lc-seo-length-fill></span></div>';
			echo '<div class="lc-seo-length-meta"><span data-lc-seo-length-status>' . esc_html__( 'Sin texto', 'agenda-lite' ) . '</span><strong data-lc-seo-length-count>0</strong></div>';
			echo '</div>';
			echo '<p class="description">' . esc_html__( 'Compatible con Yoast y RankMath: Agenda Lite no duplica título ni meta description cuando detecta esos plugins.', 'agenda-lite' ) . '</p>';
			echo '</div>';
		} elseif ( $tab === 'smtp' ) {
			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'SMTP', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'Conecta tu servidor de correo para enviar notificaciones.', 'agenda-lite' ) . '</p>';
			echo '<label>' . esc_html__( 'Remitente emails', 'agenda-lite' ) . '</label>';
			echo '<input name="email_from_name" value="' . esc_attr( $from_name ) . '" />';
			echo '<label>' . esc_html__( 'Email remitente', 'agenda-lite' ) . '</label>';
			echo '<input name="email_from_email" value="' . esc_attr( $from_email ) . '" />';
			echo '<label>' . esc_html__( 'Host', 'agenda-lite' ) . '</label><input name="smtp_host" value="' . esc_attr( $smtp_host ) . '" />';
			echo '<label>' . esc_html__( 'Puerto', 'agenda-lite' ) . '</label><input name="smtp_port" value="' . esc_attr( $smtp_port ) . '" />';
			echo '<label>' . esc_html__( 'Usuario', 'agenda-lite' ) . '</label><input name="smtp_user" value="' . esc_attr( $smtp_user ) . '" />';
			echo '<label>' . esc_html__( 'Contraseña', 'agenda-lite' ) . '</label><input type="password" name="smtp_pass" value="' . esc_attr( $smtp_pass ) . '" />';
			echo '<label>' . esc_html__( 'Encriptación', 'agenda-lite' ) . '</label><select name="smtp_encryption">';
			$enc = array(
				'none' => __( 'Ninguna', 'agenda-lite' ),
				'ssl'  => 'SSL',
				'tls'  => 'TLS',
			);
			foreach ( $enc as $key => $label ) {
				echo '<option value="' . esc_attr( $key ) . '" ' . selected( (string) $smtp_encryption, (string) $key, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
			echo '</div>';
			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Prueba de conexión', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'Envía un correo de prueba usando los datos ingresados.', 'agenda-lite' ) . '</p>';
			echo '<label>' . esc_html__( 'Email de prueba', 'agenda-lite' ) . '</label><input name="smtp_test_email" value="' . esc_attr( $from_email ) . '" />';
			echo '<button class="button" type="submit" formaction="' . esc_url( admin_url( 'admin-post.php' ) ) . '" formmethod="post" form="lc-settings-form" name="action" value="litecal_test_smtp">' . esc_html__( 'Probar conexión', 'agenda-lite' ) . '</button>';
			echo '</div>';
			} elseif ( $tab === 'security' ) {
				echo '<div class="lc-card">';
				echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Seguridad antiabuso', 'agenda-lite' ) . '</strong></div>';
				echo '<p class="description">' . esc_html__( 'Agenda Lite protege las reservas con límites automáticos, verificación por correo cuando detecta actividad sospechosa y bloqueo preventivo de intentos abusivos.', 'agenda-lite' ) . '</p>';
				echo '<ul class="lc-settings-list">';
				echo '<li>' . esc_html__( 'Periodo de evaluación por defecto: 24 horas.', 'agenda-lite' ) . '</li>';
				echo '<li>' . esc_html__( 'Verificación por correo: 1 código activo por cliente.', 'agenda-lite' ) . '</li>';
				echo '<li>' . esc_html__( 'Bloqueo preventivo: se aplica ante patrones repetidos por correo, teléfono, dispositivo o IP.', 'agenda-lite' ) . '</li>';
					echo '</ul>';
						echo wp_kses( self::pro_feature_hint_html( __( 'Para reglas configurables y gestión más granular, revisa Funciones adicionales.', 'agenda-lite' ) ), self::pro_hint_allowed_html() );
				echo '</div>';
			} elseif ( $tab === 'self_service' ) {
				echo '<div class="lc-card">';
					echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Autogestión', 'agenda-lite' ) . '</strong></div>';
						echo wp_kses( self::pro_feature_hint_html( __( 'Las políticas avanzadas de reagendado y cancelación pueden ampliarse desde Funciones adicionales.', 'agenda-lite' ) ), self::pro_hint_allowed_html() );
				echo '</div>';
			} elseif ( $tab === 'advanced' ) {
			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Carga de librerías externas', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'Controla cómo se cargan los assets externos del plugin. En modo offline se bloquea cualquier CDN.', 'agenda-lite' ) . '</p>';
			echo '<select name="asset_mode">';
			echo '<option value="cdn_fallback" ' . selected( $asset_mode, 'cdn_fallback', false ) . '>' . esc_html__( 'Preferir local + respaldo CDN', 'agenda-lite' ) . '</option>';
			echo '<option value="local_only" ' . selected( $asset_mode, 'local_only', false ) . '>' . esc_html__( 'Solo local (modo offline)', 'agenda-lite' ) . '</option>';
			echo '</select>';
			echo '</div>';

			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Revocar permisos al desactivar el plugin', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'Al desactivar el plugin se eliminan los permisos adicionales de Agenda Lite para los roles seleccionados.', 'agenda-lite' ) . '</p>';
			echo '<label class="lc-check-row">';
			echo '<input type="hidden" name="revoke_caps_on_deactivate" value="0" />';
			echo '<input type="checkbox" name="revoke_caps_on_deactivate" value="1" ' . checked( $revoke_caps_on_deactivate, true, false ) . ' />';
			echo '<span>' . esc_html__( 'Activar revocación automática', 'agenda-lite' ) . '</span>';
			echo '</label>';
			echo '</div>';

			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Confiar en Cloudflare proxy para detectar IP real (CF-Connecting-IP)', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'Activa esto solo si tu origen está protegido detrás de Cloudflare (o un proxy local confiable) y no es accesible de forma directa desde internet.', 'agenda-lite' ) . '</p>';
			echo '<label class="lc-check-row">';
			echo '<input type="hidden" name="trust_cloudflare_proxy" value="0" />';
			echo '<input type="checkbox" name="trust_cloudflare_proxy" value="1" ' . checked( $trust_cloudflare_proxy, true, false ) . ' />';
			echo '<span>' . esc_html__( 'Activar esta opción', 'agenda-lite' ) . '</span>';
			echo '</label>';
			echo '</div>';

			$firewall_warnings = Helpers::firewall_compatibility_warnings();
			if ( ! empty( $firewall_warnings ) ) {
				echo '<div class="lc-card">';
				echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Compatibilidad con sesiones y seguridad', 'agenda-lite' ) . '</strong></div>';
				echo '<p class="description">' . esc_html__( 'Agenda Lite mantiene validaciones seguras de WordPress. Si un plugin de seguridad rota salts, altera cookies o invalida nonces, algunas acciones internas pueden requerir ajustar esa opción en el plugin de seguridad.', 'agenda-lite' ) . '</p>';
				foreach ( $firewall_warnings as $warning ) {
					echo '<div class="notice notice-warning inline"><p>' . esc_html( $warning ) . '</p></div>';
				}
					echo '</div>';
				}
		} else {
			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Preferencias', 'agenda-lite' ) . '</strong></div>';
			echo '<label>' . esc_html__( 'Moneda global', 'agenda-lite' ) . '</label>';
			echo '<select name="currency" data-lc-currency-select>';
			$currencies = array(
				'USD' => 'USD (Dólar estadounidense)',
				'CLP' => 'CLP (Peso chileno)',
			);
			foreach ( $currencies as $code => $label ) {
				echo '<option value="' . esc_attr( $code ) . '" ' . selected( (string) $currency, (string) $code, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
			echo '<p class="description">' . esc_html__( 'Esta moneda se usa para los precios de reserva y pagos. Si cambias esta configuración, recuerda actualizar los precios en cada uno de tus servicios.', 'agenda-lite' ) . '</p>';
			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Impuestos', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'Configura un impuesto global para todas las reservas. Mantiene compatibilidad con multimoneda y se aplica en frontend, recibos y correos.', 'agenda-lite' ) . '</p>';
			echo '<div class="lc-tax-field">';
			echo '<label>' . esc_html__( '¿Activar impuestos?', 'agenda-lite' ) . '</label>';
			echo '<select name="tax_enabled" data-lc-tax-toggle>';
			echo '<option value="0"' . selected( $tax_enabled, false, false ) . '>' . esc_html__( 'No', 'agenda-lite' ) . '</option>';
			echo '<option value="1"' . selected( $tax_enabled, true, false ) . '>' . esc_html__( 'Sí', 'agenda-lite' ) . '</option>';
			echo '</select>';
			echo '</div>';
			$tax_panel_style = $tax_enabled ? '' : ' style="display:none;"';
			echo '<div class="lc-tax-panel"' . wp_kses_data( $tax_panel_style ) . ' data-lc-tax-panel>';
			echo '<div class="lc-row">';
			echo '<div>';
			echo '<label>' . esc_html__( 'Nombre del impuesto', 'agenda-lite' ) . '</label>';
			echo '<input type="text" name="tax_label" value="' . esc_attr( $tax_settings['label'] ) . '" maxlength="40" placeholder="' . esc_attr__( 'IVA / VAT / Tax', 'agenda-lite' ) . '" />';
			echo '</div>';
			echo '<div>';
			echo '<label>' . esc_html__( 'Tasa (%)', 'agenda-lite' ) . '</label>';
			echo '<div class="lc-input-suffix"><input type="number" min="0" max="100" step="0.01" name="tax_rate" value="' . esc_attr( \LiteCal\Admin\Admin::format_money( (float) $tax_settings['rate'], 'USD' ) ) . '" /><span>%</span></div>';
			echo '</div>';
			echo '</div>';
			echo '<div class="lc-tax-field">';
			echo '<label>' . esc_html__( '¿El precio ingresado incluye impuesto?', 'agenda-lite' ) . '</label>';
			echo '<select name="tax_prices_include" data-lc-tax-prices-include>';
			echo '<option value="0"' . selected( ! empty( $tax_settings['prices_include'] ), false, false ) . '>' . esc_html__( 'No, se suma al total', 'agenda-lite' ) . '</option>';
			echo '<option value="1"' . selected( ! empty( $tax_settings['prices_include'] ), true, false ) . '>' . esc_html__( 'Sí, el precio ya lo incluye', 'agenda-lite' ) . '</option>';
			echo '</select>';
			echo '</div>';
			$hint_include_style = ! empty( $tax_settings['prices_include'] ) ? '' : ' style="display:none;"';
			echo '<div class="lc-tax-field" data-lc-tax-hint-include' . wp_kses_data( $hint_include_style ) . '>';
			echo '<label>' . esc_html__( 'Texto cuando el precio incluye impuesto', 'agenda-lite' ) . '</label>';
			echo '<input type="text" name="tax_hint_include" value="' . esc_attr( (string) ( $tax_settings['hint_include'] ?? '' ) ) . '" maxlength="80" placeholder="' . esc_attr__( 'IVA incluido', 'agenda-lite' ) . '" />';
			echo '</div>';
			$hint_exclude_style = ! empty( $tax_settings['prices_include'] ) ? ' style="display:none;"' : '';
			echo '<div class="lc-tax-field" data-lc-tax-hint-exclude' . wp_kses_data( $hint_exclude_style ) . '>';
			echo '<label>' . esc_html__( 'Texto cuando el precio NO incluye impuesto', 'agenda-lite' ) . '</label>';
			echo '<input type="text" name="tax_hint_exclude" value="' . esc_attr( (string) ( $tax_settings['hint_exclude'] ?? '' ) ) . '" maxlength="80" placeholder="' . esc_attr__( '+ IVA', 'agenda-lite' ) . '" />';
			echo '</div>';
			echo '<div class="lc-tax-field">';
			echo '<label>' . esc_html__( 'Mostrar desglose en resumen, correos y recibos', 'agenda-lite' ) . '</label>';
			echo '<select name="tax_show_breakdown">';
			echo '<option value="0"' . selected( ! empty( $tax_settings['show_breakdown'] ), false, false ) . '>' . esc_html__( 'No', 'agenda-lite' ) . '</option>';
			echo '<option value="1"' . selected( ! empty( $tax_settings['show_breakdown'] ), true, false ) . '>' . esc_html__( 'Sí', 'agenda-lite' ) . '</option>';
			echo '</select>';
			echo '</div>';
			echo '</div>';
			echo '</div>';

			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Formato horario', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'Define si la hora se muestra en 12h (am/pm) o en formato 24h en el frontend y backend.', 'agenda-lite' ) . '</p>';
			echo '<select name="time_format">';
			echo '<option value="12h" ' . selected( $time_format, '12h', false ) . '>' . esc_html__( '12 horas (am/pm)', 'agenda-lite' ) . '</option>';
			echo '<option value="24h" ' . selected( $time_format, '24h', false ) . '>' . esc_html__( '24 horas', 'agenda-lite' ) . '</option>';
			echo '</select>';
			echo '</div>';

			$tz       = wp_timezone_string();
			$offset   = get_option( 'gmt_offset', 0 );
			$tz_label = $tz;
			if ( ! $tz ) {
				$sign     = $offset >= 0 ? '+' : '-';
				$abs      = abs( $offset );
				$hours    = floor( $abs );
				$mins     = ( $abs - $hours ) * 60;
				$tz_label = sprintf( 'UTC%s%02d:%02d', $sign, $hours, $mins );
			}
			$time_now = self::time_now_in_tz( $tz );
			$note     = $tz ? '' : ' (configura la zona horaria en Ajustes > Generales de WordPress)';
			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Zona horaria', 'agenda-lite' ) . '</strong></div>';
			echo '<div class="lc-readonly-row">';
			echo '<div>' . esc_html( $tz_label ) . '</div>';
			echo '<a class="button button-link" href="' . esc_url( admin_url( 'options-general.php' ) ) . '" target="_blank">Cambiar en WordPress</a>';
			echo '</div>';
			echo '<p class="description">Zona horaria del sitio: ' . esc_html( $tz_label ) . '. Hora actual: ' . esc_html( $time_now ) . '.' . esc_html( $note ) . '</p>';
			echo '</div>';

			$show_powered_by = isset( $appearance['show_powered_by'] ) && ! empty( $appearance['show_powered_by'] );
			echo '<div class="lc-card">';
			echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Apariencia', 'agenda-lite' ) . '</strong></div>';
			echo '<p class="description">' . esc_html__( 'Define los colores del calendario en frontend.', 'agenda-lite' ) . '</p>';
			echo '<div class="lc-row">';
			echo '<div>';
			echo '<label>' . esc_html__( 'Color principal', 'agenda-lite' ) . '</label>';
			echo '<div class="lc-color-row">';
			echo '<span class="lc-pickr-mount" data-lc-pickr-mount><button type="button" class="lc-pickr-trigger" data-lc-pickr-trigger aria-label="' . esc_attr__( 'Seleccionar color principal', 'agenda-lite' ) . '"></button><input class="lc-pickr-native" type="color" value="' . esc_attr( $accent ) . '" data-lc-pickr-native tabindex="-1" aria-hidden="true" /></span>';
			echo '<input class="lc-color-input lc-color-input--picker" type="text" name="accent" value="' . esc_attr( $accent ) . '" data-default-color="#083a53" data-lc-color-input />';
			echo '<span class="lc-color-value" data-lc-color-value>' . esc_html( $accent ) . '</span>';
			echo '</div>';
			echo '</div>';
			echo '<div>';
			echo '<label>' . esc_html__( 'Color de texto en botones', 'agenda-lite' ) . '</label>';
			echo '<div class="lc-color-row">';
			echo '<span class="lc-pickr-mount" data-lc-pickr-mount><button type="button" class="lc-pickr-trigger" data-lc-pickr-trigger aria-label="' . esc_attr__( 'Seleccionar color de texto en botones', 'agenda-lite' ) . '"></button><input class="lc-pickr-native" type="color" value="' . esc_attr( $accent_text ) . '" data-lc-pickr-native tabindex="-1" aria-hidden="true" /></span>';
			echo '<input class="lc-color-input lc-color-input--picker" type="text" name="accent_text" value="' . esc_attr( $accent_text ) . '" data-default-color="#ffffff" data-lc-color-input />';
			echo '<span class="lc-color-value" data-lc-color-value>' . esc_html( $accent_text ) . '</span>';
			echo '</div>';
			echo '</div>';
			echo '</div>';
			echo '</div>';
				echo '<div class="lc-card">';
				echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Marca', 'agenda-lite' ) . '</strong></div>';
				echo '<label class="lc-check-row">';
				echo '<input type="hidden" name="show_powered_by" value="0" />';
				echo '<input type="checkbox" name="show_powered_by" value="1" ' . checked( $show_powered_by, true, false ) . ' />';
				echo '<span>' . esc_html__( 'Mostrar “Desarrollado por” debajo del calendario', 'agenda-lite' ) . '</span>';
				echo '</label>';
				echo '<p class="description">' . esc_html__( 'Actívalo si deseas mostrar la marca en el frontend.', 'agenda-lite' ) . '</p>';
				echo '</div>';

				echo '<div class="lc-card">';
				echo '<div class="lc-inline-title"><strong>' . esc_html__( 'Consentimiento en formulario', 'agenda-lite' ) . '</strong></div>';
				echo '<p class="description">' . esc_html__( 'Configura el consentimiento global que se mostrará antes de confirmar una reserva.', 'agenda-lite' ) . '</p>';
				echo '<label class="lc-check-row">';
				echo '<input type="hidden" name="booking_consent_enabled" value="0" />';
				echo '<input type="checkbox" name="booking_consent_enabled" value="1" ' . checked( $consent_enabled, true, false ) . ' />';
				echo '<span>' . esc_html__( 'Mostrar checkbox de consentimiento en el formulario de reserva', 'agenda-lite' ) . '</span>';
				echo '</label>';
				echo '<label class="lc-check-row">';
				echo '<input type="hidden" name="booking_consent_required" value="0" />';
				echo '<input type="checkbox" name="booking_consent_required" value="1" ' . checked( $consent_required, true, false ) . ' />';
				echo '<span>' . esc_html__( 'Exigir aceptación para completar la reserva', 'agenda-lite' ) . '</span>';
				echo '</label>';
				echo '<label>' . esc_html__( 'Texto visible del consentimiento', 'agenda-lite' ) . '</label>';
				echo '<input type="text" name="booking_consent_text" value="' . esc_attr( $consent_text ) . '" maxlength="220" placeholder="' . esc_attr__( 'Acepto los {terms} y la {policy}.', 'agenda-lite' ) . '" />';
				echo '<p class="description">' . esc_html__( 'Usa {terms} para Términos y {policy} para Política dentro del texto.', 'agenda-lite' ) . '</p>';
				echo '<label>' . esc_html__( 'Documento para {policy}', 'agenda-lite' ) . '</label>';
				$privacy_select_html = self::consent_legal_document_select_html(
					'booking_consent_privacy_page_id',
					$consent_privacy_page_id,
					esc_html__( 'Selecciona una página o entrada', 'agenda-lite' )
				);
				echo wp_kses(
					$privacy_select_html,
					array(
						'select' => array( 'name' => array() ),
						'option' => array(
							'value'    => array(),
							'selected' => array(),
						),
					)
				);
				echo '<label>' . esc_html__( 'Documento para {terms}', 'agenda-lite' ) . '</label>';
				$terms_select_html = self::consent_legal_document_select_html(
					'booking_consent_terms_page_id',
					$consent_terms_page_id,
					esc_html__( 'Selecciona una página o entrada', 'agenda-lite' )
				);
				echo wp_kses(
					$terms_select_html,
					array(
						'select' => array( 'name' => array() ),
						'option' => array(
							'value'    => array(),
							'selected' => array(),
						),
					)
				);
				echo '<p class="description">' . esc_html__( 'Versión actual del consentimiento (hash):', 'agenda-lite' ) . ' <code>' . esc_html( $consent_version ) . '</code></p>';
				echo '</div>';
			}

		echo '</form>';
		echo '</div>';
		echo '</div>';
		echo '</div>';
		self::shell_end();
	}

	private static function consent_legal_document_choices() {
		static $choices = null;
		if ( is_array( $choices ) ) {
			return $choices;
		}
		$choices = array();
			$posts   = get_posts(
				array(
					'post_type'      => array( 'page', 'post' ),
					'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
					'posts_per_page' => 500,
					'orderby'        => 'title',
					'order'          => 'ASC',
				)
			);
		foreach ( (array) $posts as $post_item ) {
			if ( ! isset( $post_item->ID ) ) {
				continue;
			}
			$post_id = (int) $post_item->ID;
			if ( $post_id <= 0 ) {
				continue;
			}
			$title = get_the_title( $post_id );
			$title = is_string( $title ) ? trim( $title ) : '';
			if ( $title === '' ) {
				$title = __( '(Sin título)', 'agenda-lite' );
			}
			$type_obj   = get_post_type_object( (string) ( $post_item->post_type ?? 'post' ) );
			$type_label = is_object( $type_obj ) && ! empty( $type_obj->labels->singular_name )
				? (string) $type_obj->labels->singular_name
				: __( 'Contenido', 'agenda-lite' );
			$choices[ $post_id ] = sprintf( '%1$s (#%2$d - %3$s)', $title, $post_id, $type_label );
		}
		return $choices;
	}

	private static function consent_legal_document_select_html( $field_name, $selected_id, $none_label ) {
		$field_name = sanitize_key( (string) $field_name );
		$selected_id = absint( (int) $selected_id );
		$none_label  = sanitize_text_field( (string) $none_label );
		$options     = self::consent_legal_document_choices();
		$html  = '<select name="' . esc_attr( $field_name ) . '">';
		$html .= '<option value="0">' . esc_html( $none_label ) . '</option>';
		foreach ( $options as $post_id => $post_label ) {
			$html .= '<option value="' . esc_attr( (string) (int) $post_id ) . '"' . selected( $selected_id, (int) $post_id, false ) . '>' . esc_html( (string) $post_label ) . '</option>';
		}
		$html .= '</select>';
		return $html;
	}
}
