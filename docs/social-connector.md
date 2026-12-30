# GTS Light connector

The installation configures one HTTPS origin in `PUREBLOG_GTS_LIGHT_ORIGIN`.
Settings → Social starts OAuth at that origin. The operator must also configure
the GTS Light event producer and the native job service. OAuth alone does not
supply events. Existing account and archive IDs remain stable.

## Archive and repair

The native service verifies the owner, visibility and reply chain against GTS.
The CLI calls `social_apply_events()` with the resulting changes. The CMS
writes the status, media references and affected gallery occurrences. Failed
media copies keep the event retryable. Disconnecting preserves the archive.

A manual or initial sync asks the trusted CLI hook to queue IDs. The ordinary
event worker verifies these IDs again, including previously archived IDs.
A missing entry in a listing never authorizes a deletion. No timer polls the
account and no additional provider is supported.

## Blog announcements and Micropub

When connected, the post editor can opt an individual published article into a short social
announcement containing its title and canonical URL. Re-saving unchanged content is a no-op;
title or URL changes update the existing remote status, and disabling the option or deleting
the article removes it. Creation uses an idempotency key and the remote status ID is kept only
as operational connector state.

An untitled Micropub note selected through `mp-syndicate-to` uses the announcement template
with the title omitted. The announcement keeps the template's wording and the note's canonical URL.

The owner can configure one global announcement template under **Settings → Social**. The
template accepts `{title}` and the required `{url}` placeholder; leaving it empty restores the
default `{title}`, a blank line, and `{url}`. The server applies this template equally to posts
published from the admin editor and to announcements requested by a Micropub client.

The connected account is also advertised as a Micropub syndication target. A client that sends
that target through `mp-syndicate-to` enables the same announcement behavior; it does not make
the social account the source of the blog post.

## Verification

```sh
php tests/plus-social-connector.php
php tests/plus-runtime.php
php tests/plus-micropub.php
```

The isolated connector contract covers OAuth state and token handling, one-account ownership,
event repair, local media isolation, edits and deletions, idempotent announcements, and the frozen
disconnect behavior.

## Storage since Plus .11

The native job calls the CMS handler in-process. The blog owns public rendering.
Shared entries in plus_social_statuses refer to posts by ID, retain CMS asset
URLs and carry a digest covering the relevant revision. An independent snapshot
is required for disconnected accounts and unlisted roots. Migration 0019
checks every shared digest and round-trips every row in the migration transaction.
Restore the complete Plus database with the matching CMS version.
