<?php
/**
 * Finance/tax/currency helpers extracted from Admin.
 *
 * @package LiteCal
 */

namespace LiteCal\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FinanceService {

	public static function currency_options() {
		return array(
			'ARS' => __( 'ARS (Peso argentino)', 'agenda-lite' ),
			'BRL' => __( 'BRL (Real brasileño)', 'agenda-lite' ),
			'CLP' => __( 'CLP (Peso chileno)', 'agenda-lite' ),
			'COP' => __( 'COP (Peso colombiano)', 'agenda-lite' ),
			'EUR' => __( 'EUR (Euro)', 'agenda-lite' ),
			'MXN' => __( 'MXN (Peso mexicano)', 'agenda-lite' ),
			'PEN' => __( 'PEN (Sol peruano)', 'agenda-lite' ),
			'USD' => __( 'USD (Dólar estadounidense)', 'agenda-lite' ),
			'UYU' => __( 'UYU (Peso uruguayo)', 'agenda-lite' ),
		);
	}

	public static function supported_currency_codes() {
		return array_keys( self::currency_options() );
	}

	public static function currency_flag( $currency ) {
		unset( $currency );
		return '';
	}

	public static function tax_settings( $settings = null ) {
		if ( ! is_array( $settings ) ) {
			$settings = get_option( 'litecal_settings', array() );
		}
		if ( array_key_exists( 'enabled', $settings ) && array_key_exists( 'rate', $settings ) ) {
			$enabled        = ! empty( $settings['enabled'] );
			$label          = sanitize_text_field( (string) ( $settings['label'] ?? __( 'Impuesto', 'agenda-lite' ) ) );
			$rate           = (float) ( $settings['rate'] ?? 0 );
			$prices_include = ! empty( $settings['prices_include'] );
			$show_breakdown = ! empty( $settings['show_breakdown'] );
			$hint_include   = sanitize_text_field( (string) ( $settings['hint_include'] ?? '' ) );
			$hint_exclude   = sanitize_text_field( (string) ( $settings['hint_exclude'] ?? '' ) );
		} else {
			$enabled        = ! empty( $settings['tax_enabled'] );
			$label          = sanitize_text_field( (string) ( $settings['tax_label'] ?? __( 'Impuesto', 'agenda-lite' ) ) );
			$rate           = (float) ( $settings['tax_rate'] ?? 0 );
			$prices_include = ! empty( $settings['tax_prices_include'] );
			$show_breakdown = ! empty( $settings['tax_show_breakdown'] );
			$hint_include   = sanitize_text_field( (string) ( $settings['tax_hint_include'] ?? '' ) );
			$hint_exclude   = sanitize_text_field( (string) ( $settings['tax_hint_exclude'] ?? '' ) );
		}
		if ( $label === '' ) {
			$label = __( 'Impuesto', 'agenda-lite' );
		}
		if ( $rate < 0 ) {
			$rate = 0;
		}
		if ( $rate > 100 ) {
			$rate = 100;
		}
		if ( ! $enabled ) {
			$rate = 0;
		}
		if ( $hint_include === '' ) {
			$hint_include = trim( $label . ' ' . __( 'incluido', 'agenda-lite' ) );
		}
		if ( $hint_exclude === '' ) {
			$hint_exclude = '+ ' . $label;
		}
		return array(
			'enabled'        => $enabled ? 1 : 0,
			'label'          => $label,
			'rate'           => round( $rate, 4 ),
			'prices_include' => $prices_include ? 1 : 0,
			'show_breakdown' => $show_breakdown ? 1 : 0,
			'hint_include'   => $hint_include,
			'hint_exclude'   => $hint_exclude,
		);
	}

