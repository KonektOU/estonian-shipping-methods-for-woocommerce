## Estonian Shipping Methods for WooCommerce ##

- Contributors: @RistoNiinemets
- Tags: WooCommerce, shipping method, Estonia, smartpost, dpd, pakiautomaat, courier, omniva
- Requires at least: 6.0
- Tested up to: 7.0
- Requires PHP: 7.4
- WC requires at least: 7.0
- WC tested up to: 11.0
- Stable tag: 1.11.1
- License: GPLv2 or later


## Checkout ##

- Works on both checkouts: the classic one and the WooCommerce checkout block
- The terminal list is searchable, by town or by name - turn it off with
  `add_filter( 'wc_estonian_shipping_methods_terminal_search', '__return_false' );`
  and both checkouts hand you a plain grouped select to dress yourself
- Shipping zone methods: priced per zone, enabled per zone
- Can be limited to shipping classes, or to a maximum cart weight

## Shipping Methods ##

- DPD package shops (Estonia, Latvia, Lithuania)
- Omniva parcel terminals (Estonia, Latvia, Lithuania)
- Omniva post offices (Estonia)
- SmartPOST parcel terminals (Estonia, Finland, Latvia, Lithuania)
- SmartPOST courier
- Cleveron Office packrobots (Estonia)

## Carrier integrations ##

Beyond offering a method at the checkout, the plugin can send the parcel:

- Orders go to the carrier automatically when they reach a status you choose,
  or by hand from the order screen. The work is queued, so the carrier's API is
  never on a customer's checkout however you configure it.
- Parcel labels per order and as a bulk action on the orders list. A selection
  spanning several carriers is merged into one PDF, with the library in
  `vendor/` - in a git checkout that needs `composer install`; printing one
  carrier at a time works without it.
- A tracking sentence for the customer, in the order e-mails you choose and
  under My account, with `{tracking_code}`, `{tracking_url}`, `{tracking_link}`
  and `{carrier}` to write it with. An order whose parcel has no barcode yet
  shows nothing rather than an empty block.
- A Shipment column and filter in the orders list - not sent, queued, failed,
  registered, label printed, then the delivery state the carrier reports -
  with a row button that prints the label or sends the order. Delivery states
  are asked for hourly, only for parcels that are due, and never again once a
  parcel is delivered or back with the sender.
- Courier pickups and manifests are left to the carrier's own portal.

Settings live under WooCommerce -> Settings -> Shipping, one section per
carrier, divided into Connection, Sender, Shipments and Automation. The sender
address arrives filled in from the shop address you already gave WooCommerce.

Carriers differ in what they can do, and nothing is offered where it would
fail: Cleveron prints no labels and tracks nothing.

- From the order screen, under the shipping address: send the parcel, print
  its label, cancel it (Omniva, DPD) or update it with the order's current
  details (Omniva). Smartposti cannot cancel over its API, so its shipments
  point to Smartposti's self-service. The parcel terminal can be changed by
  editing the shipping address.

Smartposti, Omniva and DPD have each been exercised against a real contract:
sending, labels and cancelling where the carrier allows it. Smartposti's and
DPD's delivery tracking has been followed on real parcels; Omniva's tracking
feed answers, but its delivery states have not yet been seen on a parcel that
moved.


## Multilingual (WPML support) ##

- English (props @ristoniinemets)
- Estonian (props @ristoniinemets)
- Lithuanian (props @DomasWEB)
- Russian (props @avramchuk)

## Customising ##

Template overrides for the classic checkout, and every filter and action with
its parameters and an example: [docs/hooks.md](docs/hooks.md).

## Releasing ##

`bin/build-release` puts together exactly what ships to wordpress.org in
`build/estonian-shipping-methods-for-woocommerce`: the plugin file, readme,
`assets`, `includes`, `languages`, the `woocommerce` template overrides, and
`vendor/` built from `composer.lock` without the development packages. It
stops if the plugin header's version and the readme's Stable tag disagree.
Copy that directory's contents into the SVN trunk.
