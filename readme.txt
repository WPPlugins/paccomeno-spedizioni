=== PaccoMeno Spedizioni ===
Contributors: paccomeno
Tags: shipping, woocommerce shipping, shipping calculator, italy, courier
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Real courier shipping rates in the WooCommerce cart for Italian shops: products packed into your boxes, priced from your postcode to the customer's.

== Description ==

Most small shops charge a flat shipping fee. That works for a T-shirt, but you lose money on five jackets or a bulky item, and you overcharge a small order going to the next town.

PaccoMeno Spedizioni adds a shipping method to WooCommerce that charges what the shipment really costs, the way the big couriers' plugins do:

1. At checkout it packs the cart into **your own boxes**, using each product's weight and dimensions.
2. It asks [PaccoMeno](https://paccomeno.it/) for the price of those parcels, from your shop's postcode (CAP) to the customer's.
3. It adds **your markup** and rounds the price (to ,90, to 50 cents, or not at all).

If the PaccoMeno service does not answer within 6 seconds, or the order has more than 5 parcels, the plugin uses a daily price list stored on your site. If that is missing too, it uses a fixed fallback price you choose. The cart is never left without a price.

**Features**

* Shipping method for WooCommerce shipping zones (Italy only: destinations outside Italy are skipped).
* Box packing by volume, weight (30 kg per box) and dimensions.
* Markup and rounding of your choice.
* Home pickup or drop-off at a service point: drop-off is cheaper and the price follows it.
* Separate prices for Sicily and Sardinia.
* Optional "How much is shipping?" postcode box on the product page.
* A test page: pick up to three products and a postcode, see the parcels and the price your customer will pay.
* A report of products missing weight or dimensions.
* **Ship from the order page**: a "Spedisci con PaccoMeno" button packs the order into your boxes and opens paccomeno.it with recipient and parcels already filled in. You pick the courier and pay there.
* **5% off every shipment you book from that button** (up to €1 per shipment). The discount is already in the price: no code to type, no limit on how many times.

**5% off when you ship from the plugin.** Every shipment you book from the "Spedisci con PaccoMeno" button on the order page costs 5% less (up to €1 per shipment), every time. No code to type: the discount is already in the price you see on paccomeno.it.

The plugin interface is in Italian, since the service ships within Italy.

**A free PaccoMeno account is required.** The key is free: create it in your [PaccoMeno account](https://paccomeno.it/account/#plugin). There is no subscription and no credit to top up to use the plugin.

== External services ==

This plugin connects to the PaccoMeno service (paccomeno.it), operated by PaccoMeno, to get shipping prices and, if you ask for it, to prepare a shipment from an order. Without it the plugin cannot compute rates.

**What is sent, and when**

* `https://paccomeno.it/plugin-prezzo.php`: when a customer's cart or the product-page postcode box needs a shipping price. Sent: your PaccoMeno key, your shop's postcode, the customer's postcode, weight and dimensions of each parcel, and your site's domain name. The same request is cached on your site for six hours.
* `https://paccomeno.it/plugin-api.php`: once a day (WP-Cron) and when you save the settings, to download the fallback price list. Sent: your PaccoMeno key, your shop's postcode, a weight band, and your site's domain name.

* `https://paccomeno.it/plugin-spedisci.php`: only when a shop manager clicks the "Spedisci con PaccoMeno" button on an order page. Sent: your PaccoMeno key, your site's domain name, your shop's postcode, the order number, the recipient of that order (name, company, address, postcode, city, province, phone, email) and weight and dimensions of each parcel. PaccoMeno keeps this data for 48 hours to pre-fill the shipment form, then deletes it unless you book the shipment.

To compute prices, no customer name, address, email, phone number, order or product data is sent: only postcodes and parcel sizes. Recipient data leaves your site only through the order button described above, one order at a time, and never automatically.

* Terms of service: https://paccomeno.it/termini/
* Privacy policy: https://paccomeno.it/privacy/

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. Create your free key in your [PaccoMeno account](https://paccomeno.it/account/#plugin).
3. Go to **WooCommerce → PaccoMeno**, paste the key, enter your shop's postcode, your boxes and your markup, and save.
4. Go to **WooCommerce → Settings → Shipping**, open your Italy zone and add the **PaccoMeno** method.
5. Make sure your products have weight and dimensions (product data, Shipping tab).

== Frequently Asked Questions ==

= Does it work outside Italy? =

No. The method only quotes shipments within Italy. For other destinations your customers see the other methods of the zone.

= What if a product has no weight or dimensions? =

Without weight, the plugin uses the fallback weight you set. Without dimensions, the space is estimated from the weight. The settings page shows how many products are missing them.

= What happens if paccomeno.it is down? =

After 6 seconds the plugin uses the price list downloaded that day. Failed requests are cached for five minutes, so a slow service does not slow down every cart.

= Does it support HPOS and the block checkout? =

Yes. The order button uses the WooCommerce order API, so it works with HPOS and with the classic order tables, and the shipping method works with both the classic and the block checkout. The postcode box on the product page appears on classic product templates.

= How do I ship an order? =

Open the order in WooCommerce: the PaccoMeno box on the right shows the recipient and the parcels. Click "Spedisci con PaccoMeno": paccomeno.it opens in a new tab with everything filled in. Choose the courier, check the address and pay. Nothing is sent until you click.

= Is there a discount for shipping from the plugin? =

Yes. Every shipment you book from the "Spedisci con PaccoMeno" button on the order page costs 5% less, up to €1 per shipment. It applies by itself, every time: there is no code to type. It cannot be combined with another discount code.

= Is the key really free? =

Yes. You pay only for the shipments you book on paccomeno.it, if you choose to.

== Screenshots ==

1. The settings page: key, postcode, markup, boxes, test cart and fallback price list.
2. The postcode box on the product page: it takes colours and shapes from your theme.
3. The PaccoMeno rate in the cart.
4. The PaccoMeno box on the order page: one click opens paccomeno.it with recipient and parcels already filled in.

== Changelog ==

= 2.3.1 =
* The order box and the settings page now say it: shipments booked from the "Spedisci con PaccoMeno" button get 5% off (up to €1 each), already in the price.

= 2.3.0 =
* The postcode box on the product page has a new, smaller look and takes colours, shapes and fonts from your theme.
* New setting: show the shipping price on the product page and at checkout, or at checkout only.

= 2.2.0 =
* New: "Spedisci con PaccoMeno" box on the order page. It packs the order into your boxes and opens paccomeno.it with recipient and parcels pre-filled.
* The order gets a note and remembers when it was opened on PaccoMeno.

= 2.1.0 =
* First release on WordPress.org.
* Script and styles loaded as files, not inline.
* Prefix renamed to `paccomeno_`; settings of previous versions are carried over automatically.
* Declared compatibility with HPOS and the block checkout.
* Clean uninstall: settings, price list and cache are removed.

= 2.0.0 =
* Box packing and real prices from paccomeno.it, with daily fallback price list.
