=== Billit Invoicing for myDATA ===
Contributors: billitinv
Tags: mydata, woocommerce, invoicing, greece, e-invoice
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Requires Plugins: woocommerce
Stable tag: 1.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Automatic myDATA invoices and receipts for every WooCommerce order, issued through your Billit account. Guided setup, no code.

== Description ==

**Billit Invoicing for myDATA** automatically sends every order to Billit, which
issues the correct myDATA document — receipt or invoice — and transmits it
to the Greek tax authority (AADE). No manual data entry, no second system to
maintain.

**What is myDATA?** myDATA ("my Digital Accounting and Tax Application") is
the official electronic bookkeeping platform of the Greek Independent
Authority for Public Revenue (AADE) — a public government service, not a
brand. Every business in Greece is legally required to transmit its sales
documents (receipts and invoices) to myDATA. This plugin is developed by
Billit and is not affiliated with or endorsed by AADE.

**Who is this for?** This plugin is useful only to businesses in Greece that
must report to myDATA. Because its audience is Greek, the merchant-facing
text in the plugin — and Billit's terms and privacy policy — are written in
Greek.

= Connecting is one click; setup is a few more steps =

Connecting the store is automatic: click "Σύνδεση με Billit" ("Connect with
Billit") in the plugin settings, approve the connection from your Billit
account, and you land back already connected. No API keys to copy, no code.

Connecting is only the first step. The documents are issued by your Billit
account, so that account has to be set up before real orders go through:
a myDATA connection, the document types, and the default myDATA
classifications. The Installation section below lists every step, and the
status card in the plugin shows which ones are still missing.

= Setup status at a glance =

After you connect, the settings screen shows a status card: whether a myDATA
channel is active, whether both document types (receipt and invoice) exist,
GSIS credentials for VAT-number autofill, and the default myDATA
classification mapping. Each unmet item links straight to the Billit page
that fixes it. A newly connected store starts in test mode: documents are
created, nothing is transmitted to myDATA. You switch test mode off in
Billit when you are ready to go live.

= Orders are never silently lost =

If something can't be verified (e.g. a VAT number, a product, an amount),
the order isn't lost or silently failed: a draft document is created in
Billit, you get a notification email, and the order shows "Πρόχειρο —
χρειάζεται έλεγχο" ("Draft — needs review") with a direct link to finish
it.

= What it automates =

* Receipt or invoice depending on the customer's choice at checkout, with
  the ΑΦΜ (VAT number) / ΔΟΥ (tax office) / company name / activity fields.
* Autofill of company details from the VAT number at checkout (never blocks
  checkout completion if the lookup is slow or fails).
* MARK and a document link on the order screen, with a "check status"
  button.
* Product sync to Billit whenever you save a product.

= What you need =

* An active WooCommerce 8.9+ install.
* A Billit account (free to create during setup; issuing documents is a
  paid service).
* In that Billit account: a myDATA connection (your own AADE credentials or
  a certified provider), one receipt and one invoice document type, and the
  default myDATA classifications. Your accountant can tell you which
  classifications and which myDATA route apply to your business.
* Optional: GSIS credentials, for the VAT-number autofill at checkout.
* Optional: OSS enabled in Billit, if you sell to consumers in other EU
  countries under the OSS scheme.

== External services ==

This plugin connects your store to **Billit** (https://billit.io), a
third-party invoicing service, to issue myDATA documents for your
WooCommerce orders and transmit them to the Greek tax authority (AADE). The
plugin is free; issuing documents requires a Billit account (a paid
service). Nothing is sent anywhere until you connect your store to Billit.

= What is sent, and when =

When an order reaches the status you configure (e.g. "Completed"), the
plugin sends that order to Billit so Billit can issue the document. The data
sent includes: the order number, totals and line items, and the customer's
name, billing/shipping address, email and phone. For a business invoice it
also sends the VAT number (ΑΦΜ), tax office (ΔΟΥ), company name and activity.

If you enable the optional checkout VAT-number autofill, the ΑΦΜ typed at
checkout is sent to Billit to look up the public Greek business registry
(via GSIS/AADE) and fill in the company details.

The plugin also periodically fetches, from Billit, the status of your
account setup and of documents already issued. No data is sent to any
service other than Billit.

= Terms and privacy =

By connecting your store you agree to Billit's terms, and your and your
customers' data is processed by Billit as described in its privacy policy.
Please review both before connecting:

* Billit Terms of Use (in Greek): https://billit.io/terms
* Billit Privacy Policy (in Greek): https://billit.io/privacy

== Installation ==

1. Upload and activate the plugin like any other WordPress plugin.
2. Go to **WooCommerce › Ρυθμίσεις › Billit** (WooCommerce › Settings ›
   Billit).
3. Click **"Σύνδεση με Billit"** ("Connect with Billit") and approve the
   connection in Billit.
4. Check the "Κατάσταση εγκατάστασης Billit" (Billit setup status) card.
   Each row that isn't green is a setup step still to do in Billit, and
   links to the Billit page for it:
   * myDATA: connect a myDATA channel (required).
   * Τύποι παραστατικών: create one receipt (ΑΛΠ) and one invoice
     (Τιμολόγιο Πώλησης) document type (required).
   * Αντιστοίχιση myDATA: set the default myDATA classifications
     (recommended; without them documents can fail at transmission).
   * GSIS: add your GSIS credentials for the VAT-number autofill (optional).
   * OSS: enable it only if you sell under the OSS scheme (optional).
5. Choose when documents are issued: "Αποστολή παραστατικών όταν η
   παραγγελία είναι" (Send invoices when order is) — "Ολοκληρωμένη"
   (Completed, the default) or "Σε επεξεργασία" (Processing).
6. If you offer cash on delivery, open the store in Billit (the WooCommerce
   page, "Επεξεργασία") and fill in "Προϊόν Billit για χρέωση
   αντικαταβολής (ID)". Without it, an order with a COD fee becomes a draft.
7. Place two or three test orders. The store is in test mode
   ("Δοκιμαστική λειτουργία"), so the documents are created in Billit but
   not transmitted to myDATA. Check that they look right.
8. Go live: on the same store page in Billit, untick "Δοκιμαστική
   λειτουργία" and save. From then on, every order that reaches the status
   you chose is issued and transmitted automatically.

== Frequently Asked Questions ==

= Do I need a Billit account? =

Yes, but you can create one for free while connecting if you don't already
have one. Documents are issued through your Billit account.

= How do I connect my store? =

In the plugin settings, click "Σύνδεση με Billit" ("Connect with Billit")
and approve from your Billit account — no values are copied by hand. If
your site isn't reachable from Billit (e.g. local development, basic auth),
there is a manual token/secret connection on the same page.

= Why are my documents not transmitted to myDATA? =

Most often because the store is still in test mode. Every newly connected
store starts in test mode ("Δοκιμαστική λειτουργία"): documents are created
in Billit but not transmitted, and the status card in the plugin shows a
notice. Untick it on the store's page in Billit when you are ready to go
live. The other common reason is a row on the status card that isn't green
yet, such as a missing myDATA connection.

= Is there a sandbox for testing? =

There is no separate sandbox. Test mode does that job: connect a test store
and leave "Δοκιμαστική λειτουργία" on. Documents are created but nothing is
transmitted to myDATA. Note that test documents take normal numbers in
their series, so it is best to test in a Billit account that is not yet
used for real invoicing.

= What happens if a document fails? =

There are two different cases. If the order never reaches Billit (a network
problem), the plugin retries automatically (after 1 min, 5 min, 30 min, 2 h
and 12 h) and shows a "Retry" button if needed. If the order reaches Billit
but something can't be verified (e.g. the VAT number), it isn't lost: a
draft document is created, you get an email, and the order shows "Πρόχειρο —
χρειάζεται έλεγχο" ("Draft — needs review") with a link to finish it in
Billit.

= Does it support cash on delivery (COD)? =

Yes, the COD fee is added as a separate line on the document, once you
have set "Προϊόν Billit για χρέωση αντικαταβολής (ID)" on the store's page
in Billit. Until you do, an order with a COD fee is created as a draft for
you to review. For a cancellation or refund, the credit note is issued
manually from your Billit account.

= Does it work with the new block-based checkout? =

Yes, the VAT number / tax office / company name / activity fields work in
both the block-based and the classic checkout. In v1 the fields are always
shown in the block checkout (they are not shown or hidden depending on the
document type).

= What about my existing documents? =

v1 does not import past orders — it covers orders from the moment you
connect onwards.

== Screenshots ==

1. The "Billit" settings tab under WooCommerce › Settings.
2. The connection (approve) screen in Billit.
3. The VAT number / tax office / company name / activity fields at
   checkout, autofilled from the VAT number.
4. The Billit status box on an order (MARK, document link, Retry / check
   status).
5. The Billit status column in the orders list.

== Changelog ==

= 1.0.1 =
* The Greek text on the settings screen and the setup status card now
  addresses the merchant in the polite plural.

= 1.0.0 =
* First release: one-click connection, automatic receipts and invoices, VAT
  number autofill at checkout, product sync, setup status card, drafts
  instead of lost orders.

== Upgrade Notice ==

= 1.0.1 =
Wording-only update of the Greek admin text. No functional changes.

= 1.0.0 =
First release.
