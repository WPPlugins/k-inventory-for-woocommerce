=== K inventory: Order Picking for WooCommerce ===
Contributors: kinventory
Tags: order picking, picking, pick and pack, order fulfillment, order management
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Pick WooCommerce orders from real stock with the K inventory mobile app. Orders go out for picking, the picking status comes back in the order.

== Description ==

K inventory is an inventory and order picking service: your team picks orders with the K inventory mobile app, from real stock spread over your warehouses and locations.

This plugin connects your WooCommerce shop to K inventory:

* **Orders are sent for picking** when they reach the status you choose (Processing by default), with the location of every item already resolved, fullest location first. The order keeps the same name on both sides, WC-23 for instance, and the customer note goes with it.
* **Order changes follow** while the order waits for picking: lines and quantities. A cancelled, refunded, trashed or deleted order is cancelled in K inventory, even when its picking has started, unless it has already been shipped.
* **Products are listed in K inventory**: identifier, barcode, description, price, low stock threshold and category, sent each time a product is saved. The stock quantity is only sent when the product is created in K inventory.
* **The picking status comes back** into the WooCommerce order as an order note, every fifteen minutes, and the order is completed once K inventory has shipped all of it.

Simple products and product variations are sent, including drafts and private products. A line whose identifier is unknown to K inventory is left out of the order and reported in an order note.

= Order picking with the mobile app =

Your pickers find the orders to pick in the K inventory mobile app, with the location of every item. They pick from the real stock of K inventory, and the picking status comes back into the WooCommerce order, without retyping anything.

= What goes where =

* **From the shop to K inventory:** new orders, order changes made before picking starts, cancellations, and your products.
* **From K inventory to the shop:** the picking status, as an order note, and the Completed status once the order is shipped.
* **The stock:** K inventory receives the shop quantity once, when a product is created there, then manages the stock. The plugin does not send it back to the shop; an additional K inventory setup does: see the FAQ.

= Connect in one click =

Click **Connect to K inventory**, sign in with your email or with Google, and authorize the shop: the plugin sets itself up. No account yet? **Start a free 14-day trial** creates one from the plugin. Then click **Send my products to K inventory** once, so that the orders find their stock.

A key created by hand in K inventory can also be set up manually.

== Installation ==

1. In WordPress, go to **Plugins > Add New Plugin**, search for *K inventory*, then click **Install Now** and **Activate**. Or upload the ZIP file under **Plugins > Add New Plugin > Upload Plugin**.
2. Go to **WooCommerce > Settings > Integration > K inventory**, or click **Settings** under the plugin in the list of plugins.
3. Click **Connect to K inventory**, sign in (or start a free trial), check the operations the shop will be allowed to perform and click **Authorize**.
4. Back in WooCommerce, click **Send my products to K inventory**. Afterwards, each product you save is sent by itself.

WooCommerce 8.0 or later is required, with or without High-Performance Order Storage.

== Frequently Asked Questions ==

= Who picks the orders? =

Your team, with the K inventory mobile app: each order sent for picking appears there with the location of every item. The plugin sends the orders and brings the picking status back into the order.

= Do I need a K inventory account? =

Yes, with a plan that includes the API module. If you do not have an account, a 14-day free trial, which includes it, can be started from the plugin, with your email or your Google account.

= Does the stock of my shop follow K inventory? =

Yes, with an additional K inventory setup. The plugin itself never writes stock into WooCommerce: it sends the shop quantity to K inventory once, when the product is created there, and K inventory manages the stock afterwards (receipts, stock counts, picking).

To show that stock in the shop, so that a restock received at the warehouse appears there, K inventory sends it back to WooCommerce through an additional setup: contact K inventory to set it up. Without it, the two stocks drift apart over time: WooCommerce keeps lowering its own stock with each order, while what changes in K inventory never reaches the shop.

= How are products matched with K inventory items? =

By the product field you choose as **K inventory identifier**: the product name by default, or the SKU, or the GTIN, UPC, EAN or ISBN. It must be unique in the shop, since it also finds the stock of each order line.

= Does the plugin create categories in K inventory? =

No. The category must already exist in K inventory under the same name. Otherwise the reference is saved without a category and an admin notice names the category to create.

= What happens when the trial ends? =

K inventory refuses what the shop sends, and the plugin shows a notice. After subscribing, **Send them again** resends the orders that could not be sent. Products follow the next time they are saved, or all at once with **Send my products to K inventory**.

= Why does K inventory refuse the key of my shop? =

