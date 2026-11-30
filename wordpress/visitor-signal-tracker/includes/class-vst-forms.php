<?php
/**
 * Server-side form integrations: Contact Form 7, WPForms, Elementor Pro Forms
 * and WooCommerce checkout. These confirm a real (successful) submission and
 * capture the submitted fields. Generic HTML forms are handled by tracker.js.
 *
 * @package VisitorSignalTracker
 */

defined( 'ABSPATH' ) || exit;

class VST_Forms {

	public static function init() {
		add_action( 'wpcf7_mail_sent', array( __CLASS__, 'cf7' ) );
		add_action( 'wpforms_process_complete', array( __CLASS__, 'wpforms' ), 10, 4 );
		add_action( 'elementor_pro/forms/new_record', array( __CLASS__, 'elementor' ), 10, 2 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'woocommerce' ), 10, 3 );
	}

	/**
	 * Visitor id from the hidden field tracker.js adds to forms, or the cookie.
	 *
	 * @return string
	 */
	public static function visitor_id() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- read-only id lookup inside third-party form handlers that verify their own nonces.
		$candidates = array(
			isset( $_POST['vst_visitor_id'] ) ? sanitize_text_field( wp_unslash( $_POST['vst_visitor_id'] ) ) : '',
			isset( $_COOKIE['vst_vid'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['vst_vid'] ) ) : '',
		);
		// phpcs:enable
		foreach ( $candidates as $c ) {
			$c = strtolower( $c );
			if ( VST_Recorder::valid_id( $c ) ) {
				return $c;
			}
		}
		return '';
	}

	private static function page() {
		$ref = wp_get_referer();
		return $ref ? (string) wp_parse_url( $ref, PHP_URL_PATH ) : '';
	}

	/** Contact Form 7 — fires only after the mail was sent successfully. */
	public static function cf7( $contact_form ) {
		$vid = self::visitor_id();
		if ( ! $vid || ! class_exists( 'WPCF7_Submission' ) ) {
			return;
		}
		$sub    = WPCF7_Submission::get_instance();
		$fields = $sub ? (array) $sub->get_posted_data() : array();
		$title  = is_object( $contact_form ) && method_exists( $contact_form, 'title' ) ? $contact_form->title() : 'Contact Form 7';
		$page   = self::page();
		if ( $sub && method_exists( $sub, 'get_meta' ) && $sub->get_meta( 'url' ) ) {
			$page = (string) wp_parse_url( $sub->get_meta( 'url' ), PHP_URL_PATH );
		}
		VST_Recorder::form_submitted( $vid, null, 'cf7', $title, $fields, $page );
	}

	/** WPForms. */
	public static function wpforms( $fields, $entry, $form_data, $entry_id ) {
		$vid = self::visitor_id();
		if ( ! $vid ) {
			return;
		}
		$out = array();
		foreach ( (array) $fields as $f ) {
			if ( isset( $f['name'] ) && array_key_exists( 'value', $f ) ) {
				$label         = '' !== (string) $f['name'] ? (string) $f['name'] : 'field_' . ( $f['id'] ?? count( $out ) );
				$out[ $label ] = $f['value'];
			}
		}
		$title = isset( $form_data['settings']['form_title'] ) ? $form_data['settings']['form_title'] : 'WPForms';
		VST_Recorder::form_submitted( $vid, null, 'wpforms', $title, $out, self::page() );
	}

	/** Elementor Pro Forms. */
	public static function elementor( $record, $handler ) {
		$vid = self::visitor_id();
		if ( ! $vid || ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return;
		}
		$out = array();
		foreach ( (array) $record->get( 'fields' ) as $id => $f ) {
			$label         = ! empty( $f['title'] ) ? $f['title'] : $id;
			$out[ $label ] = $f['value'] ?? '';
		}
		$name = method_exists( $record, 'get_form_settings' ) ? (string) $record->get_form_settings( 'form_name' ) : 'Elementor form';
		VST_Recorder::form_submitted( $vid, null, 'elementor', $name, $out, self::page() );
	}

	/** WooCommerce checkout = strongest buying signal. */
	public static function woocommerce( $order_id, $posted_data, $order ) {
		$vid = self::visitor_id();
		if ( ! $vid || ! is_object( $order ) ) {
			return;
		}
		$fields = array(
			'Name'     => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			'Email'    => $order->get_billing_email(),
			'Phone'    => $order->get_billing_phone(),
			'Company'  => $order->get_billing_company(),
			'City'     => $order->get_billing_city(),
			'State'    => $order->get_billing_state(),
			'Order'    => '#' . $order->get_order_number(),
			'Total'    => wp_strip_all_tags( html_entity_decode( $order->get_formatted_order_total() ) ),
			'Payment'  => $order->get_payment_method_title(),
		);
		VST_Recorder::form_submitted( $vid, null, 'woocommerce', 'Checkout', $fields, '/checkout' );
	}
}
