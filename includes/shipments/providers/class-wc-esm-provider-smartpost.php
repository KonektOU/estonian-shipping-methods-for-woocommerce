<?php
/**
 * Smartposti takes an order and gives back a barcode.
 *
 * @package Estonian_Shipping_Methods_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Smartposti, over Posti's business client API.
 *
 * The carrier renamed itself from Smartpost to Smartposti, and the name on
 * the screen followed. The id did not: it is written into every shipping zone
 * row and every order ever placed, and renaming it would strand all of them.
 */
class WC_ESM_Provider_Smartpost extends WC_ESM_Shipment_Provider {

	/**
	 * Where the API lives.
	 *
	 * @var string
	 */
	const API_URL = 'https://gateway.posti.fi/smartpost/api/ext/v1/';

	/**
	 * Where a customer follows a parcel.
	 *
	 * @var string
	 */
	const TRACKING_URL = 'https://itella.ee/eraklient/saadetise-jalgimine/?trackingCode=%s';

	/**
	 * How many barcodes one label request may carry.
	 *
	 * @var int
	 */
	const LABELS_PER_REQUEST = 100;

	/**
	 * Verified against the live API, so that none of it has to be guessed
	 * at again: the format of a response follows the Content-Type header and
	 * not Accept; a parcel machine's place_id travels as a string with its
	 * leading zeros, because the same id as a number is an unknown
	 * destination; and there is no endpoint of any kind for cancelling or
	 * deleting an order once it is registered.
	 */