The key needs the API module of K inventory. Without it, nothing is sent, and the settings of the plugin show the reason K inventory gave. Once the module is on, the synchronization resumes with the same key.

= Why are my orders not created in K inventory? =

Orders need the Customer orders module of K inventory. Without it, your products are still synchronized, and the plugin shows a notice with the reason K inventory gave. Once the module is on, **Send them again** resends the orders that could not be sent.

= What should I know before installing? =

Orders

* An order is sent when it reaches the status chosen in the settings, not when it is paid. With cash on delivery, it is sent before payment. With a bank transfer or a cheque, it waits On hold until you set it to Processing.
* Orders that already had that status before the shop was connected are not sent.
* An order is created even when the stock is short.
* Partial refunds are not sent. A line whose product is unknown to K inventory is left out, and it is not added later.
* The order name prefix (WC- by default) shows in the order number everywhere in the shop, including customer emails and invoices. It disappears when the shop is disconnected.

Customers

* Customers are found in K inventory by their email. K inventory keeps the address of their first order: a new address given in a later order does not update it.

Picking status

* Every fifteen minutes, the plugin reads back the 50 most recent orders being picked. When more orders are being picked at the same time, the older ones wait.
* These reads run with the WordPress scheduler, which needs visits to the site. On a site with few visits, ask your host for a real cron job.
* When the order is completed, WooCommerce sends the "Completed order" email to the customer.
* A partial shipment leaves the order in progress on both sides, with no note in the shop.
* An order cancelled in K inventory keeps its status in the shop: only a note is added.
* When a change or a cancellation cannot be sent, a note says so on the order, and it is not sent again: make it in K inventory. **Send them again** only resends orders that were never created.

Products

* A product without an identifier is not sent.
* The GTIN, UPC, EAN or ISBN field, used as barcode by default, needs WooCommerce 9.2 or later. With an older version, choose another barcode field.
* Changing the product fields in the settings applies to each product the next time it is saved, or to all of them with **Send my products to K inventory**.

== Screenshots ==

1. Connect the shop to K inventory in one click.
2. Authorize the shop in K inventory.
3. Settings of a connected shop.
4. An order being picked with the K inventory mobile app.
5. The picking status in the notes of the WooCommerce order.

== External services ==

This plugin connects to K inventory, an inventory and order picking service operated by K inventory SAS (France), at https://api.k-inventory.com. It requires a K inventory account; a 14-day free trial can be started from the plugin. No data is sent until the shop is connected.

* When the merchant clicks "Connect to K inventory": the browser opens https://app.k-inventory.com with the shop name and address. Once the merchant signs in (or signs up) and authorizes the shop, the plugin exchanges a one-time code for a connector API key.
* When the merchant clicks "Send my products to K inventory": the data listed below for a created product, for every product of the shop, in batches of up to 200 products. Until each batch is processed, the plugin reads its outcome every minute.
* When an order reaches the status chosen in the settings, or is edited later, and when the merchant clicks "Send them again" for the orders that failed: the order number and date, the customer note, a link to the order in the shop admin, and its lines (product reference, barcode, quantity). Before sending it, the plugin searches K inventory for the ordered products by their reference, and for the buyer by their email. An unknown buyer is created with their first name, last name, email, phone and shipping address.
* Before an order change or a cancellation is sent: the plugin reads the order in K inventory, to check that its picking has not started or that it has not been shipped.
* When an order is cancelled, refunded, trashed or deleted: its new status.
* When a product is created or edited: its reference, barcode, description, category, low stock threshold, regular price and, on creation only, its stock quantity. On creation, the plugin also reads the folder of K inventory the product goes into.
* When a product is trashed or deleted: its reference, to delete the item in K inventory when no stock is left.
* Every 15 minutes, the plugin reads the picking status of up to 50 orders it sent that are not shipped or cancelled yet.
* When the settings screen is shown, the plugin reads the K inventory custom fields offered for the price. When the settings are saved, it checks the connection.
* When the merchant disconnects the shop or deletes the plugin, the plugin revokes the API key the connection created.

Service: https://www.k-inventory.com
Terms of use: https://www.k-inventory.com/en/general-terms-condition-sale
Privacy policy: https://www.k-inventory.com/en/privacy-policy

== Changelog ==

= 1.0.2 =
* New picking tag, and the description explains how your team picks the orders. No change in how the plugin works.

= 1.0.1 =
* New name, tags and short description that put order picking forward. No change in how the plugin works.

= 1.0.0 =
* First release: one-click connection, orders sent for picking, products synchronized with stock references, picking status in the order notes, orders completed once shipped.
