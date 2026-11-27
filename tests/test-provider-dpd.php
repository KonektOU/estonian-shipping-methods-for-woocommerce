<?php
/**
 * DPD takes an order and gives back a label.
 *
 * @package Estonian_Shipping_Methods_For_WooCommerce
 */

require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-delivery.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-shipment-result.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-order-snapshot.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-dpd-token.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/abstracts/class-wc-esm-shipment-provider.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/abstracts/class-wc-esm-payload.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/payloads/class-wc-esm-payload-dpd.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/providers/class-wc-esm-provider-dpd.php';
require_once __DIR__ . '/class-wc-esm-fake-client.php';

/**
 * The provider with the network taken out. Everything above the call - the
 * token, the retry, the parsing - runs for real.
 */
class WC_ESM_Dpd_Test_Provider extends WC_ESM_Provider_Dpd {

	/**
	 * The stand-in for the network.
	 *
	 * @var WC_ESM_Fake_Client
	 */
	public $fake;

	/**
	 * Constructor.
	 *
	 * @param array $answers Answers to give.
	 */
	public function __construct( $answers = array() ) {
		$this->fake = new WC_ESM_Fake_Client( $answers );
	}

	/**
	 * The stand-in.
	 *
	 * @return WC_ESM_Carrier_Client
	 */
	protected function client() {
		return $this->fake;
	}
}

/**
 * Tests for WC_ESM_Provider_Dpd.
 */
class Test_Provider_Dpd extends WC_ESM_Test_Case {

	/**
	 * Stand a transient store up, since the token lives in one.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['wc_esm_transients'] = array();

		Brain\Monkey\Functions\when( 'get_transient' )->alias(
			static function ( $key ) {
				return isset( $GLOBALS['wc_esm_transients'][ $key ] ) ? $GLOBALS['wc_esm_transients'][ $key ] : false;
			}
		);
		Brain\Monkey\Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) {
				$GLOBALS['wc_esm_transients'][ $key ] = $value;
				return true;
			}
		);
		Brain\Monkey\Functions\when( 'delete_transient' )->alias(
			static function ( $key ) {
				unset( $GLOBALS['wc_esm_transients'][ $key ] );
				return true;
			}
		);
	}

	/**
	 * A provider that will answer with what the test prepared.
	 *
	 * @param array $answers Answers.
	 *
	 * @return WC_ESM_Dpd_Test_Provider
	 */
	protected function provider( $answers = array() ) {
		$provider = new WC_ESM_Dpd_Test_Provider( $answers );
		$provider->set_settings(
			array(
				'country'         => 'EE',
				'username'        => 'shop',
				'password'        => 'secret',
				'payer_code'      => '123456',
				'service_alias'   => 'DPD CLASSIC',
				'label_format'    => 'A6',
				'sender_name'     => 'Testpood',
				'sender_phone'    => '+3726001234',
				'sender_email'    => 'pood@example.com',
				'sender_street'   => 'Pikk',
				'sender_house'    => '12',
				'sender_postcode' => '10123',
				'sender_city'     => 'Tallinn',
				'sender_country'  => 'EE',
			)
		);

		return $provider;
	}

	/**
	 * A successful login answer.
	 *
	 * @param string $token Token.
	 *
	 * @return array
	 */
	protected function login( $token = 'tok-1' ) {
		return array( 200, array( 'token' => $token, 'secretId' => 's1', 'validUntil' => '2030-01-01T00:00:00' ) );
	}

	/**
	 * Identity and what it carries.
	 *
	 * @return void
	 */
	public function test_it_knows_what_it_is_and_what_it_carries() {
		$provider = new WC_ESM_Provider_Dpd();

		$this->assertSame( 'dpd', $provider->get_id() );
		$this->assertTrue( $provider->carries( 'dpd_shops_ee' ) );
		$this->assertTrue( $provider->carries( 'dpd_shops_lv' ) );
		$this->assertFalse( $provider->carries( 'omniva_post_offices_ee' ) );
	}

	/**
	 * DPD prints labels and tracks parcels, but takes no returns here.
	 *
	 * @return void
	 */
	public function test_it_declares_what_it_offers() {
		$provider = new WC_ESM_Provider_Dpd();

		$this->assertTrue( $provider->supports( 'labels' ) );
		$this->assertTrue( $provider->supports( 'tracking' ) );
		$this->assertFalse( $provider->supports( 'return' ) );
		$this->assertTrue( $provider->supports( 'cancel' ) );
		$this->assertFalse( $provider->supports( 'update' ) );
	}

