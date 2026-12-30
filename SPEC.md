# SPEC: Performant Webhook Log

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-webhook-log` (free on WordPress.org when checked 2026-12-25: the plugin URL redirects to search; recheck before submission) |
| Status | approved 2026-12-25 |
| Category | site-health-performance (WooCommerce first) |
| Last updated | 2026-12-28 (release text checked against the code, #108; v0.2 ships in 0.1.0) |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`); WooCommerce: the floor in that file |
| Research | factory `research/performant-webhook-log.md` (figures of 2026-12-25) |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfwhlog_` (options, hooks, table); REST `performant-webhook-log/v1`; namespace `Performant\WebhookLog`; CLI `wp performant-webhook-log` |

## 1. One-liner

See every webhook your WooCommerce store sends: where, the answer, how long, and a safe resend. Message bodies are kept only if you switch them on.

## 2. The problem and who has it

A WooCommerce store sends orders, customers and products to outside systems (an ERP, a CRM, an automation service) by webhook. When the receiver stops answering, WooCommerce counts the failures and, after the limit, switches the webhook off (§3, P1). The owner sees a webhook list with a status, not what was sent, what came back, or when it stopped.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Shop owner or manager | Know that orders reach the ERP or CRM, and be told when they stop | Opens one screen and sees today's deliveries, which failed, and why |
| Developer or agency | Find out why a receiver says it got nothing | Sees the topic, host, response code and time of each delivery, and sends one again |

## 3. Evidence: the pains we fix

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | A webhook is switched off after repeated failures and nothing says so. WooCommerce's code counts consecutive failures, sets the webhook to disabled past the limit (default 5, filter `woocommerce_max_webhook_delivery_failures`) and fires `woocommerce_webhook_disabled_due_delivery_failures` | [`class-wc-webhook.php`](https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/includes/class-wc-webhook.php), read 2026-12-25 | A list of deliveries with the answer, and a notice on our screen when a webhook is disabled (F4) |
| P2 | "Useless for most purposes unless you buy pro" ("$40 per site ... for basic webhook logic"): the basics held back for payment | [WP Webhooks reviews](https://wordpress.org/support/plugin/wp-webhooks/reviews/), read 2026-12-25 (research file) | Log, view and outgoing resend are all free (§7) |
| P3 | "This will bloat your SQL Database" ("22 million rows"): an unbounded body log breaks sites | [WP REST API Log reviews](https://wordpress.org/support/plugin/wp-rest-api-log/reviews/), read 2026-12-25 (research file) | No bodies by default, a body size cap, short retention and a row cap (§9, F6) |
| P4 | Core keeps delivery text only in its general log (source `webhooks-delivery`), with no list and no answer per delivery | `class-wc-webhook.php`, same read | One screen of deliveries, filterable by webhook and result (F2, F3) |

Demand for a log is unmeasured; forum threads were not collected (§15, 1).

## 4. Competitors and our angle

Figures from the WordPress.org API, 2026-12-25. None of these is a log you open after "my ERP did not get the order".

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [WP Webhooks](https://wordpress.org/plugins/wp-webhooks/) | 20,000+ | 2026-12-21 | 4.7 (55) | Sends and receives webhooks | A review says the useful part needs the paid version (plugin page not read) |
| [Bit Integrations](https://wordpress.org/plugins/bit-integrations/) | 20,000+ | 2026-12-22 | 4.9 (160) | Form-to-service automation, webhooks included | Not a log |
| [API Request Monitor](https://wordpress.org/plugins/kaiizen-api-request-monitor/) | 10+ | 2026-12-09 | 5.0 (1) | Logs REST calls, outgoing HTTP and webhooks | Tiny; nothing proven |
| [WP REST API Log](https://wordpress.org/plugins/wp-rest-api-log/) | 5,000+ | 2026-09-25 | 3.6 (24) | Logs incoming REST calls and responses | Reviews report a huge table (P3) |

**Our angle in one sentence:** a log made for one question, "did my webhook arrive?", that is free, keeps no personal data unless you ask, and never grows without bound.

**Parity with the closest competitor's free version.** There is no closest like-for-like: the senders above are not logs, and API Request Monitor (the nearest log, read from its listing only, 2026-12-25) logs requests and webhooks. Rows below are what it and WP REST API Log list.

| Their free version | Ours (v0.1 / later / not doing) | Where |
| --- | --- | --- |
| Log of outgoing HTTP and webhook requests | v0.1: outgoing WooCommerce webhook deliveries only | F1, F2 |
| Log of incoming REST calls and responses | v0.2: a short list of known callback paths plus owner-added paths | §7 |
| Request and response bodies | v0.1, off by default, per topic | F5 |
| View one entry | v0.1 | F3 |
| Resend | v0.1, outgoing, one at a time | F7 |
| Logging of any other plugin's outgoing requests | not doing: the Outbound Request Log tab of Circuit Breaker sees requests at host level | §7 |
| Log of incoming REST calls: choose which paths | **v0.2**: owner-added paths beside the known list | F12 |
| Filter and view one incoming call | **v0.2** | F11 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | webhook log |
| Tags (up to 5) | webhook log, woocommerce webhooks, webhook, log, debug |
| Other phrases for the readme | WooCommerce webhook failed, webhook delivery log, webhook disabled, resend webhook |

How these were chosen: from the research file's searches (webhook log, webhooks logs, outgoing webhook, woocommerce webhook) and WooCommerce's own words. Search volumes not measured (§15, 2).

## 6. Must never

On top of STANDARDS.md §1.

1. **Never store a header** outside the allow-list: `Content-Type`, `X-WC-Webhook-Topic`, `X-WC-Webhook-Event`, `X-WC-Webhook-Resource`, `X-WC-Webhook-ID`, `X-WC-Webhook-Delivery-ID`. Never store a signature, token, cookie or `Authorization` header, in a request or a response.
2. **Never store a body** unless the owner turned bodies on for that topic. Off for every topic by default.
3. **Never store a secret in a body or a URL**: URL query strings are removed before storing; the webhook's secret is never read.
4. **Never send data anywhere.** The only outside request the plugin can cause is a resend the owner pressed (F7), to the webhook's own delivery URL.
5. **Never resend by itself**: no retry, no schedule, no bulk resend.
6. **Never slow a page load**: +0 queries and 0 bytes of our code on the front end and on admin pages other than ours (§10).
7. **Never change a delivery**: the log only reads; a failure in logging is swallowed and never changes WooCommerce's delivery or its failure count.
8. **Never keep rows past the retention or the row cap**, and never offer "keep forever" (STANDARDS N8).

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Log of outgoing WooCommerce webhook deliveries (`woocommerce_webhook_delivery`): time, webhook, topic, destination host, response code, duration, result | yes |
| List screen: search, filters (webhook, result, date), paging, delete | yes |
| Detail view with cause and fix for a failure | yes |
| Notice on our screen when WooCommerce disables a webhook | yes |
| Bodies, off by default, per topic; truncated and masked | yes |
| Resend one outgoing delivery, with a confirm that warns of duplicates | yes |
| Retention (30 days default) and row cap (10,000) | yes |
| Privacy exporter, eraser and policy text (CORE C13) | yes |
| Incoming calls to known paths and owner-added paths | v0.2, shipped in 0.1.0 (see "v0.2 scope" below; §15, 3) |
| Delivery by other plugins (`http_api_debug` heuristics) | no. `http_api_debug` is used only to log WooCommerce's own ping (§9) |
| Email or chat alerts | no |

**Not doing (v1), and why:** any claim to see all incoming calls (no standard hook exists, so a log would mislead); other plugins' webhooks (heuristic, not nameable); editing a webhook (WooCommerce's screen does that); bulk resend (a duplicate-order risk at scale); AI features (STANDARDS N5).

**v0.2, to be specced separately:** incoming calls to a short list of known callback paths (WooCommerce's REST routes and `wc-api` callbacks) plus paths the owner adds, wrapped so a log failure never changes the response, always labelled "known paths only".

### v0.2 scope (written 2026-12-26)

Built from the lines above that say later or v0.2. Anything that would send data off the site, add a dependency, store new personal data, delete or migrate data, change uninstall or move a feature between free and Pro is not here; it is raised in the pull request for the maintainers.

| Capability | In v0.2 |
| --- | --- |
| Log of incoming calls to a short list of known callback paths (WooCommerce's REST routes and `wc-api` callbacks): time, method, path, response code, duration, result. No bodies, no headers, no query string, no client address | **v0.2**, F10 |
| An "Incoming" tab: list, filters (path, result, date), one-call view, delete, always labelled "known paths only" | **v0.2**, F11 |
| Paths the owner adds, in Settings, with a cap of 20 | **v0.2**, F12 |
| Retention, the row cap and the nightly clean-up cover incoming rows; incoming rows go first when the cap is reached | **v0.2**, F13 |
| Bodies of incoming calls | no, not in v0.2 (new personal data; raised for the maintainers) |
| Resend of an incoming call | no (it was never ours to send, Must never 4 and 5) |

## 8. User flows and acceptance criteria

1. **F1. Capture a delivery:** WooCommerce delivers a webhook → one row is written.
   - [ ] Given an active webhook for `order.created`, when WooCommerce delivers it and the receiver answers 200, then one row exists with topic `order.created`, the destination host, code 200, a duration in ms and result "Delivered (200)".
   - [ ] Given the receiver answers 500, then the row's result is "Failed (500)" and it carries a cause and fix (F3).
   - [ ] Given a timeout or DNS error, then the row has no code, the result is "Failed" and the cause is WooCommerce's error text, truncated to 200 characters.
   - [ ] Given the delivery URL is `https://erp.example.com/hook?key=abc`, then only the host `erp.example.com` and the path are stored; `key=abc` is not.
   - [ ] Given logging throws, then the delivery and its failure count are unchanged and no PHP error shows.
   - [ ] Given a webhook delivered by WooCommerce's ping on creation, then it is logged with topic "ping".

