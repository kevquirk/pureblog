# GTS Light events

The web service and CLI worker use the configured `PUREBLOG_GTS_LIGHT_ORIGIN`.
The native CLI worker enables PUREBLOG_SOCIAL_EVENT_MODE only while applying
a verified batch with social_apply_events(). Initial and manual repair requests
use the same queue. The Plus job runner loads the trusted social-reconcile.php
hook and calls NativeJobs\Social\repairConnectedArchive directly. The hook
requires the event marker and the Plus CLI entry point. Operators can use
the native social-reconcile.php --enqueue command under its own jobs lock.

See the [connector contract](social-connector.md) for visibility and media handling.