	/**
	 * The first call logs in, and the token it got is used for the work.
	 *
	 * @return void
	 */
	public function test_the_first_call_logs_in_and_uses_the_token() {
		$provider = $this->provider(
			array(
				$this->login( 'tok-1' ),
				array( 201, array( array( 'id' => 'ship-1', 'parcelNumbers' => array( 'P1' ) ) ) ),
			)
		);

		$result = $provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'auth/tokens', $provider->fake->endpoint( 0 ) );
		$this->assertSame( 'shipments', $provider->fake->endpoint( 1 ) );
		$this->assertSame( 'tok-1', $provider->fake->token( 1 ) );
	}

	/**
	 * A remembered token means the next call does not log in again: twenty
	 * labels are twenty requests, not forty.
	 *
	 * @return void
	 */
	public function test_a_remembered_token_is_reused() {
		WC_ESM_Dpd_Token::remember( WC_ESM_Dpd_Token::cache_key( 'telli.dpd.ee', 'shop' ), 'tok-cached' );
		$provider = $this->provider( array( array( 201, array( array( 'id' => 'ship-1' ) ) ) ) );

		$provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) );

		$this->assertCount( 1, $provider->fake->calls );
		$this->assertSame( 'tok-cached', $provider->fake->token( 0 ) );
	}

	/**
	 * A token DPD has stopped accepting is thrown away, a new one fetched,
	 * and the work retried once - the shop never sees the expiry.
	 *
	 * @return void
	 */
	public function test_an_expired_token_is_replaced_and_the_work_retried() {
		WC_ESM_Dpd_Token::remember( WC_ESM_Dpd_Token::cache_key( 'telli.dpd.ee', 'shop' ), 'tok-dead' );
		$provider = $this->provider(
			array(
				array( 401, array() ),
				$this->login( 'tok-fresh' ),
				array( 201, array( array( 'id' => 'ship-1' ) ) ),
			)
		);

		$result = $provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'tok-dead', $provider->fake->token( 0 ) );
		$this->assertSame( 'auth/tokens', $provider->fake->endpoint( 1 ) );
		$this->assertSame( 'tok-fresh', $provider->fake->token( 2 ) );
	}

	/**
	 * The retry happens once. A second 401 is a credentials problem, not an
	 * expiry, and retrying forever would hammer DPD with a bad password.
	 *
	 * @return void
	 */
	public function test_the_retry_happens_only_once() {
		$provider = $this->provider(
			array(
				$this->login( 'tok-1' ),
				array( 401, array() ),
				$this->login( 'tok-2' ),
				array( 401, array() ),
			)
		);

		$result = $provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) );

		$this->assertTrue( $result->is_failure() );
		$this->assertCount( 4, $provider->fake->calls );
	}

	/**
	 * A login DPD refuses is a failure the shop can act on, and no shipment
	 * request is made on top of it.
	 *
	 * @return void
	 */
	public function test_a_refused_login_stops_there() {
		$provider = $this->provider( array( array( 401, array() ) ) );

		$result = $provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) );

		$this->assertTrue( $result->is_failure() );
		$this->assertCount( 1, $provider->fake->calls );
	}

	/**
	 * A registered shipment gives back the id DPD files it under and the
	 * parcel numbers the customer can follow.
	 *
	 * @return void
	 */
	public function test_a_registered_shipment_gives_back_its_numbers() {
		$provider = $this->provider(
			array(
				$this->login(),
				array(
					201,
					array(
						array(
							'id'            => 'ship-1',
							'parcelNumbers' => array( 'P1', 'P2' ),
						),
					),
				),
			)
		);

		$result = $provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) );

		$this->assertSame( array( 'P1', 'P2' ), $result->get( 'barcodes' ) );
		$this->assertSame( array( 'ship-1' ), $result->get( 'label_refs' ) );
	}

	/**
	 * Labels are asked for by shipment id, as a PDF, on the paper the shop
	 * chose.
	 *
	 * @return void
	 */
	public function test_labels_are_asked_for_as_a_pdf() {
		$provider = $this->provider(
			array(
				$this->login(),
				array( 200, array( 'pages' => array( array( 'binaryData' => 'data:application/pdf;base64,' . base64_encode( '%PDF-label' ) ) ) ) ),
			)
		);

		$result = $provider->fetch_labels( array( 'ship-1' ) );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( array( '%PDF-label' ), $result->get( 'pdfs' ) );
		$this->assertSame( 'shipments/labels', $provider->fake->endpoint( 1 ) );
		$this->assertSame( array( 'ship-1' ), $provider->fake->body( 1 )['shipmentIds'] );
		$this->assertSame( 'A6', $provider->fake->body( 1 )['paperSize'] );
	}

	/**
	 * A customer can follow the parcel by its number.
	 *
	 * @return void
	 */
	public function test_a_customer_can_follow_the_parcel() {
		$this->assertStringContainsString( 'P1', ( new WC_ESM_Provider_Dpd() )->get_tracking_url( 'P1' ) );
		$this->assertSame( '', ( new WC_ESM_Provider_Dpd() )->get_tracking_url( '' ) );
	}

	/**
	 * The shop's country decides which DPD it talks to: the Baltic
	 * countries are three separate portals, not one.
	 *
	 * @return void
	 */
	public function test_the_country_decides_which_dpd_answers() {
		$this->assertSame( 'telli.dpd.ee', WC_ESM_Provider_Dpd::host_for( 'EE' ) );
		$this->assertSame( 'eserviss.dpd.lv', WC_ESM_Provider_Dpd::host_for( 'LV' ) );
		$this->assertSame( 'esiunta.dpd.lt', WC_ESM_Provider_Dpd::host_for( 'LT' ) );
		$this->assertSame( 'telli.dpd.ee', WC_ESM_Provider_Dpd::host_for( 'XX' ) );
	}

	/**
	 * A shipment is posted as a list. DPD's endpoint takes an array of them
	 * and refuses a bare object, however many there are.
	 *
	 * @return void
	 */
	public function test_a_shipment_is_posted_as_a_list() {
		$provider = $this->provider( array( $this->login(), array( 201, array( array( 'id' => 'ship-1' ) ) ) ) );
		$provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) );

		$body = $provider->fake->body( 1 );

		$this->assertArrayHasKey( 0, $body );
		$this->assertSame( '123456', $body[0]['payerCode'] );
	}

	/**
	 * The contract's credentials go as HTTP basic authentication, and the
	 * body names the token and how long it should live. Sending the username
	 * and password in the body is refused.
	 *
	 * @return void
	 */
	public function test_logging_in_uses_basic_authentication() {
		$provider = $this->provider( array( $this->login(), array( 201, array( array( 'id' => 'ship-1' ) ) ) ) );
		$provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) );

		$login = $provider->fake->calls[0];

		$this->assertSame( 'auth/tokens', $login['endpoint'] );
		$this->assertSame( 'Basic ' . base64_encode( 'shop:secret' ), $login['headers']['Authorization'] );
		$this->assertArrayHasKey( 'name', $login['body'] );
		$this->assertArrayHasKey( 'ttl', $login['body'] );
		$this->assertArrayNotHasKey( 'password', $login['body'] );
	}

	/**
	 * A validation refusal says which field DPD disliked. It answers in the
	 * shape RFC 7807 describes - a title and a detail keyed by field - and
	 * not with the message field its other errors use.
	 *
	 * @return void
	 */
	public function test_a_validation_refusal_names_the_field() {
		$provider = $this->provider(
			array(
				$this->login(),
				array(
					422,
					array(
						'title'  => 'The service.service alias field is required.',
						'detail' => array( '0.service.serviceAlias' => 'The service.service alias field is required.' ),
					),
				),
			)
		);

		$message = $provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) )->get_message();

		$this->assertStringContainsString( 'service.serviceAlias', $message );
	}

	/**
	 * The plainer errors still read, so nothing is lost by handling both.
	 *
	 * @return void
	 */
	public function test_a_plain_refusal_still_reads() {
		$provider = $this->provider(
			array(
				$this->login(),
				array( 400, array( 'message' => 'payer code unknown' ) ),
			)
		);

		$this->assertStringContainsString(
			'payer code unknown',
			$provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) )->get_message()
		);
	}

	/**
	 * A shipment with no parcel numbers yet is still registered. DPD issues
	 * them when the label is printed, not when the shipment is created, and
	 * the shipment id is what everything afterwards is keyed on.
	 *
	 * @return void
	 */
	public function test_a_shipment_with_no_parcel_numbers_is_still_registered() {
		$provider = $this->provider(
			array(
				$this->login(),
				array( 201, array( array( 'id' => 'ship-1', 'parcelNumbers' => array() ) ) ),
			)
		);

		$result = $provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( array( 'ship-1' ), $result->get( 'label_refs' ) );
		$this->assertSame( array(), $result->get( 'barcodes' ) );
	}

	/**
	 * The documents arrive as data URIs, and the bytes are what a merger
	 * wants - decoding the prefix along with them produces a file no reader
	 * will open.
	 *
	 * @return void
	 */
	public function test_a_data_uri_is_unwrapped_before_decoding() {
		$provider = $this->provider(
			array(
				$this->login(),
				array( 200, array( 'pages' => array( array( 'binaryData' => 'data:application/pdf;base64,' . base64_encode( '%PDF-real' ) ) ) ) ),
			)
		);

		$this->assertSame( array( '%PDF-real' ), $provider->fetch_labels( array( 'ship-1' ) )->get( 'pdfs' ) );
	}

	/**
	 * Bare base64, which the documentation describes, still reads.
	 *
	 * @return void
	 */
	public function test_bare_base64_still_reads() {
		$provider = $this->provider(
			array(
				$this->login(),
				array( 200, array( 'labels' => array( array( 'binaryData' => base64_encode( '%PDF-bare' ) ) ) ) ),
			)
		);

		$this->assertSame( array( '%PDF-bare' ), $provider->fetch_labels( array( 'ship-1' ) )->get( 'pdfs' ) );
	}

	/**
	 * An answer carrying no document at all is a failure. Calling it a
	 * success would have the bulk printer hand back an empty file and say
	 * nothing was wrong.
	 *
	 * @return void
	 */
	public function test_an_answer_with_no_document_is_a_failure() {
		$provider = $this->provider(
			array(
				$this->login(),
				array( 200, array( 'shipmentIds' => array( 'ship-1' ), 'pages' => array() ) ),
			)
		);

		$this->assertTrue( $provider->fetch_labels( array( 'ship-1' ) )->is_failure() );
	}

	/**
	 * Each shipment is printed with its own request. DPD answers a request
	 * for several in an order of its own, and a shipment of several parcels
	 * has several numbers, so only a request for one says for certain which
	 * numbers are whose.
	 *
	 * @return void
	 */
	public function test_each_shipment_is_printed_on_its_own() {
		$pdf      = array( 'pages' => array( array( 'binaryData' => base64_encode( '%PDF-x' ) ) ) );
		$provider = $this->provider( array( $this->login(), array( 200, $pdf ), array( 200, $pdf ) ) );

		$provider->fetch_labels( array( 'ship-A', 'ship-B' ) );

		$this->assertCount( 3, $provider->fake->calls );
		$this->assertSame( array( 'ship-A' ), $provider->fake->body( 1 )['shipmentIds'] );
		$this->assertSame( array( 'ship-B' ), $provider->fake->body( 2 )['shipmentIds'] );
	}

	/**
	 * The parcel numbers DPD issues while printing come back keyed by the
	 * shipment they belong to, every parcel of a multi-parcel shipment
	 * included.
	 *
	 * @return void
	 */
	public function test_parcel_numbers_come_back_by_shipment() {
		$provider = $this->provider(
			array(
				$this->login(),
				array( 200, array( 'parcelNumbers' => array( '05605586869414', '05605586869415' ), 'pages' => array( array( 'binaryData' => base64_encode( '%PDF-A' ) ) ) ) ),
				array( 200, array( 'parcelNumbers' => array( '05605586869416' ), 'pages' => array( array( 'binaryData' => base64_encode( '%PDF-B' ) ) ) ) ),
			)
		);

		$result = $provider->fetch_labels( array( 'ship-A', 'ship-B' ) );

		$this->assertSame(
			array(
				'ship-A' => array( '05605586869414', '05605586869415' ),
				'ship-B' => array( '05605586869416' ),
			),
			$result->get( 'barcodes_by_ref' )
		);
		$this->assertSame( array( '%PDF-A', '%PDF-B' ), $result->get( 'pdfs' ) );
	}

	/**
	 * One shipment failing fails the print rather than handing back a batch
	 * that is quietly missing a label.
	 *
	 * @return void
	 */
	public function test_one_failed_shipment_fails_the_print() {
		$pdf      = array( 'pages' => array( array( 'binaryData' => base64_encode( '%PDF-x' ) ) ) );
		$provider = $this->provider( array( $this->login(), array( 200, $pdf ), array( 500, array( 'message' => 'boom' ) ) ) );

		$this->assertTrue( $provider->fetch_labels( array( 'ship-A', 'ship-B' ) )->is_failure() );
	}

	/**
	 * DPD's eight status sentences become the five delivery states.
	 *
	 * @return void
	 */
	public function test_status_sentences_become_states() {
		$cases = array(
			'En route'                                 => WC_ESM_Delivery::IN_TRANSIT,
			'Delivered to Pickup Point'                => WC_ESM_Delivery::AWAITING_COLLECTION,
			'Picked up by Consignee from Pickup point' => WC_ESM_Delivery::DELIVERED,
			'Delivered to Consignee'                   => WC_ESM_Delivery::DELIVERED,
			'Returning to Sender'                      => WC_ESM_Delivery::RETURNING,
			'Returned to Sender'                       => WC_ESM_Delivery::RETURNED,
			'Something new'                            => '',
		);

		foreach ( $cases as $sentence => $state ) {
			$answer = array( array( 'parcelNumber' => 'P1', 'details' => array( array( 'status' => $sentence ) ) ) );

			$this->assertSame( $state, WC_ESM_Provider_Dpd::status_to_state( $answer ), $sentence );
		}
	}

	/**
	 * Each parcel is asked about by number, in English, latest status only.
	 *
	 * @return void
	 */
	public function test_each_parcel_is_asked_about_by_number() {
		$provider = $this->provider(
			array(
				$this->login(),
				array( 200, array( array( 'parcelNumber' => '05605586869416', 'details' => array( array( 'status' => 'En route' ) ) ) ) ),
				array( 200, array( array( 'parcelNumber' => '05605586869417', 'details' => array() ) ) ),
			)
		);

		$result = $provider->track_parcels( array( '05605586869416', '05605586869417' ) );

		$this->assertSame( array( '05605586869416' => WC_ESM_Delivery::IN_TRANSIT ), $result->get( 'states' ) );
		$this->assertStringStartsWith( 'status/tracking?pknr=05605586869416', $provider->fake->endpoint( 1 ) );
		$this->assertStringContainsString( 'lang=en', $provider->fake->endpoint( 1 ) );
		$this->assertStringContainsString( 'show_all=0', $provider->fake->endpoint( 1 ) );
		$this->assertSame( 'GET', $provider->fake->calls[1]['method'] );
	}

	/**
	 * When DPD is down, the rest of the batch is not asked: it would fail the
	 * same way.
	 *
	 * @return void
	 */
	public function test_dpd_being_down_stops_the_batch() {
		$provider = $this->provider( array( $this->login(), array( 503, '' ) ) );

		$this->assertTrue( $provider->track_parcels( array( 'P1', 'P2', 'P3' ) )->is_failure() );
		$this->assertCount( 2, $provider->fake->calls );
	}

	/**
	 * DPD failing to log anyone in is reported as DPD failing, not as a
	 * refused password the shopkeeper would go and check for nothing.
	 *
	 * @return void
	 */
	public function test_dpd_down_at_login_is_not_a_password_problem() {
		$provider = $this->provider( array( array( 503, array() ) ) );

		$result = $provider->register( WC_ESM_Order_Snapshot::make( $this->snapshot() ) );

		$this->assertTrue( $result->is_failure() );
		$this->assertStringContainsString( '503', $result->get_message() );
		$this->assertStringNotContainsString( '401', $result->get_message() );
	}

	/**
	 * A shipment is cancelled by the id DPD gave it, all in one request.
	 *
	 * @return void
	 */
	public function test_a_shipment_is_cancelled_by_its_id() {
		$provider = $this->provider( array( $this->login(), array( 200, array() ) ) );

		$result = $provider->cancel( array( 'ship-1', 'ship-2' ) );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 'DELETE', $provider->fake->calls[1]['method'] );
		$this->assertSame( 'shipments', $provider->fake->endpoint( 1 ) );
		$this->assertSame( array( 'ids' => 'ship-1,ship-2' ), $provider->fake->body( 1 ) );
	}

	/**
	 * A cancel DPD refuses carries DPD's own words.
	 *
	 * @return void
	 */
	public function test_a_refused_cancel_carries_dpds_own_words() {
		$provider = $this->provider( array( $this->login(), array( 400, array( 'message' => 'Shipment already picked up' ) ) ) );

		$result = $provider->cancel( array( 'ship-1' ) );

		$this->assertTrue( $result->is_failure() );
		$this->assertStringContainsString( 'Shipment already picked up', $result->get_message() );
	}
}
