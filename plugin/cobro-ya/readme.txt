=== Cobro Ya - CoDi payments with pey ===
Tags: codi, payments, woocommerce, mexico, pey
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.4.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Accept CoDi payments in WooCommerce through pey. The money goes straight to your pey account.

== Description ==

Cobro Ya adds CoDi (Banxico) as a payment method in WooCommerce, using the pey API.

* **QR code on screen**: the customer scans it with their bank app.
* **Payment request to the phone**: the customer accepts it in their bank app.
* **pey payment page**: CoDi plus cards, Apple Pay and Google Pay when enabled in pey.
* Offer several methods and let the customer choose at checkout. If the phone request does not arrive, the customer can switch to a QR code for the same order.
* Live payment status on the order received page; the order is marked as paid automatically.
* Works with the classic and the block-based checkout, and with High-Performance Order Storage.
* Each store uses its own pey API key. The key is stored encrypted in the Cobro Ya backend and never saved in WordPress.

== Installation ==

1. Upload the plugin and activate it.
2. Go to Settings → Cobro Ya, paste your live pey API key and click Connect.
3. Copy the webhook URL shown, set it on your API key in portal.pey.mx, and paste the webhook signing secret (whsec_...) back in Cobro Ya.
4. Enable CoDi in WooCommerce → Settings → Payments. The store currency must be MXN.

== Frequently Asked Questions ==

= Does Cobro Ya refund payments? =

No. pey does not offer a refunds API yet, so refunds are made manually from your bank or the pey portal.

= What happens if the customer does not pay in time? =

The payment panel offers to generate a new code for the same order. If nobody pays, Cobro Ya confirms with pey that no payment arrived and cancels the order about ten minutes after the code expired, so WooCommerce puts its items back in stock. Use the `cobro_ya_cancel_expired_order` filter to keep those orders pending instead.

= What happens if a customer pays the same QR twice? =

A CoDi QR can be paid more than once until it expires. Cobro Ya records every payment and adds a note to the order so you can refund the extra amount.

== External services ==

This plugin sends order data (order id, amount, concept and, for phone payments, the customer's phone number) to the Cobro Ya backend, which creates the charge with pey (https://pey.mx). Your pey API key is sent once, when you connect the store.

== Changelog ==

= 0.4.2 =
* Split payment: the customer types the number of people, from 2 to 50, with at least one cent each.

= 0.4.1 =
* The deposit page shows the link to pay the rest, and each part opens in a new tab.

= 0.4.0 =
* Split payment: the customer divides the total among 2 to 6 people, each with their own link and CoDi code.
* Deposits: the customer pays a percentage now and the rest later from a link.
* Refund guide in the order: the account that paid, read from pey and not stored, and a record of your SPEI transfer.
* Fix: two partial payments of the same QR code were added up twice.

= 0.3.0 =
* [cobro_ya monto="150" concepto="Donation"] shortcode: a "Pay with CoDi" button (QR code or pey payment page) on any page, without WooCommerce. Payments are listed in CoDi payments.
* "CoDi payment" box on the order screen: status, method, amount received, deadline, attempts and pey transactions.
* CoDi transactions page: the pey transactions of the site, with a link to each order or payment. It is in the WooCommerce menu or, without WooCommerce, in CoDi payments.

= 0.2.0 =
* The store can offer several payment methods; the customer chooses at checkout. QR code and phone request are offered by default.
* "Didn't get it? Show a QR code" button for customers waiting for a phone request.
* The phone field is prefilled with the billing phone.

= 0.1.0 =
* First version: QR, phone payment request and payment page; classic and block checkout.