2. **F2. Read the list:** Opens WooCommerce → Webhook Log.
   - [ ] Given 30 rows, 3 failed, when the owner opens the screen, then 25 rows show newest first, a count "3 failed in the last 24 hours" shows above them, and a page control shows.
   - [ ] Given a filter "Failed" and webhook "ERP orders", then only those rows show and the filter is in the URL.
   - [ ] Given no rows, then the screen says what is logged, that nothing has been sent yet, and links to WooCommerce's webhook list.
   - [ ] Given a user without `manage_woocommerce`, then the screen and its REST routes answer 403.
   - [ ] Given WooCommerce is not active, then the screen says so and nothing else runs.

3. **F3. Open one delivery:** Click a row.
   - [ ] Given a failed row with code 410, then the view shows time, webhook name and status, topic, host, code, duration, and a cause and fix in plain words, with a "Learn more" link (design-guidance 14).
   - [ ] Given a row from a webhook since deleted, then the view shows the stored name and "deleted", and resend is not offered.
   - [ ] Given bodies were off when the row was written, then the view says "Not stored: bodies are off for this topic" with the switch link.

4. **F4. Notice when a webhook is disabled.**
   - [ ] Given a webhook fails past the limit and WooCommerce fires `woocommerce_webhook_disabled_due_delivery_failures`, then a row of type "Disabled" is written and our screen shows, until dismissed or the webhook is active again, "WooCommerce switched off <name> after <n> failed deliveries. Last answer: <code>."
   - [ ] Given the owner re-enables it, then the notice disappears on the next view.
   - [ ] Given any other admin screen, then no notice, count or badge appears there (design-guidance 6).

