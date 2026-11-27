<?php
/**
 * One set of meta keys for every carrier.
 *
 * @package Estonian_Shipping_Methods_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What a carrier left on an order.
 *
 * Four carriers answer four different ways - Smartposti gives barcodes, DPD
 * gives parcel numbers, Cleveron gives neither and only an order reference -
 * but a shop reads one thing: has this order been sent, and what can be
 * printed or tracked. So all four write the same two keys.
 *
 * The keys are written into live shops, so they do not change. Everything
 * reading them tolerates what an older version stored: a bare string where a
 * list is expected reads as a one-item list.
 */
class WC_ESM_Shipment {

	const BARCODES   = '_wc_esm_barcodes';
	const LABEL_REFS = '_wc_esm_label_refs';
	const ERROR      = '_wc_esm_error';

	/**
	 * When the label was last printed, as a Unix timestamp.
	 *
	 * Only the orders list reads it. The order's own WooCommerce status is
	 * left alone: printing a label is a step in packing, not a decision about
	 * the order.
	 */
	const LABEL_PRINTED = '_wc_esm_label_printed';

	/**
	 * The parcel barcodes on an order.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return array
	 */
	public static function barcodes( $order ) {
		return self::list_meta( $order, self::BARCODES );
	}

	/**
	 * The references a label can be fetched with.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return array
	 */
	public static function label_refs( $order ) {
		return self::list_meta( $order, self::LABEL_REFS );
	}

	/**
	 * Whether this order has been sent to its carrier.
	 *
	 * Either key is enough: Cleveron returns no barcode, and a carrier that
	 * returns no separate label reference still shipped the parcel.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return bool
	 */
	public static function is_registered( $order ) {
		return (bool) self::barcodes( $order ) || (bool) self::label_refs( $order );
	}

	/**
	 * The last failure, if the carrier refused.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return string
	 */
	public static function error( $order ) {
		return (string) $order->get_meta( self::ERROR );
	}

	/**
	 * Write what a carrier answered onto the order.
	 *
	 * A success clears any failure an earlier attempt left, so the order
	 * screen stops offering to send it again.
	 *
	 * @param WC_Order               $order  Order.
	 * @param WC_ESM_Shipment_Result $result What the carrier answered.
	 *
	 * @return void
	 */
	public static function record( $order, $result ) {
		if ( $result->is_failure() ) {
			self::record_error( $order, $result->get_message() );

			return;
		}

		self::write_list( $order, self::BARCODES, $result->get( 'barcodes', array() ) );
		self::write_list( $order, self::LABEL_REFS, $result->get( 'label_refs', array() ) );
		$order->delete_meta_data( self::ERROR );
		$order->save();
	}

	/**
	 * Forget a shipment the carrier has cancelled.
	 *
	 * Everything that would call the order sent goes - barcodes, label,
	 * delivery state and its next check - so the order reads as never sent
	 * and can be sent again.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return void
	 */
	public static function forget( $order ) {
		$keys = array(
			self::BARCODES,
			self::LABEL_REFS,
			self::LABEL_PRINTED,
			self::ERROR,
			WC_ESM_Delivery::STATE,
			WC_ESM_Delivery::SINCE,
			WC_ESM_Delivery::NEXT_CHECK,
			WC_ESM_Delivery::FINISHED,
		);

		foreach ( $keys as $key ) {
			$order->delete_meta_data( $key );
		}

		$order->save();
	}

	/**
	 * Add parcel numbers that arrived after the shipment was registered.
	 *
	 * DPD issues them only when the label is printed, so they reach the order
	 * then rather than with the shipment. record() would replace the label
	 * references along with them; this only adds, and only what is not
	 * already there, so printing twice changes nothing.
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $barcodes Parcel numbers.
	 *
	 * @return void
	 */
	public static function record_barcodes( $order, $barcodes ) {
		$known = self::barcodes( $order );
		$added = array_values( array_diff( self::as_list( $barcodes ), $known ) );

		if ( ! $added ) {
			return;
		}

		$order->update_meta_data( self::BARCODES, array_merge( $known, $added ) );
		$order->save();
	}

	/**
	 * Whether this order's label has been printed.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return bool
	 */
	public static function label_printed( $order ) {
		return '' !== (string) $order->get_meta( self::LABEL_PRINTED );
	}

	/**
	 * Note that this order's label has been printed.
	 *
	 * @param WC_Order $order Order.
	 * @param int|null $when  Timestamp, defaulting to now.
	 *
	 * @return void
	 */
	public static function record_label_printed( $order, $when = null ) {
		$order->update_meta_data( self::LABEL_PRINTED, (int) ( null === $when ? time() : $when ) );
		$order->save();
	}

	/**
	 * Write a failure where the order screen can show it.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $message What went wrong.
	 *
	 * @return void
	 */
	public static function record_error( $order, $message ) {
		$order->update_meta_data( self::ERROR, (string) $message );
		$order->save();
	}

	/**
	 * Forget a failure.
	 *
	 * @param WC_Order $order Order.
	 *
	 * @return void
	 */
	public static function clear_error( $order ) {
		$order->delete_meta_data( self::ERROR );
		$order->save();
	}

	/**
	 * One meta key as a list of non-empty strings.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Meta key.
	 *
	 * @return array
	 */
	protected static function list_meta( $order, $key ) {
		return self::as_list( $order->get_meta( $key ) );
	}

	/**
	 * Store a list, or nothing at all when it is empty.
	 *
	 * An empty list stored is still a key that exists, and the delivery
	 * poller finds its orders by the barcode key existing: Cleveron's orders,
	 * which never have a barcode, would be loaded on every run for nothing.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Meta key.
	 * @param mixed    $value List.
	 *
	 * @return void
	 */
	protected static function write_list( $order, $key, $value ) {
		$list = self::as_list( $value );

		if ( $list ) {
			$order->update_meta_data( $key, $list );
		} else {
			$order->delete_meta_data( $key );
		}
	}

	/**
	 * Whatever was stored, as a list of non-empty strings.
	 *
	 * A blank is not a barcode: a carrier that answered with an empty string
	 * must not leave an order looking registered.
	 *
	 * @param mixed $value Stored value.
	 *
	 * @return array
	 */
	protected static function as_list( $value ) {
		if ( '' === $value || null === $value ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( 'strval', (array) $value ),
				static function ( $entry ) {
					return '' !== $entry;
				}
			)
		);
	}
}
