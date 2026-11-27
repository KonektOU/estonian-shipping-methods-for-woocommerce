# Customising Estonian Shipping Methods

Everything a theme or a site plugin can change without editing this plugin:
the template files of the classic checkout, and the filters and actions below.

Hooks named after a shipping method contain its id. The ids are:

| Method | Id |
| --- | --- |
| Omniva parcel machines | `omniva_parcel_machines_ee`, `omniva_parcel_machines_lv`, `omniva_parcel_machines_lt` |
| Omniva post offices | `omniva_post_offices_ee` |
| DPD Pickup points | `dpd_shops_ee`, `dpd_shops_lv`, `dpd_shops_lt` |
| Smartposti parcel terminals | `smartpost_estonia`, `smartpost_latvia`, `smartpost_lithuania`, `smartpost_finland` |
| Smartposti courier | `smartpost_courier` |
| Cleveron Office | `cleveron_office` |

So `wc_shipping_{id}_terminal_name` for Omniva's Estonian parcel machines is
`wc_shipping_omniva_parcel_machines_ee_terminal_name`.

Each hook says which checkout it works on. **Classic** is the `[woocommerce_checkout]`
shortcode checkout, **Block** is the Checkout block. Hooks that shape the terminal
list itself work on both, because the block asks the same PHP for its list; hooks
and templates that print HTML at the checkout work on the classic checkout only,
because the block draws its own.

