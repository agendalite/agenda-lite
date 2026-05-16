<?php
/**
 * Booking consent settings and evidence helpers.
 *
 * @package LiteCal
 */

namespace LiteCal\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Consent {

	public static function booking_settings( $settings = null ) {
		$settings = is_array( $settings ) ? $settings : get_option( 'litecal_settings', array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$enabled  = ! empty( $settings['booking_consent_enabled'] );
		$required = ! empty( $settings['booking_consent_required'] );
		$text     = sanitize_text_field( (string) ( $settings['booking_consent_text'] ?? '' ) );
		$legacy_text = __( 'Acepto el consentimiento de reserva y los documentos legales aplicables.', 'agenda-lite' );
		if ( $text === '' ) {
			$text = __( 'Acepto los {terms} y la {policy}.', 'agenda-lite' );
		} elseif ( $text === $legacy_text ) {
			$text = __( 'Acepto los {terms} y la {policy}.', 'agenda-lite' );
		}

		$privacy_page_id = absint( (int) ( $settings['booking_consent_privacy_page_id'] ?? 0 ) );
		$terms_page_id   = absint( (int) ( $settings['booking_consent_terms_page_id'] ?? 0 ) );
		$privacy_url     = '';
		$terms_url       = '';
		if ( $privacy_page_id > 0 ) {
			$privacy_link = get_permalink( $privacy_page_id );
			$privacy_url  = is_string( $privacy_link ) ? esc_url_raw( $privacy_link ) : '';
		}
		if ( $terms_page_id > 0 ) {
			$terms_link = get_permalink( $terms_page_id );
			$terms_url  = is_string( $terms_link ) ? esc_url_raw( $terms_link ) : '';
		}
		if ( $privacy_url === '' ) {
			$privacy_url = esc_url_raw( (string) ( $settings['booking_consent_privacy_url'] ?? '' ) );
		}
		if ( $terms_url === '' ) {
			$terms_url = esc_url_raw( (string) ( $settings['booking_consent_terms_url'] ?? '' ) );
		}

		$documents = array(
			array(
				'key'     => 'policy',
				'label' => __( 'Política de Privacidad', 'agenda-lite' ),
				'url'   => $privacy_url,
				'page_id' => $privacy_page_id,
			),
			array(
				'key'     => 'terms',
				'label' => __( 'Términos y Condiciones', 'agenda-lite' ),
				'url'   => $terms_url,
				'page_id' => $terms_page_id,
			),
		);

		foreach ( $documents as $index => $document ) {
			$url                            = esc_url_raw( (string) ( $document['url'] ?? '' ) );
			$label                          = sanitize_text_field( (string) ( $document['label'] ?? '' ) );
			$documents[ $index ]['url']     = $url;
			$documents[ $index ]['label']   = $label;
			$documents[ $index ]['page_id'] = absint( (int) ( $document['page_id'] ?? 0 ) );
			$documents[ $index ]['active']  = $url !== '';
		}

		$version_payload = array(
			'enabled'   => $enabled ? 1 : 0,
			'required'  => $required ? 1 : 0,
			'text'      => $text,
			'documents' => array_map(
				static function ( $document ) {
					return array(
						'key'    => sanitize_key( (string) ( $document['key'] ?? '' ) ),
						'label'  => sanitize_text_field( (string) ( $document['label'] ?? '' ) ),
						'url'    => esc_url_raw( (string) ( $document['url'] ?? '' ) ),
						'page_id' => absint( (int) ( $document['page_id'] ?? 0 ) ),
						'active' => ! empty( $document['active'] ) ? 1 : 0,
					);
				},
				$documents
			),
		);
		$version_hash    = hash( 'sha256', (string) wp_json_encode( $version_payload ) );

		return array(
			'enabled'      => $enabled ? 1 : 0,
			'required'     => $required ? 1 : 0,
			'text'         => $text,
			'documents'    => $documents,
			'version_hash' => $version_hash,
		);
	}

	public static function get_document( array $documents, $key ) {
		$key = sanitize_key( (string) $key );
		if ( $key === '' ) {
			return null;
		}
		foreach ( $documents as $document ) {
			if ( ! is_array( $document ) ) {
				continue;
			}
			$doc_key = sanitize_key( (string) ( $document['key'] ?? '' ) );
			if ( $doc_key === $key ) {
				return $document;
			}
			if ( $key === 'policy' && $doc_key === 'privacy_policy' ) {
				return $document;
			}
			if ( $key === 'terms' && $doc_key === 'terms_conditions' ) {
				return $document;
			}
		}
		return null;
	}

	private static function document_markup( array $document, $fallback_label ) {
		$label = sanitize_text_field( (string) ( $document['label'] ?? $fallback_label ) );
		if ( $label === '' ) {
			$label = sanitize_text_field( (string) $fallback_label );
		}
		$url = esc_url( (string) ( $document['url'] ?? '' ) );
		if ( $url !== '' ) {
			return sprintf(
				'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
				esc_url( $url ),
				esc_html( $label )
			);
		}
		return esc_html( $label );
	}

	public static function render_text_html( $text, array $documents = array() ) {
		$text = sanitize_text_field( (string) $text );
		if ( $text === '' ) {
			$text = __( 'Acepto los {terms} y la {policy}.', 'agenda-lite' );
		}

		$terms_doc  = self::get_document( $documents, 'terms' );
		$policy_doc = self::get_document( $documents, 'policy' );
		$terms_html = self::document_markup(
			is_array( $terms_doc ) ? $terms_doc : array(),
			__( 'Términos y Condiciones', 'agenda-lite' )
		);
		$policy_html = self::document_markup(
			is_array( $policy_doc ) ? $policy_doc : array(),
			__( 'Política de Privacidad', 'agenda-lite' )
		);

		$rendered = strtr(
			$text,
			array(
				'{terms}'    => $terms_html,
				'{terms]'    => $terms_html,
				'{policy}'   => $policy_html,
				'{politicy}' => $policy_html,
				'{privacy}'  => $policy_html,
			)
		);

		return wp_kses(
			$rendered,
			array(
				'a' => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
				),
			)
		);
	}