	public static function calculate_tax_totals( $amount, $settings = null ) {
		$amount     = max( 0, (float) $amount );
		$tax        = self::tax_settings( $settings );
		$rate       = (float) $tax['rate'];
		$subtotal   = $amount;
		$tax_amount = 0.0;
		$total      = $amount;

		if ( ! empty( $tax['enabled'] ) && $rate > 0 ) {
			if ( ! empty( $tax['prices_include'] ) ) {
				$divider    = 1 + ( $rate / 100 );
				$subtotal   = $divider > 0 ? ( $amount / $divider ) : $amount;
				$tax_amount = $amount - $subtotal;
				$total      = $amount;
			} else {
				$subtotal   = $amount;
				$tax_amount = $subtotal * ( $rate / 100 );
				$total      = $subtotal + $tax_amount;
			}
		}

		return array(
			'enabled'        => ! empty( $tax['enabled'] ) ? 1 : 0,
			'label'          => (string) $tax['label'],
			'rate'           => round( (float) $tax['rate'], 4 ),
			'prices_include' => ! empty( $tax['prices_include'] ) ? 1 : 0,
			'show_breakdown' => ! empty( $tax['show_breakdown'] ) ? 1 : 0,
			'subtotal'       => round( max( 0, (float) $subtotal ), 2 ),
			'tax_amount'     => round( max( 0, (float) $tax_amount ), 2 ),
			'total'          => round( max( 0, (float) $total ), 2 ),
		);
	}

	public static function secondary_currency_enabled( $settings = null ) {
		unset( $settings );
		return false;
	}

	public static function secondary_currency_rates( $settings = null ) {
		unset( $settings );
		return array();
	}

	public static function active_payment_provider_keys( $integrations = null ) {
		if ( ! is_array( $integrations ) ) {
			$integrations = get_option( 'litecal_integrations', array() );
		}
		$active = array();
		if ( ! empty( $integrations['payments_transfer'] ) ) {
			$active[] = 'transfer';
		}
		return $active;
	}

	public static function provider_base_currency( $provider ) {
		$provider = sanitize_text_field( (string) $provider );
		if ( $provider === 'transfer' ) {
			return '';
		}
		return '';
	}

	public static function secondary_currency_provider_rates( $settings = null ) {
		unset( $settings );
		return array();
	}

	public static function payment_provider_currency( $provider, $global_currency, $settings = null ) {
		unset( $settings );
		$provider        = sanitize_text_field( (string) $provider );
		$global_currency = strtoupper( (string) ( $global_currency ?: 'USD' ) );
		if ( $provider === 'transfer' ) {
			return $global_currency;
		}
		return '';
	}

	public static function convert_from_global( $amount, $global_currency, $target_currency, $settings = null ) {
		unset( $settings );
		$global_currency = strtoupper( (string) ( $global_currency ?: 'USD' ) );
		$target_currency = strtoupper( (string) ( $target_currency ?: $global_currency ) );
		if ( $target_currency !== $global_currency ) {
			return 0.0;
		}
		return (float) $amount;
	}

	public static function convert_from_global_for_provider( $amount, $global_currency, $provider, $settings = null ) {
		$target_currency = self::payment_provider_currency( $provider, $global_currency, $settings );
		if ( $target_currency === '' ) {
			return 0.0;
		}
		return (float) $amount;
	}

	public static function payment_methods_for_event( $global_currency, array $event_options = array(), $amount_global = null ) {
		unset( $amount_global );
		$global_currency = strtoupper( (string) ( $global_currency ?: 'USD' ) );
		$integrations    = get_option( 'litecal_integrations', array() );
		$methods         = array();
		if ( ! empty( $integrations['payments_transfer'] ) ) {
			$methods[] = array(
				'key'             => 'transfer',
				'label'           => __( 'Transferencia bancaria', 'agenda-lite' ),
				'desc'            => __( 'Tu reserva quedará Pendiente hasta que confirmemos el pago.', 'agenda-lite' ),
				'logo'            => LITECAL_URL . 'assets/logos/banco.svg',
				'charge_currency' => $global_currency,
				'available'       => true,
			);
		}

		$all_methods      = $methods;
		$has_allowed_list = array_key_exists( 'payment_providers', $event_options );
		$allowed          = $event_options['payment_providers'] ?? array();
		if ( ! is_array( $allowed ) ) {
			$allowed = array_filter( array_map( 'trim', explode( ',', (string) $allowed ) ) );
		}
		if ( $has_allowed_list && empty( $allowed ) ) {
			return array();
		}
		if ( ! empty( $allowed ) ) {
			$allowed    = array_values( array_unique( array_map( 'sanitize_text_field', $allowed ) ) );
			$method_map = array();
			foreach ( $methods as $method ) {
				$method_map[ $method['key'] ] = $method;
			}
			$ordered = array();
			foreach ( $allowed as $method_key ) {
				if ( isset( $method_map[ $method_key ] ) ) {
					$ordered[] = $method_map[ $method_key ];
				}
			}
			$methods = ! empty( $ordered ) ? $ordered : $all_methods;
		}
		return $methods;
	}