- [Templates](#templates)
- [The terminal list](#the-terminal-list)
- [The checkout](#the-checkout)
- [The chosen terminal on the order](#the-chosen-terminal-on-the-order)
- [Fetching terminals](#fetching-terminals)
- [Carrier integrations](#carrier-integrations)
- [Cleveron Office](#cleveron-office)


## Templates

*Classic only.* The terminal dropdown on the classic checkout is a template.
Copy the one you want to change into your theme and edit the copy:

```
wp-content/plugins/estonian-shipping-methods-for-woocommerce/woocommerce/checkout/form-shipping-omniva.php
→ wp-content/themes/your-theme/woocommerce/checkout/form-shipping-omniva.php
```

| Template | Used by |
| --- | --- |
| `checkout/form-shipping-omniva.php` | Omniva parcel machines |
| `checkout/form-shipping-omniva-postoffice.php` | Omniva post offices |
| `checkout/form-shipping-dpd.php` | DPD Pickup points |
| `checkout/form-shipping-smartpost.php` | Smartposti parcel terminals |
| `checkout/form-shipping-smartpost-courier.php` | Smartposti courier time windows |
| `checkout/form-shipping-cleveron-office.php` | Cleveron Office description |

The theme's copy is found the WooCommerce way, child theme first. Each template
carries a `@version`; when a release changes a template, its version goes up and
the changelog says so, and your copy may need the same change.

The terminal templates receive:

| Variable | What it is |
| --- | --- |
| `$terminals` | Terminals grouped for the dropdown: `array( 'Group name' => array( $terminal, ... ) )`. Each `$terminal` is an object with at least `place_id` and `name` (already formatted, see `wc_shipping_{id}_terminal_name`). |
| `$field_name` | The `name` of the select. Keep it: the checkout reads the choice from it. |
| `$field_id` | The `id` of the select. |
| `$selected` | The `place_id` chosen so far, or `''`. |

The courier template gets `$windows` (value => label) instead of `$terminals`;
the Cleveron template gets `$description`.

**The Checkout block** has no template: it is a React component. To change how
it looks, use CSS (its wrapper carries the class `wc-esm-terminals`) and the
filters below that shape the list. To replace the search with your own select
enhancer, turn the search off with
[`wc_estonian_shipping_methods_terminal_search`](#wc_estonian_shipping_methods_terminal_search).


## The terminal list

### `wc_shipping_{id}_terminal_name`

*Classic and Block.* The name a terminal is shown under in the dropdown.

| Parameter | |
| --- | --- |
| `$name` (string) | The name as formatted so far: the terminal's name, plus ` (address)` when the method's *Terminals format* setting is *Name with address*. |
| `$terminal_name` (string) | The terminal's own name. |
| `$city` (string) | Its city. |
| `$address` (string) | Its address. |

```php
add_filter( 'wc_shipping_omniva_parcel_machines_ee_terminal_name', function ( $name, $terminal_name, $city, $address ) {
	return $terminal_name . ' - ' . $address . ', ' . $city;
}, 10, 4 );
```

### `wc_shipping_{id}_terminal_format`

*Classic and Block.* Overrides the *Terminals format* setting: `'name'` or
`'with_address'`.

### `wc_shipping_{id}_terminal_sorting`

*Classic and Block.* Overrides the *Sort terminals by* setting:
`'alphabetically'`, `'cities_first'` (Smartposti's own order, bigger cities
first) or `'none'`.

### `wc_shipping_{id}_terminal_grouping`

*Classic and Block.* Overrides the *Group terminals* setting. `'cities'` groups
by city. `'counties'` groups by the `group_name` in the carrier's own terminal
data; only use it with a carrier whose data has one, or every terminal lands in
one unnamed group.

### `wc_shipping_{id}_city_name`

*Classic and Block.* The group heading a terminal goes under when grouping by
city. Returning the same name for two cities puts them in one group.

| Parameter | |
| --- | --- |
| `$city` (string) | The terminal's city. |

```php
// Tallinn and Harjumaa in one group.
add_filter( 'wc_shipping_smartpost_estonia_city_name', function ( $city ) {
	return 'Harjumaa' === $city ? 'Tallinn' : $city;
} );
```

### `wc_shipping_{id}_group_name`

*Classic and Block.* The same, when grouping by county.

| Parameter | |
| --- | --- |
| `$group_name` (string) | The region name. |
| `$original` (string) | The same, unchanged. |

### `wc_shipping_{smartpost id}_terminals`

*Classic and Block. Smartposti only.* The terminals before they are sorted and
grouped - the place to remove some, or add your own.

| Parameter | |
| --- | --- |
| `$terminals` (array) | Terminal objects as Smartposti returned them. |
| `$country` (string) | The country they are for. |

### <a id="wc_estonian_shipping_methods_terminal_search"></a>`wc_estonian_shipping_methods_terminal_search`

*Classic and Block.* Whether the dropdown gets a search box. On by default:
a terminal list runs to hundreds of entries. Return `false` to get a plain
grouped `<select>` on both checkouts, ready for Choices.js or whatever your
theme's own fields use.

```php
add_filter( 'wc_estonian_shipping_methods_terminal_search', '__return_false' );
```

### `wc_estonian_shipping_methods_element_class_name`

*Classic only.* The CSS class on the dropdown's `<select>`. By default it is the
class your block theme gives selects, where it gives one.

| Parameter | |
| --- | --- |
| `$class_name` (string) | The class. |
| `$element` (string) | The element: `'select'`. |


## The checkout

### `{id}_before_terminals`, `{id}_after_terminals`

*Classic only.* Actions around the terminal dropdown, for printing something
before or after it. They print inside the checkout's shipping table, so print
a `<tr>`.

```php
add_action( 'dpd_shops_ee_after_terminals', function () {
	echo '<tr><td colspan="2">Parcels are handed to DPD every weekday at noon.</td></tr>';
} );
```

### `smartpost_courier_before_time_windows`, `smartpost_courier_after_time_windows`

*Classic only.* The same, around Smartposti courier's time window dropdown.

### `wc_shipping_{id}_terminals_field_name`

*Classic and Block.* The name the chosen terminal is posted and stored under.
Default `wc_shipping_{id}_terminal`. Changing it on a shop with orders makes the
terminals of earlier orders unreadable to the plugin, so set it once or not at
all.

### `woocommerce_shipping_{id}_is_available`

*Classic and Block.* Whether the method is offered for a cart, the same filter
WooCommerce's own methods have.

| Parameter | |
| --- | --- |
| `$available` (bool) | Whether it would be offered. |
| `$package` (array) | The shipping package. |
| `$method` (WC_Shipping_Method) | The method. |

```php
// No Omniva parcel machine for anything over 30 kg.
add_filter( 'woocommerce_shipping_omniva_parcel_machines_ee_is_available', function ( $available, $package ) {
	$weight = 0;
	foreach ( $package['contents'] as $item ) {
		$weight += (float) $item['data']->get_weight() * $item['quantity'];
	}
	return $available && $weight <= 30;
}, 10, 2 );
```

### `wc_shipping_cleveron_office_is_phone_valid`

*Classic only.* Cleveron texts the customer, so the classic checkout refuses a
phone number without a country prefix. This decides what counts as valid.

| Parameter | |
| --- | --- |
| `$valid` (bool) | Whether the number starts with `+`. |
| `$phone` (string) | The billing phone, spaces removed. |
| `$posted` (array) | The checkout's posted data. |


## The chosen terminal on the order

The chosen terminal is shown on the order screen, in the order preview, in
customer e-mails, under My account and in WooCommerce PDF Invoices & Packing
Slips.

### `wc_estonian_shipping_method_show_terminal`

An action that prints an order's chosen terminal wherever you call it.

```php
do_action( 'wc_estonian_shipping_method_show_terminal', $order_id );
```

### `wc_estonian_shipping_method_order_terminal_name`

A filter that answers with an order's chosen terminal, for code that wants the
name rather than the HTML.

```php
$terminal = apply_filters( 'wc_estonian_shipping_method_order_terminal_name', '', $order );
```

### `wc_shipping_{id}_selected_terminal`

The HTML the chosen terminal is shown with.

| Parameter | |
| --- | --- |
| `$html` (string) | The HTML. |
| `$terminal_id` (string) | The terminal's id. For Smartposti courier, the time window. |
| `$terminal_name` (string) | Its name. |
| `$where` (string) | The hook it is printed on: `woocommerce_order_details_after_customer_details`, `woocommerce_email_customer_details`, `wpo_wcpdf_after_order_data`, `woocommerce_admin_order_data_after_shipping_address` or `wc_estonian_shipping_method_show_terminal`. |

```php
// Leave the terminal out of e-mails.
add_filter( 'wc_shipping_dpd_shops_ee_selected_terminal', function ( $html, $id, $name, $where ) {
	return 'woocommerce_email_customer_details' === $where ? '' : $html;
}, 10, 4 );
```


## Fetching terminals

Terminal lists are fetched from the carriers and cached. If a fetch fails, the
last good list is used and the carrier is left alone for a while.

### `wc_shipping_smartpost_terminals_url`, `wc_shipping_dpd_shops_terminals_url`

The address a Smartposti or DPD terminal list is fetched from.

| Parameter | |
| --- | --- |
| `$url` (string) | The address. |
| `$country` (string) | The country. |
| `$api_url` (string) | The carrier's API base. |

### `wc_shipping_dpd_shops_bearer_token`

The access token DPD's terminal list is fetched with. The plugin ships one; a
shop with its own can use it here.

### `wc_shipping_{id}_remote_request_args`, `wc_shipping_remote_request_args`

The arguments a terminal list is fetched with, as for `wp_remote_request()`:
timeout, headers and the like. The first is for one method, the second for all.

| Parameter | |
| --- | --- |
| `$args` (array) | Request arguments. |
| `$url` (string) | The address. |
| `$body` (mixed) | The request body, if any. |

### `wc_shipping_{id}_terminals_retry_delay`

How many seconds to wait after a failed fetch before asking the carrier again.
Default 300.


## Carrier integrations

Sending parcels, labels and delivery tracking (2.0 and later).

### `wc_esm_order_cod_amount`

Cash on delivery. The amount the courier collects for an order, `0` for none -
and `0` is what every order gets unless you say otherwise here, because which
orders are cash on delivery depends on how the shop takes payment.

| Parameter | |
| --- | --- |
| `$amount` (float) | Default `0.0`. |
| `$order` (WC_Order) | The order being sent. |

```php
// Orders paid with WooCommerce's own Cash on delivery gateway.
add_filter( 'wc_esm_order_cod_amount', function ( $amount, $order ) {
	return 'cod' === $order->get_payment_method() ? (float) $order->get_total() : $amount;
}, 10, 2 );
```

### `wc_esm_delivery_interval`

How long to wait before asking the carrier about a parcel again. The plugin
asks less often about a parcel waiting in a locker than about one on the move,
less often about an old one, and never again about one delivered or returned.

| Parameter | |
| --- | --- |
| `$seconds` (int) | The wait. |
| `$state` (string) | Where the parcel is: `''` (not moved yet), `in_transit`, `awaiting_collection`, `returning`, or `delivered` when that still needs confirming. |
| `$age` (int) | Seconds since the order was placed. |

```php
// Ask about parcels on the move every hour.
add_filter( 'wc_esm_delivery_interval', function ( $seconds, $state ) {
	return 'in_transit' === $state ? HOUR_IN_SECONDS : $seconds;
}, 10, 2 );
```

The job that asks runs hourly in Action Scheduler, so nothing is asked more
often than that.

### `wc_esm_register_carriers`

An action with the carrier registry, for adding a carrier of your own or taking
one away.

| Parameter | |
| --- | --- |
| `$registry` (WC_ESM_Shipment_Registry) | The registry. `register( $provider )` adds a carrier. |

A carrier extends `WC_ESM_Shipment_Provider`. **The provider interface is not
settled yet and may change in a minor release**; read the class and the four
carriers in `includes/shipments/providers/` before writing one.


## Cleveron Office

### `wc_shipping_cleveron_office_order_data`

The order sent to Cleveron, before it is sent.

| Parameter | |
| --- | --- |
| `$data` (array) | The order data, in the shape Cleveron's API takes. |
| `$order_id` (int) | The order. |

### `wc_shipping_cleveron_office_order_created`

After Cleveron took an order.

| Parameter | |
| --- | --- |
| `$response` (object) | Cleveron's answer; `$response->id` is its order id. |
| `$order_id` (int) | The order. |

### `cleveron_office_before_description`, `cleveron_office_after_description`

*Classic only.* Actions around the Cleveron description at the checkout.