5. **F5. Turn bodies on for a topic.**
   - [ ] Given the Settings tab, then every topic lists "Store bodies" unticked, with a line saying bodies can hold names, addresses and emails.
   - [ ] Given `order.created` ticked and a delivery with a 20 KB body, then the request body is stored cut to the cap (§9) with "(cut)" and the row says so.
   - [ ] Given a stored body with `a@b.com`, a 40-character token-like string and `"card": "4111111111111111"`, then they are stored as `[email]`, `[token]` and `[number]`.
   - [ ] Given a response body, then it is stored under the same rules, up to the same cap.
   - [ ] Given the box is unticked again, then new rows keep no body; existing bodies stay until their 7 days pass, or the owner presses "Delete stored bodies now".

6. **F6. Retention and cap.**
   - [ ] Given retention 30 days, when the nightly clean-up runs, then rows older than 30 days are deleted and bodies older than 7 days are cleared from rows that stay.
   - [ ] Given 10,001 rows, then the oldest is deleted by the next write or clean-up and the total never stays above 10,000.
   - [ ] Given the owner picks 7, 30 or 90 days, then it applies at the next clean-up.
   - [ ] Given 500 rows to delete, then the clean-up runs in batches of 500 inside its time limit (§10).

7. **F7. Resend one delivery.**
   - [ ] Given a row of a webhook that still exists and is active, when the owner presses "Send again", then a confirm says: "This sends this webhook again to <host>. If the receiver already got it, it may create a duplicate, such as a second order." and nothing is sent until confirmed.
   - [ ] Given confirmed, then WooCommerce's own delivery runs for that webhook and the same resource, the new row is marked "Resend" with the original's id, and the screen shows its result.
   - [ ] Given the resend, then the payload is built by WooCommerce from the resource's current state, and the view says so ("sent with today's data, not the stored copy").
   - [ ] Given a webhook that is paused or disabled, then "Send again" is not offered and the view says why.
   - [ ] Given a second press within 10 seconds for the same row, then it is refused with "Already sent just now".
   - [ ] Given a row older than the resource (the order was deleted), then the resend reports "That order no longer exists" and sends nothing.
   - [ ] Given a request without a valid nonce or without `manage_woocommerce`, then it is refused with 403 and nothing is sent.
   - [ ] Given a resend, then it is not resent by any schedule and failure of a resend counts toward WooCommerce's limit exactly as WooCommerce counts it (the view says so).

8. **F8. Privacy export and erase.**
   - [ ] Given a person's email address, then the exporter lists rows whose stored body (if any) holds it, and the eraser clears the stored bodies of those rows; rows without bodies hold no personal data and stay.
   - [ ] Given no match, then both report nothing found.
   - [ ] Then the suggested policy text names what is logged, the retention and that bodies are off by default.

9. **F9. Uninstall.**
   - [ ] Given "Keep the log and settings when the plugin is deleted" unticked, when the plugin is deleted, then the table, options and scheduled events are removed; ticked, they stay. Deactivating removes no data (it removes only the nightly clean-up schedule, which activation adds back, §14).

### v0.2 flows