	private static function payload_accepted( array $payload ) {
		if ( ! array_key_exists( 'booking_consent_accepted', $payload ) ) {
			return false;
		}
		$value = $payload['booking_consent_accepted'];
		if ( is_bool( $value ) ) {
			return $value;
		}
		$value = strtolower( trim( (string) $value ) );
		return in_array( $value, array( '1', 'true', 'yes', 'on' ), true );
	}

	public static function validate_booking_payload( array $payload, array $context = array() ) {
		$settings    = self::booking_settings();
		$is_required = ! empty( $settings['enabled'] ) && ! empty( $settings['required'] );
		$is_admin    = ! empty( $context['admin_manual'] );
		$accepted    = self::payload_accepted( $payload );

		if ( $is_required && ! $accepted && ! $is_admin ) {
			return array(
				'valid'    => false,
				'message'  => __( 'Debes aceptar el consentimiento para continuar con tu reserva.', 'agenda-lite' ),
				'accepted' => false,
				'settings' => $settings,
			);
		}

		return array(
			'valid'    => true,
			'message'  => '',
			'accepted' => $accepted,
			'settings' => $settings,
		);
	}

	public static function build_booking_evidence( array $payload, array $context = array() ) {
		$validation = self::validate_booking_payload( $payload, $context );
		$settings   = is_array( $validation['settings'] ?? null ) ? $validation['settings'] : self::booking_settings();
		$accepted   = ! empty( $validation['accepted'] );
		$now        = current_time( 'mysql' );
		$source     = sanitize_key( (string) ( $context['source'] ?? 'booking_form' ) );
		if ( $source === '' ) {
			$source = 'booking_form';
		}

		$active_documents = array_values(
			array_filter(
				array_map(
					static function ( $document ) {
						$url = esc_url_raw( (string) ( $document['url'] ?? '' ) );
						if ( $url === '' ) {
							return null;
						}
						return array(
							'key'   => sanitize_key( (string) ( $document['key'] ?? '' ) ),
							'label' => sanitize_text_field( (string) ( $document['label'] ?? '' ) ),
							'url'   => $url,
						);
					},
					(array) ( $settings['documents'] ?? array() )
				)
			)
		);

		return array(
			'enabled'         => ! empty( $settings['enabled'] ) ? 1 : 0,
			'required'        => ! empty( $settings['required'] ) ? 1 : 0,
			'accepted'        => $accepted ? 1 : 0,
			'accepted_at'     => $accepted ? $now : null,
			'captured_at'     => $now,
			'source'          => $source,
			'consent_text'    => sanitize_text_field( (string) ( $settings['text'] ?? '' ) ),
			'consent_version' => sanitize_text_field( (string) ( $settings['version_hash'] ?? '' ) ),
			'documents'       => $active_documents,
			'ip_prefix'       => sanitize_text_field( (string) ( $context['ip_prefix'] ?? '' ) ),
			'ua_key'          => sanitize_text_field( (string) ( $context['user_agent_key'] ?? '' ) ),
		);
	}
}
