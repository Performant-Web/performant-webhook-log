=== Performant Webhook Log ===
Tags: webhook log, woocommerce webhooks, webhook, log, debug
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See every webhook your WooCommerce store sends: where, the answer, how long, and a safe resend. Message bodies are kept only if you switch them on.

== Description ==

Performant Webhook Log is in development and not yet released.

= What is logged =

For each webhook WooCommerce sends: the time, the webhook, its topic, the destination host and path (never the query string), the response code, how long it took, and the result. Message bodies are stored only for the topics you switch on.

== Frequently Asked Questions ==

= How long is the log kept? =

30 days by default (you can pick 7, 30 or 90), and never more than the newest 10,000 deliveries. Stored message bodies are cleared after 7 days.

= Does it work with WordPress's privacy tools? =

Yes. Tools > Export Personal Data lists the deliveries whose stored body holds the person's email address, and Tools > Erase Personal Data clears those bodies (the rows stay; they hold no personal data without a body). Email addresses are masked before a body is saved, so a match is rare. The plugin also suggests text for your privacy policy.

== Changelog ==

= 0.1.0 =
* In development.
* Privacy: a personal-data exporter and eraser for stored bodies, matched by email address, and suggested privacy-policy text.
* Log each webhook delivery: host, path, code, duration and result; bodies only for topics switched on.
* Log WooCommerce's test ping when a webhook is created, as topic "ping".
* Nightly clean-up by age, row cap and 7-day bodies.
* WP-CLI: `wp performant-webhook-log list` (the screen's filters) and `purge` (runs the clean-up now).
* A notice on our screen when WooCommerce switches a webhook off, with Dismiss.
* "Send again" on an entry's detail view, after a confirm that warns of duplicates; shows the result or why it cannot be sent.
