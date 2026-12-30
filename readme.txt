=== Performant Webhook Log ===
Contributors: performantweb
Tags: webhook log, woocommerce webhooks, webhook, log, debug
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Requires Plugins: woocommerce
WC requires at least: 11.2
WC tested up to: 11.4
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See every webhook your WooCommerce store sends: where, the answer, how long, and a safe resend. Message bodies are kept only if you switch them on.

== Description ==

Performant Webhook Log is a webhook delivery log for WooCommerce. A WooCommerce webhook failed again and again can end up disabled, and WooCommerce says nothing about why. This plugin keeps a log of every delivery, shows the cause and the fix, and lets you resend webhook deliveries safely.

= What is logged =

For each webhook WooCommerce sends: the time, the webhook, its topic, the destination host and path (never the query string), the response code, how long it took, and the result. Message bodies are stored only for the topics you switch on.

= Incoming calls =

The plugin also logs calls your site receives, at known paths only: WooCommerce's own callback paths and the paths you add in WooCommerce → Webhook Log → Settings → Incoming paths. For each call it stores the time, the method, the path, the response code and how long it took. It never stores the caller's address, headers or message, and it never changes the answer your site gives. Calls to other paths are not logged. The Settings tab lists the paths that are watched, and the Incoming tab says that only known paths are logged.

= Features =

* The log of every WooCommerce webhook delivery: time, webhook, topic, host and path, code, duration and result.
* Filters by webhook, result (delivered, failed or disabled) and date.
* A detail view with the likely cause and how to fix it.
* A notice on the log screen when WooCommerce switches a webhook off.
* Message bodies are off by default. Switch them on per topic. They are cut to 8 KB, masked, and cleared after 7 days.
* Send again for one delivery, with a warning when it may be a duplicate.
* An Incoming tab: calls to known paths and to the paths you add, with filters, a detail view and delete.
* Retention of 7, 30 or 90 days, and never more than the newest 10,000 deliveries.
* WordPress's personal-data export and erase tools cover stored bodies.
* WP-CLI: `wp performant-webhook-log list` and `purge`.
* Copy diagnostics, for support, from the Log tab or from Site Health.

== Frequently Asked Questions ==

= Why did WooCommerce switch off my webhook? =

WooCommerce switches a webhook off after repeated failed deliveries, and the log screen shows a notice such as "WooCommerce switched off <name> after <n> failed deliveries. Last answer: <code>." Fix the receiver, then set the webhook to Active in WooCommerce → Settings → Advanced → Webhooks. A webhook disabled this way stays off until you set it to Active.

= What does "This webhook is paused in WooCommerce" mean? =

The webhook is paused, so the send is refused with "This webhook is paused in WooCommerce. Set it to Active there to send again." Set it to Active in WooCommerce, then send again. A disabled webhook shows "This webhook is disabled in WooCommerce. Set it to Active there to send again." and is fixed the same way.

= What does "Already sent just now" mean? =

You asked to send a delivery again that was sent a moment ago, so the plugin waits. Try again after a short while.

= What does "That order no longer exists" mean? =

The record the webhook is about has been deleted, so there is nothing to send. The same sentence is shown for a product, a customer or a coupon ("That product no longer exists", "That customer no longer exists", "That coupon no longer exists").

= What does "Not stored: bodies are off for this topic" mean? =

Message bodies are off by default. The body was not kept because the topic is switched off. Switch it on in the plugin's settings to store bodies for that topic. Bodies that were off when a delivery was sent, or that were cleared after 7 days, show "Not stored: bodies were off when this was sent, or were cleared after 7 days."

= What does "WooCommerce is not active, so no webhooks are being sent or logged." mean? =

WooCommerce is deactivated, so WooCommerce sends no webhooks and the plugin logs none. The log is kept and nothing is deleted. Activate WooCommerce to resume.

= Does it log incoming webhooks? =

Known paths only: calls to other paths are not logged. It logs calls to WooCommerce's own callback paths and to the paths you add under Settings → Incoming paths, with the time, method, path, response code and duration. Headers, the message and the caller's address are never stored.

= Does it send my data anywhere? =

No. The plugin makes no outside requests of its own. Only "Send again", which you press and confirm, causes a request, and it goes to the address you set for that webhook in WooCommerce.

= How long is the log kept? =

30 days by default (you can pick 7, 30 or 90), and never more than the newest 10,000 deliveries. Stored message bodies are cleared after 7 days.

= Does it work with WordPress's privacy tools? =

Yes. Tools > Export Personal Data lists the deliveries whose stored body holds the person's email address, and Tools > Erase Personal Data clears those bodies (the rows stay; they hold no personal data without a body). Email addresses are masked before a body is saved, so a match is rare. The plugin also suggests text for your privacy policy.

== External services ==

This plugin makes no outside requests of its own. When you press Send again, WooCommerce sends that webhook to the address you set for it.

== Changelog ==

= 0.1.0 =
* First release.
* Log each WooCommerce webhook delivery: time, webhook, topic, destination host and path, response code, duration and result. The test ping WooCommerce sends when a webhook is created is logged as topic "ping".
* Message bodies are off by default. Switch them on per topic. Stored bodies are cut to 8 KB, masked and cleared after 7 days.
* Log tab: filter by webhook, result and date; open an entry for its likely cause and how to fix it; delete entries.
* Send again on an entry, after a confirm that warns of duplicates. It shows the result, or why it cannot be sent.
* A notice on the log screen when WooCommerce switches a webhook off, with Dismiss.
* Incoming tab: calls to WooCommerce's known callback paths and to paths you add in Settings (up to 20, exact paths). Each call records the time, method, path, response code and duration. Headers, bodies and the caller's address are never stored.
* Retention of 7, 30 or 90 days, with a nightly clean-up. The log never keeps more than 10,000 entries.
* Copy diagnostics for support, from the Log tab or from Site Health.
* WordPress's personal-data export and erase tools cover stored bodies, and the plugin suggests privacy-policy text.
* WP-CLI: `wp performant-webhook-log list` (the screen's filters) and `purge` (runs the clean-up now).