10. **F10. Capture an incoming call on a known path (v0.2):** a request reaches a known path → one row is written after the response is decided.
   - [ ] Given a request to a known path that answers 200, then one row exists with direction "incoming", the method, the path, code 200, a duration in ms and result "Answered (200)".
   - [ ] Given the request answers 401 or 500, then the row's result is "Failed (<code>)" and it carries a cause and fix from `Diagnosis\CauseMap` (F3).
   - [ ] Given the request is `/path?key=abc` with an `Authorization` header and a body, then only the path is stored; the query string, every header, the body and the client address are not (Must never 1 to 3).
   - [ ] Given a request to a path that is neither known nor owner-added, then nothing is written and no work beyond the path check is done.
   - [ ] Given logging throws, then the response the caller gets is unchanged and no PHP error shows (Must never 7).
   - [ ] Given a front-end page that is not a known path, then +0 queries and 0 bytes of our code (Must never 6).

11. **F11. Read incoming calls (v0.2):** WooCommerce → Webhook Log → Incoming.
   - [ ] Given 30 incoming rows, 3 failed, then 25 show newest first, "3 failed in the last 24 hours" shows above them, and the tab says "Known paths only: calls to other paths are not logged".
   - [ ] Given a filter path and "Failed", then only those rows show and the filter is in the URL.
   - [ ] Given no rows, then the tab says which paths are watched, that nothing has arrived yet, and links to Settings.
   - [ ] Given a click on a row, then the view shows time, method, path, code, duration, and cause and fix; it says "Not stored: bodies and headers of incoming calls are never kept".
   - [ ] Given a user without `manage_woocommerce`, then the tab and its routes answer 403; given WooCommerce is not active, then the screen says so (as F2).
   - [ ] Given the owner deletes one row, then it is removed after a nonce check; the rest stay.

12. **F12. Add a path to watch (v0.2):** Settings tab, "Incoming paths".
   - [ ] Given the Settings tab, then the known paths are listed read-only and an input adds one more.
   - [ ] Given `/my-callback/`, then it is stored as a path beginning with `/`, with no query string or host, and calls to it are logged from then on.
   - [ ] Given a full URL, a path with `..`, an empty value, a path already listed, or a 21st path, then it is refused with a plain reason and nothing is saved.
   - [ ] Given the owner removes a path, then new calls to it are not logged; existing rows stay until retention.
   - [ ] Given a user without `manage_woocommerce` or without a nonce, then the change is refused with 403.

13. **F13. Retention and cap for incoming rows (v0.2).**
   - [ ] Given retention 30 days, when the nightly clean-up runs, then incoming rows older than 30 days are deleted with the outgoing rows (F6).
   - [ ] Given 10,001 rows of both kinds, then the oldest incoming row is deleted first; outgoing rows are deleted only when no incoming row is left; the total never stays above 10,000.
   - [ ] Given a busy site with 50,000 incoming calls in a day, then the table never exceeds the cap and outgoing rows stay.
   - [ ] Given the plugin is deleted with "keep" unticked, then incoming rows go with the table and the path option goes with the options (F9, unchanged).

## 9. Design

**Components** (thin plugin, fat core: C6 event log, C13 privacy helpers and C5 job runner come from the core and are not listed):

| # | Component | Job | Depends on |
| --- | --- | --- | --- |
| 1 | `Capture\DeliveryListener` | Hooks `woocommerce_webhook_delivery`; logs WooCommerce's ping (topic `ping`) from `woocommerce_webhook_http_args` and `http_api_debug`, for that one pending ping only; builds a row, never throws | Redactor, Store |
| 2 | `Capture\DisabledListener` | Hooks `woocommerce_webhook_disabled_due_delivery_failures`, writes a "Disabled" row | Store |
| 3 | `Capture\UrlCleaner` | Reduces a URL to scheme, host and path | none |
| 4 | `Capture\Redactor` | Truncates and masks a body; drops non-allow-listed headers | none |
| 5 | `Store\DeliveryTable` | The table: insert, query, delete | C6 conventions |
| 6 | `Store\Retention` | Nightly clean-up by age and row cap; clears old bodies | DeliveryTable, C5 |
| 7 | `Diagnosis\CauseMap` | Maps a code or error text to a cause and a fix | none |
| 8 | `Resend\Resender` | Re-runs WooCommerce's delivery for one webhook and resource, marks the row | DeliveryTable, WooCommerce |
| 9 | `Resend\Guard` | Checks status, rate limit (10 seconds) and existence of the resource | Resender |
| 10 | `Privacy\Registration` | Registers exporter, eraser and policy text | C13, DeliveryTable |
| 11 | `Admin\ListScreen` | The list, filters, detail view and the "disabled" notice (helper `Admin\DisabledNotice`; Dismiss is an `admin-post.php` link with a nonce, not a REST route) | DeliveryTable, CauseMap |
| 12 | `Admin\SettingsTab` | Per-topic body switch, retention, keep-data | Settings |
| 13 | `Settings\Settings` | Reads and writes the options | none |
| 14 | `Rest\Routes` | List, view, delete and resend routes | DeliveryTable, Resender |
| 15 | `Cli\Command` | `wp performant-webhook-log list`, `purge` | DeliveryTable, Retention |
| 16 | `Lifecycle\Installer` | Creates and upgrades the table; uninstall | DeliveryTable |
| 17 | `Incoming\KnownPaths` (v0.2) | Holds the known list and the owner's paths; answers "is this path watched?" with one cheap check and no query | Settings |
| 18 | `Incoming\CallListener` (v0.2) | Wraps a watched request, reads the response code and the time, writes a row; never changes the response, never throws | KnownPaths, Redactor, DeliveryTable |
| 19 | `Admin\IncomingTab` (v0.2) | The Incoming list, its filters and the one-call view | DeliveryTable, CauseMap |
| 20 | `Rest\IncomingRoutes` (v0.2) | Incoming list, view, delete and paths routes | DeliveryTable, KnownPaths |

