<?php
/**
 * Sending an order to its carrier, once.
 *
 * @package Estonian_Shipping_Methods_For_WooCommerce
 */

require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-shipment-result.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-shipment.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-order-snapshot.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/abstracts/class-wc-esm-shipment-provider.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-shipment-registration.php';
require_once __DIR__ . '/test-shipment.php';

/**
 * A carrier that answers however the test says, and counts the asking.
 */
class WC_ESM_Answering_Provider extends WC_ESM_Shipment_Provider {

	/**
	 * What register() will answer.
	 *
	 * @var WC_ESM_Shipment_Result|null
	 */
	public $answer = null;

	/**
	 * How many times it was asked.
	 *
	 * @var int
	 */
	public $asked = 0;

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'answering';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function get_title() {
		return 'Answering Carrier';
	}

	/**
	 * Answer as instructed.
	 *
	 * @param array $snapshot Snapshot.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	public function register( $snapshot ) {
		$this->asked++;

		return $this->answer ? $this->answer : WC_ESM_Shipment_Result::success( array( 'barcodes' => array( 'B1' ) ) );
	}

	/**
	 * What cancel() will answer.
	 *
	 * @var WC_ESM_Shipment_Result|null
	 */
	public $cancel_answer = null;

	/**
	 * Barcodes it was asked to cancel.
	 *
	 * @var array
	 */
	public $cancelled = array();

	/**
	 * Cancel as instructed.
	 *
	 * @param array $barcodes Barcodes.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	public function update( $snapshot, $barcodes ) {
		$this->updated = $barcodes;

		return $this->update_answer ? $this->update_answer : WC_ESM_Shipment_Result::success();
	}

	/**
	 * What update() will answer.
	 *
	 * @var WC_ESM_Shipment_Result|null
	 */
	public $update_answer = null;

	/**
	 * Barcodes it was asked to update.
	 *
	 * @var array
	 */
	public $updated = array();

	/**
	 * Cancel as instructed.
	 *
	 * @param array $barcodes Barcodes.
	 *
	 * @return WC_ESM_Shipment_Result
	 */
	public function cancel( $barcodes ) {
		$this->cancelled = $barcodes;

		return $this->cancel_answer ? $this->cancel_answer : WC_ESM_Shipment_Result::success();
	}
}

/**
 * An order that also records its notes.
 */
class WC_ESM_Noting_Order extends WC_ESM_Fake_Order {

	/**
	 * Notes added.
	 *
	 * @var array
	 */
	public $notes = array();

	/**
	 * Order id.
	 *
	 * @var int
	 */
	public $id = 7;

	/**
	 * Order id.
	 *
	 * @return int
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Record a note.
	 *
	 * @param string $note Note.
	 *
	 * @return void
	 */
	public function add_order_note( $note ) {
		$this->notes[] = $note;
	}
}

/**
 * Tests for WC_ESM_Shipment_Registration.
 */
class Test_Shipment_Registration extends WC_ESM_Test_Case {

	/**
	 * Options in memory, with add_option() refusing a key that exists the
	 * way the database's unique key does.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['wc_esm_options'] = array();

		Brain\Monkey\Functions\when( 'add_option' )->alias(
			static function ( $key, $value ) {
				if ( array_key_exists( $key, $GLOBALS['wc_esm_options'] ) ) {
					return false;
				}

				$GLOBALS['wc_esm_options'][ $key ] = $value;

				return true;
			}
		);

		Brain\Monkey\Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				return array_key_exists( $key, $GLOBALS['wc_esm_options'] ) ? $GLOBALS['wc_esm_options'][ $key ] : $default;
			}
		);

		Brain\Monkey\Functions\when( 'delete_option' )->alias(
			static function ( $key ) {
				unset( $GLOBALS['wc_esm_options'][ $key ] );

				return true;
			}
		);
	}

	/**
	 * An order that has not been sent.
	 *
	 * @return WC_ESM_Noting_Order
	 */
	protected function order() {
		return new WC_ESM_Noting_Order();
	}

