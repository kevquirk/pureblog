# GTS Light events

The web service and CLI worker use the configured `PUREBLOG_GTS_LIGHT_ORIGIN`.
Only the CLI worker sets `PUREBLOG_SOCIAL_EVENT_MODE=1`. Its trusted runtime
hook registers `_pureblog_social_reconcile` for repair requests.

The native worker validates individual status IDs and passes the verified
changes to `social_apply_events()`. Initial and manual reconciliation use
the same queue. The `bin/plus-social-sync.php` entry point requests that
repair under the native job lock. It must run with the trusted CLI hook.
Removing the environment variable disables repairs. It cannot enable polling.

See the [connector contract](social-connector.md) for visibility and media handling.
