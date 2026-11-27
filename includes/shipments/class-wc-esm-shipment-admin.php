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
		// After the terminal chosen for the order, which is at 20.
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'render_panel' ), 30 );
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

		// Once the carrier reports the parcel moving it has been handed over,
		// and carriers change or cancel only what they have not been handed.
		$moving = '' !== WC_ESM_Delivery::state( $order );

		foreach ( array( 'update', 'cancel' ) as $change ) {
			if ( ! $moving && $provider->supports( $change ) ) {
				$actions[] = $change;
			}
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
	 * Where to cancel a shipment the carrier cannot cancel from here.
	 *
	 * Only while there is something to cancel - sent, and not reported
	 * moving - and only for a carrier with a self-service to point to.
	 *
	 * @param WC_Order                      $order    Order.
	 * @param WC_ESM_Shipment_Registry|null $registry Registry.
	 *
	 * @return string The self-service URL, or '' for no hint.
	 */
	public static function cancel_elsewhere( $order, $registry = null ) {
		$registry = $registry ? $registry : WC_ESM_Shipment_Registry::instance();
		$provider = $registry->provider_for_order( $order );

		if ( ! $provider || $provider->supports( 'cancel' ) || ! WC_ESM_Shipment::is_registered( $order ) || '' !== WC_ESM_Delivery::state( $order ) ) {
			return '';
		}

		return $provider->get_self_service_url();
	}

	/**
	 * The shipment, under the order's shipping address and the terminal
	 * chosen for it, where the rest of the delivery already is.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return void
	 */
	public static function render_panel( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$provider = WC_ESM_Shipment_Registration::provider_for( $order );

		if ( ! $provider ) {
			return;
		}

		$state    = WC_ESM_Order_List::state( $order );
		$states   = WC_ESM_Order_List::states();
		$barcodes = WC_ESM_Shipment::barcodes( $order );
		$error    = WC_ESM_Shipment::error( $order );
		$track    = in_array( 'track', self::available_actions( $order ), true );

		echo '<div class="wc-esm-shipment" style="clear:both;">';

		printf(
			'<p><strong>%s</strong><br>%s</p>',
			/* translators: %s: carrier */
			esc_html( sprintf( __( '%s shipment:', 'wc-estonian-shipping-methods' ), $provider->get_title() ) ),
			esc_html( isset( $states[ $state ] ) ? $states[ $state ] : '' )
		);

		if ( $barcodes ) {
			$codes = array();

			foreach ( $barcodes as $barcode ) {
				$url     = $track ? $provider->get_tracking_url( $barcode ) : '';
				$codes[] = '' !== $url
					? sprintf( '<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>', esc_url( $url ), esc_html( $barcode ) )
					: esc_html( $barcode );
			}

			printf( '<p><strong>%s</strong><br>%s</p>', esc_html__( 'Barcode:', 'wc-estonian-shipping-methods' ), implode( ', ', $codes ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}

		if ( '' !== $error && ! $barcodes ) {
			printf( '<p class="wc-esm-error" style="color:#b32d2e;"><strong>%s</strong> %s</p>', esc_html__( 'Last attempt failed:', 'wc-estonian-shipping-methods' ), esc_html( $error ) );
		}

		if ( 'queued' === $state ) {
			echo '<p>' . esc_html__( 'Waiting in the queue to be sent to the carrier.', 'wc-estonian-shipping-methods' ) . '</p>';
		}

		$buttons = array(
			'register' => array( 'button', __( 'Send to the carrier', 'wc-estonian-shipping-methods' ), '' ),
			'update'   => array( 'button', __( 'Update the shipment', 'wc-estonian-shipping-methods' ), __( 'Send the order\'s current receiver and parcel terminal to the carrier for this shipment? Save the order first if you changed them. Print the label again afterwards if the address on it changed.', 'wc-estonian-shipping-methods' ) ),
			'label'    => array( 'button', __( 'Print the label', 'wc-estonian-shipping-methods' ), '' ),
			'cancel'   => array( 'button-link button-link-delete', __( 'Cancel the shipment', 'wc-estonian-shipping-methods' ), __( 'Cancel this shipment with the carrier? This cannot be undone: the barcode stops working, and sending the order again gives it a new one.', 'wc-estonian-shipping-methods' ) ),
		);

		// Links to the orders list's own endpoint, not a form: this sits
		// inside the order's edit form, and a form inside a form submits the
		// whole order with our nonce in place of its own. The list decides
		// the buttons too, so a queued order offers no second send here.
		$actions = array_intersect( array_keys( $buttons ), WC_ESM_Order_List::actions( $order ) );

		if ( $actions ) {
			echo '<p class="wc-esm-shipment-actions" style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">';

			foreach ( $actions as $action ) {
				list( $class, $label, $confirm ) = $buttons[ $action ];

				printf(
					'<a class="%s" href="%s"%s>%s</a>',
					esc_attr( $class ),
					esc_url( WC_ESM_Order_List::action_url( $action, $order->get_id() ) ),
					'' !== $confirm ? ' onclick="return window.confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : '',
					esc_html( $label )
				);
			}

			echo '</p>';
		}

		$elsewhere = self::cancel_elsewhere( $order );

		if ( '' !== $elsewhere ) {
			printf(
				'<p class="description">%s</p>',
				wp_kses(
					sprintf(
						/* translators: 1: carrier, 2: link to the carrier's self-service */
						__( '%1$s cannot cancel a shipment from here. To cancel it, use %2$s.', 'wc-estonian-shipping-methods' ),
						esc_html( $provider->get_title() ),
						sprintf(
							'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
							esc_url( $elsewhere ),
							/* translators: %s: carrier */
							esc_html( sprintf( __( '%s self-service', 'wc-estonian-shipping-methods' ), $provider->get_title() ) )
						)
					),
					array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) )
				)
			);
		}

		echo '</div>';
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