	public static function currency_meta( $currency ) {
		$currency = strtoupper( $currency ?: 'CLP' );
		$map      = array(
			'CLP' => array(
				'symbol'   => '$',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '10.000',
			),
			'USD' => array(
				'symbol'   => '$',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'EUR' => array(
				'symbol'   => '€',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '100,00',
			),
			'AUD' => array(
				'symbol'   => '$',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'BRL' => array(
				'symbol'   => 'R$',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '100,00',
			),
			'ARS' => array(
				'symbol'   => '$',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '10.000',
			),
			'COP' => array(
				'symbol'   => '$',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '10.000',
			),
			'CAD' => array(
				'symbol'   => '$',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'CNY' => array(
				'symbol'   => '¥',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'CZK' => array(
				'symbol'   => 'Kč',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '100,00',
			),
			'DKK' => array(
				'symbol'   => 'kr',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '100,00',
			),
			'HKD' => array(
				'symbol'   => 'HK$',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'HUF' => array(
				'symbol'   => 'Ft',
				'decimal'  => '',
				'thousand' => '.',
				'example'  => '100',
			),
			'ILS' => array(
				'symbol'   => '₪',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'JPY' => array(
				'symbol'   => '¥',
				'decimal'  => '',
				'thousand' => ',',
				'example'  => '100',
			),
			'MYR' => array(
				'symbol'   => 'RM',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'MXN' => array(
				'symbol'   => '$',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'PEN' => array(
				'symbol'   => 'S/',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'NOK' => array(
				'symbol'   => 'kr',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '100,00',
			),
			'NZD' => array(
				'symbol'   => '$',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'PHP' => array(
				'symbol'   => '₱',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'PLN' => array(
				'symbol'   => 'zł',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '100,00',
			),
			'GBP' => array(
				'symbol'   => '£',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'RUB' => array(
				'symbol'   => '₽',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'SGD' => array(
				'symbol'   => '$',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'SEK' => array(
				'symbol'   => 'kr',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '100,00',
			),
			'CHF' => array(
				'symbol'   => 'CHF',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'TWD' => array(
				'symbol'   => 'NT$',
				'decimal'  => '',
				'thousand' => ',',
				'example'  => '100',
			),
			'THB' => array(
				'symbol'   => '฿',
				'decimal'  => '.',
				'thousand' => ',',
				'example'  => '100.00',
			),
			'UYU' => array(
				'symbol'   => '$U',
				'decimal'  => ',',
				'thousand' => '.',
				'example'  => '100,00',
			),
		);
		return $map[ $currency ] ?? $map['CLP'];
	}

	public static function parse_money( $value, $currency ) {
		$meta  = self::currency_meta( $currency );
		$value = trim( (string) $value );
		if ( $value === '' ) {
			return 0.0;
		}
		$value = preg_replace( '/[^0-9\\' . preg_quote( $meta['decimal'], '/' ) . '\\' . preg_quote( $meta['thousand'], '/' ) . ']/', '', $value );
		if ( $meta['thousand'] !== '' ) {
			$value = str_replace( $meta['thousand'], '', $value );
		}
		if ( $meta['decimal'] !== '.' ) {
			$value = str_replace( $meta['decimal'], '.', $value );
		}
		return (float) $value;
	}

	public static function format_money( $value, $currency ) {
		$meta          = self::currency_meta( $currency );
		$zero_decimals = array( 'CLP', 'COP', 'JPY', 'HUF', 'TWD' );
		$decimals      = in_array( strtoupper( (string) $currency ), $zero_decimals, true ) ? 0 : 2;
		return number_format( (float) $value, $decimals, $meta['decimal'], $meta['thousand'] );
	}

	public static function format_money_label( $value, $currency ) {
		$currency  = strtoupper( $currency ?: 'CLP' );
		$meta      = self::currency_meta( $currency );
		$formatted = self::format_money( $value, $currency );
		return $meta['symbol'] . $formatted . ' ' . $currency;
	}

}