	/**
	 * Declared features.
	 *
	 * @var array
	 */
	protected $features = array( 'labels', 'tracking', 'delivery', 'cod', 'cod_report' );

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'smartpost';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'Smartposti', 'wc-estonian-shipping-methods' );
	}

	/**
	 * Which of the plugin's methods this carries.
	 *
	 * @param string $method_id Shipping method id.
	 *
	 * @return bool
	 */
	public function carries( $method_id ) {
		return in_array(
			$method_id,
			array(
				'smartpost_estonia',
				'smartpost_finland',
				'smartpost_latvia',
				'smartpost_lithuania',
				'smartpost_courier',
			),
			true
		);
	}

	/**
	 * Settings fields.
	 *
	 * @return array
	 */
	public function get_settings_fields() {
		return array(
			'api_key'              => array(
				'title'       => __( 'API key', 'wc-estonian-shipping-methods' ),
				'type'        => 'password',
				'default'     => '',
				'description' => __( 'The business client key Smartposti issued. Every request carries it.', 'wc-estonian-shipping-methods' ),
				'desc_tip'    => true,
			),
			'label_format'         => array(
				'group'       => 'shipments',
				'title'   => __( 'Label format', 'wc-estonian-shipping-methods' ),
				'type'    => 'select',
				// The published documentation lists these as 4/4, 4/8, 5, 6 and
				// 7. The live API rejects every one of those with "Invalid
				// label format" and accepts only the names below, which is
				// what the carrier's own older plugin always sent. Checked
				// against gateway.posti.fi, so do not "correct" these back to
				// what the PDF says.
				'default' => 'A4-4',
				'options' => array(
					'A4-4' => __( 'A4, four to a page', 'wc-estonian-shipping-methods' ),
					'A4-8' => __( 'A4, eight to a page', 'wc-estonian-shipping-methods' ),
					'A5'   => 'A5',
					'A6'   => 'A6',
					'A7'   => 'A7',
				),
			),
			'package_size'         => array(
				'group'       => 'shipments',
				'title'       => __( 'Package size', 'wc-estonian-shipping-methods' ),
				'type'        => 'select',
				'default'     => '',
				'description' => __( 'Sent with the sender address, which Smartposti wants together with a size or not at all. Leave unset to send neither.', 'wc-estonian-shipping-methods' ),
				'desc_tip'    => true,
				'options'     => array(
					''   => __( 'Do not send one', 'wc-estonian-shipping-methods' ),
					'XS' => 'XS',
					'S'  => 'S',
					'M'  => 'M',
					'L'  => 'L',
					'XL' => 'XL',
				),
			),
			'customer_return_days' => array(
				'group'       => 'shipments',
				'title'       => __( 'Days a customer has to return a parcel', 'wc-estonian-shipping-methods' ),
				'type'        => 'text',
				'default'     => '',
				'description' => __( 'Leave empty for the carrier default.', 'wc-estonian-shipping-methods' ),
				'desc_tip'    => true,
			),
		);
	}

	/**
	 * Send an order to Smartposti.
	 *
	 * @param array $snapshot Order snapshot.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	public function register( $snapshot ) {
		$response = $this->client()->post( 'orders', WC_ESM_Payload_Smartpost::build( $snapshot, $this->get_settings() ) );

		if ( ! $response->ok() ) {
			return $this->refusal( $response );
		}

		$body = $response->json();

		if ( empty( $body['orders']['item'][0]['barcode'] ) ) {
			// A parcel with no barcode can be neither printed nor tracked, so
			// calling this sent would strand the order: the shop would think
			// it had gone and the button to send it would be gone too.
			return WC_ESM_Shipment_Result::failure(
				__( 'Smartposti accepted the parcel but returned no barcode for it.', 'wc-estonian-shipping-methods' )
			);
		}

		$barcode = (string) $body['orders']['item'][0]['barcode'];

		return WC_ESM_Shipment_Result::success(
			array(
				'barcodes'   => array( $barcode ),
				'label_refs' => array( $barcode ),
			)
		);
	}

	/**
	 * Fetch labels for parcels already registered.
	 *
	 * @param array $refs Barcodes.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	public function fetch_labels( $refs ) {
		$refs = array_values( array_filter( (array) $refs ) );

		if ( ! $refs ) {
			return WC_ESM_Shipment_Result::failure( __( 'There is nothing to print.', 'wc-estonian-shipping-methods' ) );
		}

		$pdfs = array();

		// Smartposti takes a hundred barcodes per request, so a bulk print of
		// more is asked for in batches. Printing the first hundred and
		// stopping would be worse than failing: the shopkeeper would post
		// what came out and never notice the rest.
		foreach ( array_chunk( $refs, self::LABELS_PER_REQUEST ) as $batch ) {
			$response = $this->client()->get(
				sprintf(
					'labels?format=%s&barcode=%s',
					rawurlencode( $this->get_setting( 'label_format', 'A4-4' ) ),
					implode( '&barcode=', array_map( 'rawurlencode', $batch ) )
				)
			);

			if ( ! $response->ok() ) {
				return $this->refusal( $response );
			}

			$pdfs[] = $response->raw();
		}

		return WC_ESM_Shipment_Result::success( array( 'pdfs' => $pdfs ) );
	}

	/**
	 * Where these parcels are.
	 *
	 * Smartposti answers with a timestamp per stage rather than a status, and
	 * takes any number of barcodes in one request, so a batch costs one call
	 * per hundred parcels. The furthest stage reached is the state. Leaving
	 * the destination locker reads the same whether the customer took the
	 * parcel or a courier did, to send it back, so a delivery is tentative.
	 *
	 * @param array $barcodes Barcodes.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	public function track_parcels( $barcodes ) {
		$barcodes  = array_values( array_unique( array_filter( array_map( 'strval', (array) $barcodes ) ) ) );
		$states    = array();
		$tentative = array();

		foreach ( array_chunk( $barcodes, self::LABELS_PER_REQUEST ) as $batch ) {
			if ( ! $batch ) {
				continue;
			}

			$response = $this->client()->get( 'tracking?barcode=' . implode( '&barcode=', array_map( 'rawurlencode', $batch ) ) );

			if ( ! $response->ok() ) {
				return $this->refusal( $response );
			}

			foreach ( self::tracking_items( $response->json() ) as $item ) {
				$barcode = isset( $item['barcode'] ) ? (string) $item['barcode'] : '';
				$state   = self::stage_to_state( $item );

				if ( '' === $barcode || '' === $state ) {
					continue;
				}

				$states[ $barcode ] = $state;

				if ( WC_ESM_Delivery::DELIVERED === $state ) {
					$tentative[] = $barcode;
				}
			}
		}

		return WC_ESM_Shipment_Result::success(
			array(
				'states'    => $states,
				'tentative' => $tentative,
			)
		);
	}

	/**
	 * The items in a tracking answer, however they were wrapped.
	 *
	 * Smartposti answers {"orders": {"item": [...]}} - seen live; the
	 * documentation only names the fields item/barcode and so on. A bare
	 * list, a list under "item", or one parcel's object on its own are
	 * accepted as well.
	 *
	 * @param mixed $json Decoded answer.
	 *
	 * @return array
	 */
	public static function tracking_items( $json ) {
		if ( ! is_array( $json ) ) {
			return array();
		}

		if ( isset( $json['orders'] ) && is_array( $json['orders'] ) ) {
			$json = $json['orders'];
		}

		foreach ( array( 'item', 'items' ) as $key ) {
			if ( isset( $json[ $key ] ) && is_array( $json[ $key ] ) ) {
				$json = $json[ $key ];
				break;
			}
		}

		if ( isset( $json['barcode'] ) ) {
			return array( $json );
		}

		return array_values( array_filter( $json, 'is_array' ) );
	}

	/**
	 * The furthest stage a parcel's timestamps show, as a delivery state.
	 *
	 * @param array $item One parcel's timestamps.
	 *
	 * @return string '' while nothing has happened to it.
	 */
	public static function stage_to_state( $item ) {
		$reached = static function ( $key ) use ( $item ) {
			return ! empty( $item[ $key ] );
		};

		foreach ( array( 'returnin', 'returnout', 'returntermin', 'returntermout' ) as $key ) {
			if ( $reached( $key ) ) {
				return WC_ESM_Delivery::RETURNING;
			}
		}

		if ( $reached( 'destinationout' ) ) {
			return WC_ESM_Delivery::DELIVERED;
		}

		if ( $reached( 'destinationin' ) ) {
			return WC_ESM_Delivery::AWAITING_COLLECTION;
		}

		foreach ( array( 'termout', 'termin', 'sourceout', 'sourcein' ) as $key ) {
			if ( $reached( $key ) ) {
				return WC_ESM_Delivery::IN_TRANSIT;
			}
		}

		return '';
	}

	/**
	 * What Smartposti says it collected in cash on delivery.
	 *
	 * @param string $from Start date, Y-m-d.
	 * @param string $to   End date, Y-m-d.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	public function fetch_cod_report( $from, $to ) {
		$response = $this->client()->get(
			sprintf(
				'cod-payments?bank_transaction_date=%s&get_one_day=%d',
				rawurlencode( $from ),
				$from === $to ? 1 : 0
			)
		);

		if ( ! $response->ok() ) {
			return $this->refusal( $response );
		}

		return WC_ESM_Shipment_Result::success( $response->json() );
	}

	/**
	 * Smartposti's self-service, where a shipment is cancelled: its API
	 * has no way to.
	 *
	 * @return string
	 */
	public function get_self_service_url() {
		return 'https://my.smartposti.ee/';
	}

	/**
	 * Where a customer follows a parcel.
	 *
	 * @param string $barcode Barcode.
	 *
	 * @return string
	 */
	public function get_tracking_url( $barcode ) {
		$barcode = (string) $barcode;

		return '' === $barcode ? '' : sprintf( self::TRACKING_URL, rawurlencode( $barcode ) );
	}

	/**
	 * Smartposti's API, with the shop's key on it.
	 *
	 * @return WC_ESM_Carrier_Client
	 */
	protected function client() {
		return new WC_ESM_Carrier_Client(
			self::API_URL,
			array( 'Authorization' => $this->get_setting( 'api_key' ) )
		);
	}
}
