<?php
/**
 * Tell a shop that its carriers can now be connected.
 *
 * @package Estonian_Shipping_Methods_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One dismissible notice, for a shop that has not connected a carrier yet.
 *
 * Shops have used this plugin for years as a list of parcel terminals at the
 * checkout. Sending parcels, printing labels and following deliveries are new,
 * and they sit behind settings nobody has a reason to open. So a shop manager
 * is told, once, where they are - and not again once they dismiss it or
 * connect any carrier, which is the notice having done its job.
 */
class WC_ESM_Connections_Notice {

	const ACTION = 'wc_esm_dismiss_connections_notice';

	/**
	 * Per user: one manager dismissing it does not decide for the others.
	 */
	const DISMISSED = 'wc_esm_connections_notice_dismissed';

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'dismiss_by_ajax' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'dismiss_by_link' ) );
	}

	/**
	 * Whether to show the notice.
	 *
	 * @param bool   $can_manage Whether the user can change the shop's settings.
	 * @param bool   $dismissed  Whether the user dismissed it.
	 * @param bool   $connected  Whether any carrier is connected already.
	 * @param string $section    The settings section on screen, if any.
	 *
	 * @return bool
	 */
	public static function should_show( $can_manage, $dismissed, $connected, $section ) {
		if ( ! $can_manage || $dismissed || $connected ) {
			return false;
		}

		// On a carrier's own screen it would be pointing at itself.
		return 0 !== strpos( (string) $section, 'wc_esm_' );
	}

	/**
	 * Whether any carrier has a setting of its own filled in.
	 *
	 * Only the carrier's own fields count - credentials and the like - not
	 * the automation fields every carrier shares, which have defaults.
	 *
	 * @param WC_ESM_Shipment_Registry $registry Registry.
	 *
	 * @return bool
	 */
	public static function any_connected( $registry ) {
		foreach ( $registry->get_providers() as $provider ) {
			foreach ( array_keys( (array) $provider->get_settings_fields() ) as $key ) {
				$stored = get_option( WC_ESM_Shipment_Settings::option_key( $provider->get_id(), $key ), '' );

				if ( is_scalar( $stored ) && '' !== trim( (string) $stored ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The first carrier's settings screen.
	 *
	 * @param WC_ESM_Shipment_Registry $registry Registry.
	 *
	 * @return string
	 */
	public static function settings_url( $registry ) {
		$providers = $registry->get_providers();
		$first     = $providers ? reset( $providers ) : null;
		$section   = $first ? WC_ESM_Shipment_Settings::section_id( $first->get_id() ) : '';

		return admin_url( 'admin.php?page=wc-settings&tab=shipping' . ( '' !== $section ? '&section=' . rawurlencode( $section ) : '' ) );
	}

	/**
	 * Print the notice, when it is due.
	 *
	 * @return void
	 */
	public static function render() {
		$registry = WC_ESM_Shipment_Registry::instance();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only read to keep the notice off a carrier's own screen.
		$section = isset( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';

		if ( ! self::should_show(
			current_user_can( 'manage_woocommerce' ),
			(bool) get_user_meta( get_current_user_id(), self::DISMISSED, true ),
			self::any_connected( $registry ),
			$section
		) ) {
			return;
		}

		$nonce   = wp_create_nonce( self::ACTION );
		$dismiss = add_query_arg(
			array(
				'action'   => self::ACTION,
				'_wpnonce' => $nonce,
			),
			admin_url( 'admin-post.php' )
		);

		printf(
			'<div class="notice notice-info is-dismissible wc-esm-connections-notice" data-nonce="%1$s"><p><strong>%2$s</strong></p><p>%3$s</p><p><a class="button button-primary" href="%4$s">%5$s</a> <a href="%6$s">%7$s</a></p></div>',
			esc_attr( $nonce ),
			esc_html__( 'Estonian Shipping Methods: connect your carriers', 'wc-estonian-shipping-methods' ),
			esc_html__( 'Omniva, DPD, Smartposti and Cleveron can now be connected to the shop: parcels are registered with the carrier, labels are printed and deliveries followed straight from the orders list. Nothing is sent until you set it up.', 'wc-estonian-shipping-methods' ),
			esc_url( self::settings_url( $registry ) ),
			esc_html__( 'Set up connections', 'wc-estonian-shipping-methods' ),
			esc_url( $dismiss ),
			esc_html__( 'Do not show again', 'wc-estonian-shipping-methods' )
		);

		// The cross WordPress draws only hides the notice; this makes it stay
		// hidden.
		printf(
			'<script>document.addEventListener("click",function(e){var n=e.target.closest(".wc-esm-connections-notice .notice-dismiss");if(!n){return;}var d=new FormData();d.append("action",%1$s);d.append("_wpnonce",n.parentNode.getAttribute("data-nonce"));fetch(%2$s,{method:"POST",credentials:"same-origin",body:d});});</script>',
			wp_json_encode( self::ACTION ),
			wp_json_encode( admin_url( 'admin-ajax.php' ) )
		);
	}

	/**
	 * Remember the dismissal for this user.
	 *
	 * @return bool Whether it was remembered.
	 */
	protected static function dismiss() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '', self::ACTION ) ) {
			return false;
		}

		update_user_meta( get_current_user_id(), self::DISMISSED, time() );

		return true;
	}

	/**
	 * The cross, over AJAX.
	 *
	 * @return void
	 */
	public static function dismiss_by_ajax() {
		if ( self::dismiss() ) {
			wp_send_json_success();
		}

		wp_send_json_error( null, 403 );
	}

	/**
	 * The "do not show again" link, which works without JavaScript.
	 *
	 * @return void
	 */
	public static function dismiss_by_link() {
		if ( ! self::dismiss() ) {
			wp_die( esc_html__( 'The link has expired. Reload the page and try again.', 'wc-estonian-shipping-methods' ), '', array( 'response' => 403 ) );
		}

		$back = wp_get_referer();

		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}
}
