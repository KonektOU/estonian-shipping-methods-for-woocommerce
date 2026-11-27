<?php
/**
 * Sending an order to its carrier, once.
 *
 * @package Estonian_Shipping_Methods_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers shipments with carriers.
 *
 * Two ways in: a shopkeeper pressing a button, and an order reaching the
 * status a carrier was configured for. The button is synchronous, because a
 * person who pressed it wants the answer on screen. The status change is not:
 * it queues the work, because a shop may well pick a status the customer
 * triggers, and a carrier API with a thirty-second timeout has no business on
 * a checkout.
 *
 * Whichever way it arrives, send() is the single door, and it refuses an
 * order that already has a shipment. That refusal is not a nicety - a repeat
 * books and bills a second real parcel, and a browser's back button is enough
 * to cause one.
 */
class WC_ESM_Shipment_Registration {

	const HOOK  = 'wc_esm_register_shipment';
	const GROUP = 'wc-estonian-shipping';

	/**
	 * The option that holds one order's claim to being sent.
	 */
	const CLAIM = 'wc_esm_sending_';

	/**
	 * Longer than any carrier request can take, timeouts included.
	 */
	const CLAIM_EXPIRES = 300;

	/**
	 * Hook up.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 10, 3 );
		add_action( self::HOOK, array( __CLASS__, 'register_order' ) );
	}

	/**
	 * Whether a carrier's chosen status is the one the order just reached.
	 *
	 * An empty setting means never, and that default is what keeps a shop
	 * that has configured nothing from sending real parcels.
	 *
	 * @param string $chosen  Status the carrier was configured for.
	 * @param string $reached Status the order reached.
	 *
	 * @return bool
	 */
	public static function status_matches( $chosen, $reached ) {
		$chosen = (string) $chosen;

		if ( '' === $chosen ) {
			return false;
		}

		// WooCommerce says "wc-completed" in some places and "completed" in
		// others; the setting stores it without the prefix.
		$reached = preg_replace( '/^wc-/', '', (string) $reached );

		return $chosen === $reached;
	}

	/**
	 * Queue an order for its carrier when it reaches the chosen status.
	 *
	 * @param int    $order_id Order id.
	 * @param string $from     Old status.
	 * @param string $to       New status.
	 *
	 * @return void
	 */
	public static function on_status_changed( $order_id, $from, $to ) {
		$order = wc_get_order( $order_id );

		if ( ! $order || WC_ESM_Shipment::is_registered( $order ) ) {
			return;
		}

		$provider = self::provider_for( $order );

		if ( ! $provider || ! self::status_matches( WC_ESM_Shipment_Settings::registration_status( $provider->get_id() ), $to ) ) {
			return;
		}

		self::enqueue( $order_id );
	}

