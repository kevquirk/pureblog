# External social events

A deployment that already receives status events may set
`PUREBLOG_SOCIAL_EVENT_MODE=1` for the PHP CLI jobs and sync entry points.
After a successful sync, Plus then skips scheduling its usual follow-up.
Explicit requests, initial account sync and already queued jobs still run.
Have the local event consumer invoke `bin/plus-social-sync.php` on changes.
To resume periodic processing, unset the variable and run that CLI once.
