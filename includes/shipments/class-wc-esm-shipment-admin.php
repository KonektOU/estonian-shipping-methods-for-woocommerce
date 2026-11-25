<?php
/**
 * Send it, print it, track it, from the order.
 *
 * @package Estonian_Shipping_Methods_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a shopkeeper can do with one order, and with a screen of them.
 *
 * Which buttons appear is a decision, not a template detail, so it lives in
 * available_actions() where it can be tested. Every button is gated on the
 * carrier actually offering the thing: a print button on a carrier that
 * prints no labels is a button that fails when pressed, and a tracking link
 * with no URL behind it opens the page the shopkeeper is already on.
 */
class WC_ESM_Shipment_Admin {

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_filter( 'bulk_actions-edit-shop_order', array( __CLASS__, 'add_bulk_actions' ) );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'add_bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( __CLASS__, 'handle_bulk_action' ), 10, 3 );
	}

	/**
	 * What can be done with this order right now.
	 *
	 * @param WC_Order                      $order    Order.
	 * @param WC_ESM_Shipment_Registry|null $registry Registry, defaulting to the singleton.
	 *
	 * @return array Any of: register, label, track.
	 */
	public static function available_actions( $order, $registry = null ) {
		$registry = $registry ? $registry : WC_ESM_Shipment_Registry::instance();
		$provider = $registry->provider_for_order( $order );

		if ( ! $provider ) {
			// Somebody else's order. Not ours to offer anything on.
			return array();
		}

		if ( ! WC_ESM_Shipment::is_registered( $order ) ) {
			return array( 'register' );
		}

		$actions = array();

		if ( $provider->supports( 'labels' ) ) {
			$actions[] = 'label';
		}

		if ( $provider->supports( 'tracking' ) ) {
			$barcodes = WC_ESM_Shipment::barcodes( $order );
			$barcode  = $barcodes ? reset( $barcodes ) : '';

			// A carrier can declare tracking and still have nothing to track
			// for this parcel - no barcode, or none it recognises.
			if ( '' !== $barcode && '' !== $provider->get_tracking_url( $barcode ) ) {
				$actions[] = 'track';
			}
		}

		return $actions;
	}

	/**
	 * The metabox on the order screen.
	 *
	 * @return void
	 */
	public static function add_meta_box() {
		$screen = class_exists( '\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController' ) && wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
			? wc_get_page_screen_id( 'shop-order' )
			: 'shop_order';

		add_meta_box(
			'wc-esm-shipment',
			__( 'Shipment', 'wc-estonian-shipping-methods' ),
			array( __CLASS__, 'render_meta_box' ),
			$screen,
			'side'
		);
	}

	/**
	 * What the metabox shows.
	 *
	 * @param mixed $post_or_order Post or order.
	 *
	 * @return void
	 */
	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );

		if ( ! $order ) {
			return;
		}

		$actions  = self::available_actions( $order );
		$barcodes = WC_ESM_Shipment::barcodes( $order );
		$error    = WC_ESM_Shipment::error( $order );

		if ( ! $actions && ! $barcodes ) {
			echo '<p>' . esc_html__( 'This order is not shipped by a carrier this plugin handles.', 'wc-estonian-shipping-methods' ) . '</p>';

			return;
		}

		if ( $barcodes ) {
			echo '<p>' . esc_html__( 'Barcode:', 'wc-estonian-shipping-methods' ) . ' ' . esc_html( implode( ', ', $barcodes ) ) . '</p>';
		}

		if ( '' !== $error ) {
			echo '<p class="wc-esm-error"><strong>' . esc_html__( 'Last attempt failed:', 'wc-estonian-shipping-methods' ) . '</strong> ' . esc_html( $error ) . '</p>';
		}

		$labels = array(
			'register' => __( 'Send to the carrier', 'wc-estonian-shipping-methods' ),
			'label'    => __( 'Print the label', 'wc-estonian-shipping-methods' ),
		);

		if ( 'queued' === WC_ESM_Order_List::state( $order ) ) {
			echo '<p>' . esc_html__( 'Waiting in the queue to be sent to the carrier.', 'wc-estonian-shipping-methods' ) . '</p>';
		}

		// Links to the orders list's own endpoint, not a form: this box sits
		// inside the order's edit form, and a form inside a form submits the
		// whole order with our nonce in place of its own. The list decides
		// the buttons too, so a queued order offers no second send here.
		foreach ( WC_ESM_Order_List::actions( $order ) as $action ) {
			printf(
				'<a class="button" href="%s">%s</a> ',
				esc_url( WC_ESM_Order_List::action_url( $action, $order->get_id() ) ),
				esc_html( $labels[ $action ] )
			);
		}

		if ( in_array( 'track', $actions, true ) ) {
			$provider = WC_ESM_Shipment_Registration::provider_for( $order );
			$barcode  = reset( $barcodes );

			printf(
				'<p><a href="%s" target="_blank" rel="noopener noreferrer">%s</a></p>',
				esc_url( $provider->get_tracking_url( $barcode ) ),
				esc_html__( 'Follow the parcel', 'wc-estonian-shipping-methods' )
			);
		}
	}

	/**
	 * Add the bulk actions to the orders list.
	 *
	 * @param array $actions Actions.
	 *
	 * @return array
	 */
	public static function add_bulk_actions( $actions ) {
		$actions['wc_esm_print_labels'] = __( 'Print shipping labels', 'wc-estonian-shipping-methods' );

		return $actions;
	}

	/**
	 * Print a screen of orders.
	 *
	 * @param string $redirect_to Where to go afterwards.
	 * @param string $action      Which bulk action.
	 * @param array  $ids         Order ids.
	 *
	 * @return string
	 */
	public static function handle_bulk_action( $redirect_to, $action, $ids ) {
		if ( 'wc_esm_print_labels' !== $action ) {
			return $redirect_to;
		}

		$orders = array_filter( array_map( 'wc_get_order', array_map( 'absint', (array) $ids ) ) );

		// Bulk printing registers first: there is nothing to print for an
		// order the carrier has never seen, and a shopkeeper who ticked forty
		// orders means to send them.
		foreach ( $orders as $order ) {
			// A queued order is about to be sent by the queue; sending it here
			// as well would race it to the carrier.
			if ( ! WC_ESM_Shipment::is_registered( $order ) && ! WC_ESM_Order_List::is_queued( $order ) ) {
				WC_ESM_Shipment_Registration::register_order( $order->get_id() );
			}
		}

		$orders  = array_filter( array_map( 'wc_get_order', array_map( 'absint', (array) $ids ) ) );
		$outcome = WC_ESM_Shipment_Labels::collect( $orders, WC_ESM_Shipment_Registry::instance() );

		if ( '' !== $outcome['pdf'] ) {
			WC_ESM_Shipment_Labels::stream( $outcome['pdf'] );
		}

		return add_query_arg(
			array(
				'wc_esm_printed'  => (int) $outcome['printed'],
				'wc_esm_problems' => rawurlencode( implode( ' ', $outcome['problems'] ) ),
			),
			$redirect_to
		);
	}
}