**Data.** Table `{prefix}perfwhlog_deliveries`:

| Column | Notes |
| --- | --- |
| `id` | bigint, primary key |
| `created_gmt` | datetime; indexed |
| `webhook_id` | bigint; indexed with `created_gmt` |
| `webhook_name` | varchar(200), copy kept for deleted webhooks |
| `topic` | varchar(100); indexed |
| `resource_id` | bigint, for a resend |
| `host` | varchar(255); `path` varchar(255) |
| `code` | smallint, null for no answer |
| `duration_ms` | int |
| `result` | enum-like tinyint: delivered, failed, disabled |
| `error` | varchar(200), truncated |
| `resend_of` | bigint, null unless a resend |
| `headers` | text, allow-listed only |
| `request_body`, `response_body` | mediumtext, null unless bodies are on; each cut to 8 KB |

The 8 KB cap is a starting point from the research; it is measured against real WooCommerce payloads before release (§15, 4). The 10,000-row cap and 30-day retention mirror the Email Log's (its SPEC §9). A row without bodies is 349 bytes (measured 2026-12-30, an `order.created` delivery: the byte lengths of every non-null column as `DeliveryTable` writes it; `PayloadSizeTest` asserts it stays under 1,024).

**v0.2 data.** Same table; the upgrade (§14) adds two columns with `dbDelta` and changes no existing row: `direction` (tinyint, default 0 = outgoing, 1 = incoming; indexed with `created_gmt`) and `method` (varchar(10), null for outgoing). An incoming row uses `path`, `code`, `duration_ms`, `result` (delivered = answered) and `error`; `webhook_id` is 0, `host` is empty, `headers` and both bodies are null. New option `perfwhlog_incoming_paths` (list of up to 20 paths, empty by default), removed on uninstall like the other options (F9).

**v0.2 hooks and REST.** The way to watch a path without changing its response is an open question (§15, 7); no standard hook exists for all incoming calls (§7). Routes, all `manage_woocommerce` and a REST nonce: `GET /incoming`, `GET /incoming/<id>`, `DELETE /incoming/<id>`, `GET /incoming/paths`, `PUT /incoming/paths`. Filter `perfwhlog_known_paths` lets a developer add paths (it can only add, and each value is cleaned as in F12).

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Deliveries | the table above | none | yes, unless "keep" ticked |
| `perfwhlog_bodies` (topics with bodies on) | option | empty list | yes, unless "keep" |
| `perfwhlog_retention_days` | option | 30 (7, 30 or 90) | yes, unless "keep" |
| `perfwhlog_incoming_paths` (v0.2; incoming rows are in the table) | option | empty list | yes, unless "keep" |
| `perfwhlog_keep_data` | option | off | yes |
| `perfwhlog_dismissed_disabled` | option | empty | yes |
| `perfwhlog_db_version` | option | current | yes |
| Nightly clean-up | one scheduled event | on activation | yes |
| Resend windows (`perfwhlog_resend_<row id>`, 10 s) and the clean-up lock | transients | none | yes, always, including expired ones left in the options table |

Masking rules (Redactor), in order: email-like strings → `[email]`; any run of 13 to 19 digits (with spaces or dashes) → `[number]`; any string of 32 or more letters, digits, `-`, `_` or `.` with no spaces → `[token]`; values of keys named `password`, `secret`, `token`, `key`, `authorization`, `card` or `cvv`, at any depth of a JSON body, → `[hidden]`. Masking is best-effort and the settings screen says so; it does not make a body free of personal data (names and addresses remain).

**Hooks and REST.** Listens to `woocommerce_webhook_delivery`, `woocommerce_webhook_disabled_due_delivery_failures`, and for the ping `woocommerce_webhook_http_args` (a filter that returns its arguments unchanged) and `http_api_debug`. The ping's row matches a request to the webhook's delivery URL with the body `webhook_id=<id>`, and stores no body. Filter `perfwhlog_redact` (a developer may add masking) and action `perfwhlog_row_written`. Routes under `performant-webhook-log/v1`, all `manage_woocommerce` and a REST nonce: `GET /deliveries`, `GET /deliveries/<id>`, `DELETE /deliveries/<id>`, `POST /deliveries/<id>/resend`, `DELETE /bodies`, `GET /diagnostics` (the Copy diagnostics text, CORE C8; the button on the Log tab fetches it on click, and Site Health → Info shows the same lines via `debug_information`).

**Admin UI.** One submenu, WooCommerce → Webhook Log, with three tabs: Log, Incoming (v0.2) and Settings. Native tables, WordPress components, no branding. Empty, loading and error states as in F2; a REST failure shows the error text and a retry.