	/**
	 * Put an order in the queue, unless it is already there.
	 *
	 * @param int $order_id Order id.
	 *
	 * @return bool Whether it was queued now.
	 */
	public static function enqueue( $order_id ) {
		$args = array( 'order_id' => (int) $order_id );

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			// Action Scheduler ships with WooCommerce, so this is close to
			// impossible - but falling back to sending now is honest
			// degradation, where doing nothing would lose the shipment
			// silently.
			self::register_order( $order_id );

			return true;
		}

		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
			return false;
		}

		as_schedule_single_action( time(), self::HOOK, $args, self::GROUP );

		return true;
	}

	/**
	 * Send one order to its carrier.
	 *
	 * @param int $order_id Order id.
	 *
	 * @return void
	 */
	public static function register_order( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		$provider = self::provider_for( $order );

		if ( ! $provider ) {
			return;
		}

		self::send( $order, WC_ESM_Order_Snapshot::from_order( $order ), $provider );
	}

	/**
	 * The carrier that carries an order.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return WC_ESM_Shipment_Provider|null
	 */
	public static function provider_for( $order ) {
		return WC_ESM_Shipment_Registry::instance()->provider_for_order( $order );
	}

	/**
	 * Ask a carrier to take an order, and write down what it said.
	 *
	 * The one door every path goes through, so the already-sent guard cannot
	 * be walked around.
	 *
	 * @param WC_Order                 $order    Order.
	 * @param array                    $snapshot Order snapshot.
	 * @param WC_ESM_Shipment_Provider $provider Carrier.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	public static function send( $order, $snapshot, $provider ) {
		if ( WC_ESM_Shipment::is_registered( $order ) ) {
			return self::already_sent();
		}

		// Checking and then asking the carrier is not enough on its own: two
		// requests - the queue and a button, say - can both find the order
		// unsent and both book a parcel. Only one of them gets the claim.
		if ( ! self::claim( $order->get_id() ) ) {
			return WC_ESM_Shipment_Result::failure(
				__( 'This order is being sent to the carrier right now.', 'wc-estonian-shipping-methods' ),
				'being_sent'
			);
		}

		try {
			// The order in hand was loaded before the claim; another request
			// may have sent it since.
			$fresh = function_exists( 'wc_get_order' ) && $order->get_id() ? wc_get_order( $order->get_id() ) : null;

			if ( $fresh && WC_ESM_Shipment::is_registered( $fresh ) ) {
				return self::already_sent();
			}

			try {
				$result = $provider->register( $snapshot );
			} catch ( \Throwable $e ) {
				// A carrier integration must not be able to white-screen
				// somebody else's order status change.
				$result = WC_ESM_Shipment_Result::failure( $e->getMessage() );
			}

			WC_ESM_Shipment::record( $order, $result );
			$order->add_order_note( self::note( $provider, $result ) );

			return $result;
		} finally {
			self::release( $order->get_id() );
		}
	}

	/**
	 * Send the order as it is now to the carrier for the shipment it already
	 * has - after the receiver or the parcel terminal changed.
	 *
	 * The shipment stays either way: a refused update leaves the parcel as
	 * it was registered, which is what the note says.
	 *
	 * @param WC_Order                 $order    Order.
	 * @param array                    $snapshot Order snapshot.
	 * @param WC_ESM_Shipment_Provider $provider Carrier.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	public static function update( $order, $snapshot, $provider ) {
		$barcodes = WC_ESM_Shipment::barcodes( $order );

		try {
			$result = $provider->update( $snapshot, $barcodes );
		} catch ( \Throwable $e ) {
			$result = WC_ESM_Shipment_Result::failure( $e->getMessage() );
		}

		$order->add_order_note(
			$result->is_success()
				/* translators: 1: carrier, 2: barcodes */
				? sprintf( __( '%1$s: shipment %2$s was updated with the order\'s current details.', 'wc-estonian-shipping-methods' ), $provider->get_title(), implode( ', ', $barcodes ) )
				/* translators: 1: carrier, 2: what the carrier said */
				: sprintf( __( '%1$s: the shipment was not updated. %2$s', 'wc-estonian-shipping-methods' ), $provider->get_title(), $result->get_message() )
		);

		return $result;
	}

	/**
	 * Ask the carrier to cancel an order's shipment, and write down what it
	 * said.
	 *
	 * Only a cancel the carrier confirmed clears the order: a refused one
	 * means the parcel is still the carrier's, so its barcode stays.
	 *
	 * @param WC_Order                 $order    Order.
	 * @param WC_ESM_Shipment_Provider $provider Carrier.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	public static function cancel( $order, $provider ) {
		$barcodes = WC_ESM_Shipment::barcodes( $order );
		$refs     = WC_ESM_Shipment::label_refs( $order );

		try {
			// The carrier is asked by what it labels the shipment by - DPD's
			// shipment id, not its parcel numbers - and the note names the
			// parcels the shopkeeper knows.
			$result = $provider->cancel( $refs ? $refs : $barcodes );
		} catch ( \Throwable $e ) {
			$result = WC_ESM_Shipment_Result::failure( $e->getMessage() );
		}

		if ( $result->is_success() ) {
			WC_ESM_Shipment::forget( $order );

			/* translators: 1: carrier, 2: barcodes */
			$order->add_order_note( sprintf( __( '%1$s: shipment %2$s was cancelled.', 'wc-estonian-shipping-methods' ), $provider->get_title(), implode( ', ', $barcodes ? $barcodes : $refs ) ) );
		} else {
			/* translators: 1: carrier, 2: what the carrier said */
			$order->add_order_note( sprintf( __( '%1$s: the shipment was not cancelled. %2$s', 'wc-estonian-shipping-methods' ), $provider->get_title(), $result->get_message() ) );
		}

		return $result;
	}

	/**
	 * The answer for an order that has a shipment already.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	protected static function already_sent() {
		return WC_ESM_Shipment_Result::failure(
			__( 'This order has already been sent to the carrier.', 'wc-estonian-shipping-methods' ),
			'already_registered'
		);
	}

	/**
	 * Claim the sending of one order for this request.
	 *
	 * add_option() is an INSERT on a unique key, so of two requests only one
	 * gets it. A claim older than any send can take was left by a request
	 * that died half way, and is taken over.
	 *
	 * @param int $order_id Order id.
	 *
	 * @return bool
	 */
	protected static function claim( $order_id ) {
		$key = self::CLAIM . (int) $order_id;

		if ( add_option( $key, time(), '', 'no' ) ) {
			return true;
		}

		if ( (int) get_option( $key, 0 ) > time() - self::CLAIM_EXPIRES ) {
			return false;
		}

		delete_option( $key );

		return add_option( $key, time(), '', 'no' );
	}

	/**
	 * Give the claim back.
	 *
	 * @param int $order_id Order id.
	 *
	 * @return void
	 */
	protected static function release( $order_id ) {
		delete_option( self::CLAIM . (int) $order_id );
	}

	/**
	 * What to write on the order's timeline.
	 *
	 * @param WC_ESM_Shipment_Provider $provider Carrier.
	 * @param WC_ESM_Shipment_Result   $result   What it answered.
	 *
	 * @return string
	 */
	protected static function note( $provider, $result ) {
		if ( $result->is_failure() ) {
			return sprintf(
				/* translators: 1: carrier name, 2: what went wrong. */
				__( '%1$s: the shipment was not registered. %2$s', 'wc-estonian-shipping-methods' ),
				$provider->get_title(),
				$result->get_message()
			);
		}

		$barcodes = $result->get( 'barcodes', array() );

		if ( $barcodes ) {
			return sprintf(
				/* translators: 1: carrier name, 2: barcodes. */
				__( '%1$s: shipment registered. Barcode %2$s.', 'wc-estonian-shipping-methods' ),
				$provider->get_title(),
				implode( ', ', $barcodes )
			);
		}

		return sprintf(
			/* translators: %s: carrier name. */
			__( '%s: shipment registered.', 'wc-estonian-shipping-methods' ),
			$provider->get_title()
		);
	}
}
