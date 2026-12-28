# Rollback: Performant Webhook Log

This page covers going back from the plugin, and what the plugin leaves in the database. Each claim is checked against `uninstall.php`, `src/Lifecycle/Installer.php` and the activation and deactivation hooks in `performant-webhook-log.php`.

## There is no earlier version to go back to

0.1.0 is the first release. There is no earlier zip. If the plugin causes a problem on a site, the ways back are:

1. **Deactivate** it (below). It stops logging and resending, and nothing is deleted.
2. **Delete** it, with the "keep" box ticked or not (below), or restore a database backup taken before you installed it.

If a later version needs rolling back to 0.1.0, install the 0.1.0 zip over it. Take a database backup first.

## Back up before any change

The plugin keeps everything in one table, `{prefix}perfwhlog_deliveries`, plus the settings in the options table. Back up the database before you upgrade, roll back or delete.

## Deactivate

Deactivating runs `Installer::deactivate`, which removes the nightly clean-up schedule (`perfwhlog_cleanup`) and nothing else.

- **Stops:** logging of deliveries and incoming calls, the Send again button, the nightly clean-up, and the plugin's admin screens. The plugin does not load while it is deactivated.
- **Keeps:** the log table, every row, the settings, the dismissed notices, and the stored version (`perfwhlog_db_version`).
- **Reactivating** adds the clean-up schedule back. The first clean-up then runs at the next cron tick, so old rows go as usual.

## Delete (uninstall)

Deleting the plugin runs `uninstall.php`. It checks the requirements first. If PHP or WordPress is below the minimum, it stops and deletes nothing.

With **"Keep the log and settings when the plugin is deleted" unticked** (the default), it removes:

| What | Where | Removed |
| --- | --- | --- |
| The deliveries and incoming calls | table `{prefix}perfwhlog_deliveries` | yes |
| Message bodies setting | option `perfwhlog_bodies` | yes |
| Retention setting | option `perfwhlog_retention_days` | yes |
| Incoming paths you added | option `perfwhlog_incoming_paths` | yes |

With **"keep" ticked**, those four stay. The rest goes either way:

| What | Where | Removed |
| --- | --- | --- |
| The keep setting | option `perfwhlog_keep_data` | yes, so a reinstall starts with "keep" unticked |
| Dismissed disabled-webhook notices | option `perfwhlog_dismissed_disabled` | yes |
| Stored database version | option `perfwhlog_db_version` | yes |
| Resend windows and the clean-up lock | transients `perfwhlog_resend_<id>` and `perfwhlog_cleanup_lock`, in `_transient_` and `_transient_timeout_` rows | yes |
| The nightly clean-up event | scheduled event `perfwhlog_cleanup` | yes |

On a multisite network, the uninstall runs on every site. Deleting a single site also drops its table (WordPress's `wpmu_drop_tables` filter).

## What the plugin leaves outside the database

Nothing. The plugin writes no files. It does not change WooCommerce's webhooks, orders or settings. Uninstalling does not re-enable a webhook WooCommerce switched off; set it to Active in WooCommerce → Settings → Advanced → Webhooks.

## Checking a rollback

- After deactivating: WooCommerce → Webhook Log is gone, and new deliveries are not logged.
- After deleting with "keep" unticked: `wp db query "SHOW TABLES LIKE '%perfwhlog_deliveries'"` returns nothing, and `wp option get perfwhlog_bodies` fails.
- After deleting with "keep" ticked: the table and the three options above are still there.