**Component → flows map** (approved with the spec):

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Capture/*` | F1, F4, F5 | shop_manager, administrator |
| `src/Store/*`, `src/Lifecycle/*` | F1, F6, F9 | administrator |
| `src/Diagnosis/*` | F3 | shop_manager |
| `src/Resend/*` | F7 | shop_manager, administrator |
| `src/Privacy/*` | F8 | administrator |
| `src/Admin/*`, `src/Settings/*`, `src/Rest/*` | F2, F3, F4, F5, F7 | shop_manager, administrator, customer (refused) |
| `src/Cli/*` | F6 | administrator |
| `src/Incoming/*` (v0.2) | F10, F12, F13 | shop_manager, administrator |
| `src/Admin/IncomingTab.php`, `src/Rest/IncomingRoutes.php` (v0.2) | F11, F12 | shop_manager, administrator, customer (refused) |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page and other admin pages (active vs inactive) | +0 queries, 0 bytes of our code (PR gate); time recorded, judged nightly | QUALITY.md §5 |
| A webhook delivery (already a background job in Action Scheduler) | at most 1 insert query and 2 ms of our code; with bodies on, at most 1 insert and 5 ms for an 8 KB body. Measured 2026-12-30 (dev stack: PHP in the shared dev image, WooCommerce 11.4.2, PHPUnit): listener median 0.33 ms with bodies off and 0.33 ms with bodies on (an 8 KB request and response body), 0.32 and 0.33 ms on multisite | a test on `woocommerce_webhook_delivery` (`DeliveryCaptureTest::test_budget`) |
| Our log screen | at most 6 queries and 300 ms on 10,000 rows | PHPUnit and the nightly fixture |
| Clean-up | 500 rows per batch, 20 seconds per batch | a test with 10,000 rows |
| An insert past the 10,000-row cap (v0.2) | measured: 1 insert, 1 count and at most 2 deletes (incoming rows first, then outgoing only if none is left) | `DeliveryTableTest`, `IncomingRetentionTest` |
| A request to a watched path (v0.2) | at most 1 insert query and 2 ms of our code; a request to any other path: 0 queries and one in-memory path check (figures are starting points to confirm) | a test on a watched and an unwatched path |
| Incoming tab (v0.2) | at most 6 queries and 300 ms on 10,000 rows | PHPUnit and the nightly fixture |

## 11. Compatibility

- Versions: `research/PRODUCTION_PROFILE.md` floors and matrix; `Requires Plugins: woocommerce`.
- Runs alongside: WooCommerce's own webhook log (source `webhooks-delivery`; no change to it), Action Scheduler, caching and security plugins; Email Log; Circuit Breaker (whose Outbound Request Log sees the same call at host level and stores no body; the two are independent).
- Multisite: each site has its own table and settings; no network screen.
- Block editor, classic editor, shortcodes, widgets: not used.
- WooCommerce: HPOS and block checkout do not matter to this plugin (it reads webhook deliveries, not orders); declare HPOS compatible.
- A nightly job runs the suite against the newest WooCommerce release, because the plugin depends on its webhook hooks and class (§15, 5).

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F4 | PHPUnit + Playwright `disabled-notice` | five failing deliveries disable the webhook; the notice shows only on our screen |
| P2 | Playwright `free-features` | log, view and resend work with no licence code present |
| P3, F6 | PHPUnit `retention` | table never exceeds cap; bodies cleared at 7 days |
| P4, F2 | Playwright `list` | list, filters, empty and no-permission states |
| F1 | PHPUnit `delivery-capture` | 200, 500, timeout, query string removed, logging failure swallowed |
| Must never 1 | PHPUnit `headers-allow-list` | a delivery with `Authorization` and a signature stores neither |
| Must never 2, F5 | PHPUnit `bodies-off` | no body stored by default; stored per topic, cut and masked |
| Must never 3 | PHPUnit `url-cleaner` | query string and credentials in URL dropped |
| Must never 4 | PHPUnit `no-outside-calls` | no HTTP request is made unless the resend route is called |
| Must never 5, F7 | PHPUnit + Playwright `resend` | confirm warns of duplicates; no automatic resend; paused webhook refused; rate limit; nonce and capability |
| Must never 6 | PHPUnit `zero-queries` | +0 queries on a front-end page and another admin page |
| Must never 7 | PHPUnit `swallow-errors` | a thrown error in logging leaves the delivery and failure count unchanged |
| Must never 8 | PHPUnit `retention` | no "keep forever" option exists |
| F3 | PHPUnit `cause-map` | each code class has a cause and fix |
| F8 | PHPUnit `privacy` | exporter, eraser, policy text |
| F9 | PHPUnit `uninstall` | removed or kept per box |
| Nightly | CI `woocommerce-latest` | capture and resend pass against the newest WooCommerce |
| F10 (v0.2) | PHPUnit `incoming-capture` | 200, 401, 500; query string, headers, body and address not stored; unwatched path writes nothing |
| F10, Must never 7 (v0.2) | PHPUnit `incoming-swallow-errors` | a thrown error in logging leaves the response unchanged |
| F10, Must never 6 (v0.2) | PHPUnit `incoming-zero-queries` | +0 queries on a page that is not a watched path |
| F11 (v0.2) | Playwright `incoming-list` | tab, filters, empty, detail, delete and no-permission states |
| F12 (v0.2) | PHPUnit `incoming-paths` | valid path saved; URL, `..`, duplicate, empty and 21st refused; nonce and capability |
| F13 (v0.2) | PHPUnit `incoming-retention` | incoming rows go first at the cap; outgoing rows survive a flood; age clean-up |
| F9 (v0.2) | PHPUnit `uninstall` | the path option and incoming rows are removed or kept per box |

Edge cases: a webhook with no delivery URL; a delivery URL that is an IP or has a port; a very large body; a body that is not JSON; a response that is not text; a webhook deleted after logging; a site with one very busy webhook; multisite; WooCommerce deactivated while rows exist (the screen says so; nothing is deleted).

v0.2 edge cases: a watched path that answers with a redirect; a request with a very long path (cut to 255); a path with encoded characters; a request that never finishes.

## 13. Privacy, security and outside connections

- **External requests:** none by default. The one request the plugin can cause is a resend of a delivery, started by the owner pressing "Send again" and confirming (F7), to the webhook's own delivery URL, through WooCommerce's own delivery. Never telemetry. Readme "External services": "This plugin makes no outside requests of its own. When you press Send again, WooCommerce sends that webhook to the address you set for it."
- **Personal data stored:** none by default: topic, host, path, code and time. With bodies on, a body can hold names, addresses and email addresses, masked as §9 describes and cut to the cap. Kept 7 days (bodies) and 30 days (rows) by default, never past the 10,000-row cap. Registered with WordPress's exporter and eraser (F8) and the policy text.
- **Capability and nonce:** every screen and route needs `manage_woocommerce`; every write needs a nonce. Output escaped; stored bodies are shown as plain text in a `<pre>`, never as HTML. The resend route accepts only a row id, never a URL or a payload.
- **Secrets:** headers are allow-listed (Must never 1); the webhook's secret is never read.

## 14. Install, upgrade, deactivate, uninstall

Install creates the table and schedules the clean-up; nothing else. Upgrade runs `dbDelta` by `perfwhlog_db_version` (database version 2, which adds the v0.2 columns). The first release is 0.1.0, so there is no earlier release to upgrade from. Deactivate removes the schedule and keeps all data; the log is not trimmed while deactivated and the first clean-up runs on reactivation. Uninstall removes the table, options and events unless "keep" is ticked. Going back to an earlier zip, and what each step leaves behind, is in `docs/ROLLBACK.md`.

## 15. Open questions

1. Forum thread counts and wording for P1 were not collected. The maintainers resolve it; no component waits.
2. Search volumes for §5: the maintainers measure with Search Console once a guide is live.
3. Whether incoming webhooks belong in v0.1: this spec said no (smallest version first). **Settled 2026-12-28 (#108):** the built incoming logging ships in the first release, 0.1.0, with the outgoing log; the readme says so.
4. Body cap (8 KB) and the per-write time and size figures in §9 and §10: the developer measures on real WooCommerce payloads before release. **Settled 2026-12-30 (#123):** `PayloadSizeTest` builds each payload with `WC_Webhook::build_payload()` on WooCommerce 11.4.2, JSON-encoded as `deliver()` sends it (`trim( wp_json_encode( $payload ) )`). Request body sizes against the 8,192-byte cap (`Redactor::BODY_CAP`): `order.created` with 1 line item 2,177 bytes; `order.created` with 10 line items 4,757 bytes (both with billing and shipping addresses); `customer.created` 1,039 bytes; `product.created` (simple product) 2,028 bytes. All are under the cap, so it stays at 8 KB. Response bodies depend on the receiver and are not measured. A delivered row without bodies is 349 bytes (§9); the listener's time medians are in §10.
5. Whether WooCommerce's `WC_Webhook::deliver()` can be re-run for one stored resource id and what the current hook arguments are (the research expects `$http_args, $response, $duration, $arg, $webhook_id`). The developer tests this first, in the first milestone, against the floor and the newest WooCommerce; if resend through core's delivery does not work, resend moves to a later version and F7 is cut. **Settled 2026-12-25:** `ResendTest` re-runs `deliver()` for a stored resource id on the dev stack (WooCommerce 11.4.1) and the payload carries the resource's current data; the hook arguments are `$http_args, $response, $duration, $arg, $webhook_id`.
6. Whether core emails the owner when it disables a webhook (not verified): the developer checks; it does not change this spec. **Settled 2026-12-30 (#123):** no. In WooCommerce 11.4.2 `WC_Webhook::failed_delivery()` (`includes/class-wc-webhook.php`) sets the status to `disabled` after more than 5 consecutive failures (filter `woocommerce_max_webhook_delivery_failures`) and fires `woocommerce_webhook_disabled_due_delivery_failures`; no file in the plugin hooks that action, and `includes/class-wc-emails.php` and `includes/emails/` have no email for it (WooCommerce 11.2.0 is the same). The owner is told only by our notice (F4), which is unchanged.
7. (v0.2) Which hook lets us read the response code of a request to a known path without changing the response, for REST routes and for `wc-api` callbacks. The developer tests this first in the v0.2 milestone; if one of the two cannot be done safely, that kind of path is left out and §7 says so. **Settled 2026-12-26:** both kinds can be watched; `IncomingHookProbeTest` proves that the response is identical with and without a read-only callback, also when the callback throws (wrapped in `try`/`catch ( \Throwable )`), for the lab route and callback answering 200, 401 (REST) and 500, on WooCommerce 11.4.1. For REST routes the compared response is code, body and headers. For `wc-api` callbacks it is code and body only: headers sent by `header()` cannot be read under PHPUnit's CLI (`headers_list()` is empty and `xdebug_get_headers()` is not loaded), so the headers claim is not made there; the probe there only filters `status_header` and returns it unchanged.
   - **REST routes:** start time on the `rest_pre_dispatch` filter (return the value unchanged); code and end time on the `rest_post_dispatch` filter at a late priority (WooCommerce's own `send_unauthorized_headers` runs at 50), reading `$response->get_status()` and returning `$response` unchanged. `rest_post_dispatch` runs in `WP_REST_Server::serve_request()` for every answer, errors included (a `WP_Error` has become a response by then).
   - **`wc-api` callbacks:** WooCommerce's handler (`LegacyRestApiStub::parse_legacy_rest_api_request()`, on `parse_request`) fires `woocommerce_api_request` (start time; argument: the lower-cased callback name), sets 200 (a callback is hooked) or 400 with `status_header()`, runs `do_action( 'woocommerce_api_<name>' )` and ends with `die( '-1' )`; no hook runs after the callback. The code is therefore the last `status_header` call (read from the `status_header` filter, returning the header unchanged), and the row is written on `shutdown`, which `die` still runs. A callback that sets the code by `http_response_code()` or `header()` instead is not seen by the filter; at `shutdown` the listener reads `http_response_code()` first and falls back to the filter's code. The `shutdown` step is not run in PHPUnit (it would end the test process); the unit test proves the read-only filter and action, and the listener's own test covers the write. The handler is skipped when the Legacy REST API plugin is active (`WC_Legacy_REST_API_Plugin`), which then serves `wc-api` itself: that case is left unwatched.
8. (v0.2) The exact list of known paths. SPEC.md says only "WooCommerce's REST routes and `wc-api` callbacks"; the developer lists them from the newest WooCommerce and records the list here. **Settled 2026-12-26**, read from WooCommerce 11.4.1 (the newest the dev stack runs; the floor version's list is checked when the listener is built; **floor check 2026-12-30 (#123):** WooCommerce 11.2.0, the floor, has both paths below, unchanged: the `wc/v3` route `paypal-webhooks` in `class-wc-rest-paypal-webhooks-controller.php`, and `add_action( 'woocommerce_api_wc_gateway_paypal', … )` in `class-wc-gateway-paypal-ipn-handler.php`; no other `woocommerce_api_*` action is hooked there. A known path missing on some version just never matches: one in-memory check, nothing written, §10). Only paths that outside services call into the store, as exact paths, no prefixes (§15.9):
   - `/wp-json/wc/v3/paypal-webhooks` (POST; `includes/rest-api/Controllers/Version3/class-wc-rest-paypal-webhooks-controller.php`, PayPal's webhook calls, checked by its own `validate_webhook`).
   - `/wc-api/wc_gateway_paypal/` (the PayPal IPN callback; `woocommerce_api_wc_gateway_paypal` in `includes/gateways/paypal/includes/class-wc-gateway-paypal-ipn-handler.php`; no other core file hooks a `woocommerce_api_*` action).
   - Not in the list: the `/wc/v1` to `/wc/v3` routes for orders, products, webhooks and the rest (admin and integration traffic, not callbacks; SPEC §4 P3), and `/wp-json/wccom-site/v3/*` (WooCommerce.com's remote management of the site, authenticated by its own signature; the owner can add it as a path in F12). Payment extensions' callbacks (Stripe, Square and others) are not WooCommerce's; the owner adds them in F12.
   - Stored forms: a `wc-api` call is recorded as `/wc-api/<name>/` however it arrived; a REST call as `/wp-json/<route>`, no query string.
9. (v0.2) Whether a path pattern (a prefix) is wanted besides exact paths. v0.2 takes exact paths only; the maintainers decide after use.

## 16. Sources

- WooCommerce `class-wc-webhook.php`, auto-disable after failures and the `woocommerce_webhook_delivery` and `woocommerce_webhook_disabled_due_delivery_failures` hooks: https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/includes/class-wc-webhook.php (read 2026-12-25, per the research file).
- Plugin figures: `api.wordpress.org` plugin information, 2026-12-25 (research file).
- Review wording: the plugins' review pages, 2026-12-25 (research file).
- Email Log SPEC (retention, cap, privacy pattern): factory `specs/performant-email-log.md`.