	/**
	 * A carrier that accepted the parcel leaves the order registered.
	 *
	 * @return void
	 */
	public function test_an_accepted_parcel_leaves_the_order_registered() {
		$order    = $this->order();
		$provider = new WC_ESM_Answering_Provider();

		$result = WC_ESM_Shipment_Registration::send( $order, WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$this->assertTrue( $result->is_success() );
		$this->assertTrue( WC_ESM_Shipment::is_registered( $order ) );
		$this->assertSame( 1, $provider->asked );
	}

	/**
	 * An order that already has a shipment is not sent again. This is the
	 * guard that stops a browser's back button, a double click or a repeated
	 * job from booking and billing a second real parcel.
	 *
	 * @return void
	 */
	public function test_an_order_already_sent_is_not_sent_again() {
		$order    = $this->order();
		$provider = new WC_ESM_Answering_Provider();
		WC_ESM_Shipment_Registration::send( $order, WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$result = WC_ESM_Shipment_Registration::send( $order, WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$this->assertTrue( $result->is_failure() );
		$this->assertSame( 'already_registered', $result->get_code() );
		$this->assertSame( 1, $provider->asked );
	}

	/**
	 * A refusal is written where the shop can see it, and the order stays
	 * unsent so it can be tried again.
	 *
	 * @return void
	 */
	public function test_a_refusal_is_recorded_and_the_order_stays_unsent() {
		$order            = $this->order();
		$provider         = new WC_ESM_Answering_Provider();
		$provider->answer = WC_ESM_Shipment_Result::failure( 'Omniva was down.' );

		$result = WC_ESM_Shipment_Registration::send( $order, WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$this->assertTrue( $result->is_failure() );
		$this->assertFalse( WC_ESM_Shipment::is_registered( $order ) );
		$this->assertSame( 'Omniva was down.', WC_ESM_Shipment::error( $order ) );
	}

	/**
	 * Success and failure both leave a note on the order: the shop's record
	 * of what happened is the order timeline, not a log file.
	 *
	 * @return void
	 */
	public function test_both_outcomes_leave_a_note() {
		$order = $this->order();
		WC_ESM_Shipment_Registration::send( $order, WC_ESM_Order_Snapshot::make( $this->snapshot() ), new WC_ESM_Answering_Provider() );

		$this->assertCount( 1, $order->notes );

		$failing         = $this->order();
		$provider        = new WC_ESM_Answering_Provider();
		$provider->answer = WC_ESM_Shipment_Result::failure( 'Omniva was down.' );
		WC_ESM_Shipment_Registration::send( $failing, WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$this->assertCount( 1, $failing->notes );
		$this->assertStringContainsString( 'Omniva was down.', $failing->notes[0] );
	}

	/**
	 * A carrier that throws is a failed registration, not a white screen in
	 * the middle of somebody's order status change.
	 *
	 * @return void
	 */
	public function test_a_carrier_that_throws_is_caught() {
		$order    = $this->order();
		$provider = new class() extends WC_ESM_Answering_Provider {
			/**
			 * Throw rather than answer.
			 *
			 * @param array $snapshot Snapshot.
			 *
			 * @return WC_ESM_Shipment_Result
			 */
			public function register( $snapshot ) {
				throw new \RuntimeException( 'the library exploded' );
			}
		};

		$result = WC_ESM_Shipment_Registration::send( $order, WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$this->assertTrue( $result->is_failure() );
		$this->assertStringContainsString( 'the library exploded', WC_ESM_Shipment::error( $order ) );
	}

	/**
	 * A status the carrier was not configured for sends nothing.
	 *
	 * @return void
	 */
	public function test_a_status_the_carrier_did_not_ask_for_sends_nothing() {
		$this->assertFalse( WC_ESM_Shipment_Registration::status_matches( 'completed', 'processing' ) );
		$this->assertTrue( WC_ESM_Shipment_Registration::status_matches( 'completed', 'completed' ) );
	}

	/**
	 * A carrier with no chosen status never sends automatically, whatever
	 * the order does. That default is what keeps an unconfigured shop from
	 * sending real parcels.
	 *
	 * @return void
	 */
	public function test_no_chosen_status_never_sends() {
		$this->assertFalse( WC_ESM_Shipment_Registration::status_matches( '', 'completed' ) );
		$this->assertFalse( WC_ESM_Shipment_Registration::status_matches( '', '' ) );
	}

	/**
	 * The wc- prefix WooCommerce uses internally is not part of the setting,
	 * and a status arriving with one still matches.
	 *
	 * @return void
	 */
	public function test_the_wc_prefix_does_not_break_the_match() {
		$this->assertTrue( WC_ESM_Shipment_Registration::status_matches( 'completed', 'wc-completed' ) );
	}

	/**
	 * While another request holds the order, this one asks the carrier
	 * nothing: the two would book two parcels.
	 *
	 * @return void
	 */
	public function test_an_order_being_sent_elsewhere_is_not_sent_again() {
		$GLOBALS['wc_esm_options']['wc_esm_sending_7'] = time();
		$provider = new WC_ESM_Answering_Provider();

		$result = WC_ESM_Shipment_Registration::send( $this->order(), WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$this->assertSame( 'being_sent', $result->get_code() );
		$this->assertSame( 0, $provider->asked );
	}

	/**
	 * A claim left by a request that died is taken over, or the order could
	 * never be sent again.
	 *
	 * @return void
	 */
	public function test_a_claim_left_by_a_dead_request_is_taken_over() {
		$GLOBALS['wc_esm_options']['wc_esm_sending_7'] = time() - WC_ESM_Shipment_Registration::CLAIM_EXPIRES - 1;
		$provider = new WC_ESM_Answering_Provider();

		$result = WC_ESM_Shipment_Registration::send( $this->order(), WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( 1, $provider->asked );
	}

	/**
	 * The claim is given back afterwards, whatever the carrier said.
	 *
	 * @return void
	 */
	public function test_the_claim_is_given_back() {
		$provider         = new WC_ESM_Answering_Provider();
		$provider->answer = WC_ESM_Shipment_Result::failure( 'No.' );

		WC_ESM_Shipment_Registration::send( $this->order(), WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$this->assertArrayNotHasKey( 'wc_esm_sending_7', $GLOBALS['wc_esm_options'] );
	}

	/**
	 * The order in hand can be older than the claim: another request may
	 * have sent it in between. What is stored now decides.
	 *
	 * @return void
	 */
	public function test_an_order_sent_since_it_was_loaded_is_not_sent_again() {
		$stored                                        = $this->order();
		$stored->meta[ WC_ESM_Shipment::BARCODES ]     = array( 'B1' );
		Brain\Monkey\Functions\when( 'wc_get_order' )->justReturn( $stored );
		$provider = new WC_ESM_Answering_Provider();

		$result = WC_ESM_Shipment_Registration::send( $this->order(), WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$this->assertSame( 'already_registered', $result->get_code() );
		$this->assertSame( 0, $provider->asked );
		$this->assertArrayNotHasKey( 'wc_esm_sending_7', $GLOBALS['wc_esm_options'] );
	}

	/**
	 * A cancelled shipment leaves the order unsent, so it can be sent again,
	 * and says so in a note.
	 *
	 * @return void
	 */
	public function test_a_cancelled_shipment_leaves_the_order_unsent() {
		$order = $this->order();
		$order->meta[ WC_ESM_Shipment::BARCODES ] = array( 'CE1' );
		$provider = new WC_ESM_Answering_Provider();

		$result = WC_ESM_Shipment_Registration::cancel( $order, $provider );

		$this->assertTrue( $result->is_success() );
		$this->assertSame( array( 'CE1' ), $provider->cancelled );
		$this->assertFalse( WC_ESM_Shipment::is_registered( $order ) );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( 'CE1', $order->notes[0] );
	}

	/**
	 * A cancel the carrier refuses keeps the shipment: the parcel is still
	 * theirs, and the reason goes into the note.
	 *
	 * @return void
	 */
	public function test_a_refused_cancel_keeps_the_shipment() {
		$order = $this->order();
		$order->meta[ WC_ESM_Shipment::BARCODES ] = array( 'CE1' );
		$provider                = new WC_ESM_Answering_Provider();
		$provider->cancel_answer = WC_ESM_Shipment_Result::failure( 'Already handed over.' );

		$result = WC_ESM_Shipment_Registration::cancel( $order, $provider );

		$this->assertTrue( $result->is_failure() );
		$this->assertTrue( WC_ESM_Shipment::is_registered( $order ) );
		$this->assertStringContainsString( 'Already handed over.', $order->notes[0] );
	}

	/**
	 * An update sends the order as it is now for the barcode it has, keeps
	 * the shipment either way, and says how it went in a note.
	 *
	 * @return void
	 */
	public function test_an_update_keeps_the_shipment_and_leaves_a_note() {
		$order = $this->order();
		$order->meta[ WC_ESM_Shipment::BARCODES ] = array( 'CE1' );
		$provider = new WC_ESM_Answering_Provider();

		$this->assertTrue( WC_ESM_Shipment_Registration::update( $order, WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider )->is_success() );
		$this->assertSame( array( 'CE1' ), $provider->updated );
		$this->assertTrue( WC_ESM_Shipment::is_registered( $order ) );
		$this->assertStringContainsString( 'CE1', $order->notes[0] );

		$provider->update_answer = WC_ESM_Shipment_Result::failure( 'Too late.' );
		WC_ESM_Shipment_Registration::update( $order, WC_ESM_Order_Snapshot::make( $this->snapshot() ), $provider );

		$this->assertTrue( WC_ESM_Shipment::is_registered( $order ) );
		$this->assertStringContainsString( 'Too late.', $order->notes[1] );
	}

	/**
	 * The carrier is asked to cancel by the references it labels the
	 * shipment by - DPD's shipment id, not its parcel numbers.
	 *
	 * @return void
	 */
	public function test_a_cancel_names_the_shipment_the_way_the_carrier_does() {
		$order = $this->order();
		$order->meta[ WC_ESM_Shipment::BARCODES ]   = array( 'P1', 'P2' );
		$order->meta[ WC_ESM_Shipment::LABEL_REFS ] = array( 'ship-1' );
		$provider = new WC_ESM_Answering_Provider();

		WC_ESM_Shipment_Registration::cancel( $order, $provider );

		$this->assertSame( array( 'ship-1' ), $provider->cancelled );
		$this->assertStringContainsString( 'P1, P2', $order->notes[0] );
	}
}
