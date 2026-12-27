=== Kodewrights Carrier Dispatch for WooCommerce ===
Contributors: kodewrights
Tags: woocommerce, shipping, shipping label, cash on delivery, saudi arabia
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Ship an order with your own carrier account from the order page: send it, print the label, follow its status.

== Description ==

This plugin adds a ShipFlow box to the WooCommerce order page. From there you can:

* choose the carrier's city, with the closest name suggested,
* see which of your carrier accounts covers the city,
* send the order once, with the cash on delivery amount already filled in,
* print the label,
* follow the status, and cancel,
* send up to 100 selected orders at once from the orders list, to the carrier you choose,
* send each order automatically when it becomes Processing, with the carrier you choose,
* print the labels of up to 25 orders as one PDF,
* see the orders whose shipments need you, and mark them handled.

The customer sees the tracking number and link on the order page and in the order emails.

Your prices and your contract stay with your carriers: you connect your own carrier accounts in ShipFlow. The store's recipients must be in a country that ShipFlow's carriers serve.

You need a ShipFlow account. ShipFlow is a paid service with its own plans. A sandbox key lets you try the plugin without real shipments.

== External services ==

This plugin works only with ShipFlow (https://shipflow.kodewrights.com), a shipping service by Kodewrights. It sends requests to https://api.shipflow.kodewrights.com, and only after you save an API key.

* When you save the settings: your API key, and this site's address for status updates.
* When you search for a city in the order box: the text you typed, or the order's city.
* When you press Check carriers: the order number, the customer's name, phone, email and address, the product names, SKUs, quantities, prices and weights, the cash on delivery amount, and this site's address, which marks the order's store.
* When you press Send, Cancel or Print label: the shipment's number at ShipFlow.
* When you send orders from the orders list or automatically: a request for your carrier accounts, then for each order what Check carriers and Send send.
* When you print the labels of many orders: their shipments' numbers at ShipFlow.
* Every hour and after each ShipFlow event: the shipments that need you. When you mark one handled: its shipment number.
* While a shipment is open: its number, when ShipFlow reports a change, and once an hour.

ShipFlow passes the shipment to the carrier you choose. Nothing is sent about orders you do not ship with ShipFlow, and nothing is collected about your visitors.

Terms: https://shipflow.kodewrights.com/en/legal/terms
Privacy: https://shipflow.kodewrights.com/en/legal/privacy

== Installation ==

1. Install and activate the plugin. WooCommerce must be active.
2. In ShipFlow, add a carrier account and a sender address.
3. In ShipFlow, open Settings > API keys and make a key with these permissions: shipments:read, shipments:write, documents:read, webhooks:manage. Add carriers:read to send many orders at once or automatically.
4. In WordPress, open WooCommerce > Settings > Shipping > ShipFlow, paste the key and save.

== Frequently Asked Questions ==

= Can I try it without real shipments? =

Yes. Use the key of your ShipFlow sandbox. The box then says "Test mode".

= Does it show shipping prices at checkout? =

No. It ships orders after they are placed. Your shipping zones and prices stay as they are.

= What happens if the connection drops while sending? =

The plugin asks ShipFlow what happened before it sends anything again, so an order is not shipped twice.

== Changelog ==

= 1.0.0 =
* First version.
