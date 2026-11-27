<?php
/**
 * The notice that carrier connections can now be set up.
 *
 * @package Estonian_Shipping_Methods_For_WooCommerce
 */

require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-shipment-result.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/abstracts/class-wc-esm-shipment-provider.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-shipment-registry.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-shipment-settings.php';
require_once WC_ESM_PLUGIN_DIR . '/includes/shipments/class-wc-esm-connections-notice.php';

/**
 * A carrier with two settings of its own.
 */
class WC_ESM_Notice_Test_Provider extends WC_ESM_Shipment_Provider {

	/**
	 * Id.
	 *
	 * @return string
	 */
	public function get_id() {
		return 'noticecarrier';
	}

	/**
	 * Title.
	 *
	 * @return string
	 */
	public function get_title() {
		return 'Notice Carrier';
	}

	/**
	 * Carries nothing in particular.
	 *
	 * @param string $method_id Method id.
	 *
	 * @return bool
	 */
	public function carries( $method_id ) {
		return false;
	}

	/**
	 * Its own settings.
	 *
	 * @return array
	 */
	public function get_settings_fields() {
		return array(
			'api_user' => array( 'type' => 'text' ),
			'api_key'  => array( 'type' => 'password' ),
		);
	}
}

/**
 * Tests for WC_ESM_Connections_Notice.
 */
class Test_Connections_Notice extends WC_ESM_Test_Case {

	/**
	 * Options in memory, and an admin URL to build on.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['wc_esm_options'] = array();

		Brain\Monkey\Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				return isset( $GLOBALS['wc_esm_options'][ $key ] ) ? $GLOBALS['wc_esm_options'][ $key ] : $default;
			}
		);

		Brain\Monkey\Functions\when( 'admin_url' )->alias(
			static function ( $path ) {
				return 'https://example.com/wp-admin/' . $path;
			}
		);
	}

	/**
	 * A registry with the one carrier.
	 *
	 * @return WC_ESM_Shipment_Registry
	 */
	protected function registry() {
		$registry = new WC_ESM_Shipment_Registry();
		$registry->register( new WC_ESM_Notice_Test_Provider() );

		return $registry;
	}

	/**
	 * A shop manager who has not connected anything is told they can.
	 *
	 * @return void
	 */
	public function test_it_shows_to_a_manager_with_nothing_connected() {
		$this->assertTrue( WC_ESM_Connections_Notice::should_show( true, false, false, '' ) );
	}

	/**
	 * Somebody who cannot change the settings has nothing to do with it.
	 *
	 * @return void
	 */
	public function test_it_is_not_shown_to_somebody_who_cannot_act_on_it() {
		$this->assertFalse( WC_ESM_Connections_Notice::should_show( false, false, false, '' ) );
	}

	/**
	 * Dismissed is dismissed.
	 *
	 * @return void
	 */
	public function test_a_dismissed_notice_stays_away() {
		$this->assertFalse( WC_ESM_Connections_Notice::should_show( true, true, false, '' ) );
	}

	/**
	 * A shop that connected a carrier already knows.
	 *
	 * @return void
	 */
	public function test_a_shop_with_a_connection_is_not_told() {
		$this->assertFalse( WC_ESM_Connections_Notice::should_show( true, false, true, '' ) );
	}

	/**
	 * On a carrier's own settings screen the notice would point at itself.
	 *
	 * @return void
	 */
	public function test_it_is_not_shown_on_a_carriers_own_screen() {
		$this->assertFalse( WC_ESM_Connections_Notice::should_show( true, false, false, 'wc_esm_omniva' ) );
		$this->assertTrue( WC_ESM_Connections_Notice::should_show( true, false, false, 'flat_rate' ) );
	}

	/**
	 * A carrier counts as connected once any setting of its own is filled in.
	 *
	 * @return void
	 */
	public function test_a_filled_in_carrier_setting_is_a_connection() {
		$this->assertFalse( WC_ESM_Connections_Notice::any_connected( $this->registry() ) );

		$GLOBALS['wc_esm_options']['wc_esm_noticecarrier_api_key'] = 'secret';

		$this->assertTrue( WC_ESM_Connections_Notice::any_connected( $this->registry() ) );
	}

	/**
	 * A setting saved empty is not a connection.
	 *
	 * @return void
	 */
	public function test_an_empty_setting_is_not_a_connection() {
		$GLOBALS['wc_esm_options']['wc_esm_noticecarrier_api_user'] = '';

		$this->assertFalse( WC_ESM_Connections_Notice::any_connected( $this->registry() ) );
	}

	/**
	 * The button leads to the first carrier's settings.
	 *
	 * @return void
	 */
	public function test_the_button_leads_to_the_first_carrier() {
		$this->assertStringContainsString( 'section=wc_esm_noticecarrier', WC_ESM_Connections_Notice::settings_url( $this->registry() ) );
	}
}
