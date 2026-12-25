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

== Changelog ==

= 0.1.0 =
* In development.
* Log each webhook delivery: host, path, code, duration and result; bodies only for topics switched on.
