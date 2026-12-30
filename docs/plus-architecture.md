# Pure Blog Plus architecture

## Component outcome

Pure Blog Plus is the public, upstream-mergeable CMS component of fischr.org. fischr.org is
the product and the only supported deployment. The component keeps a local
PHP/SQLite/filesystem mode because that is the smallest reproducible development and
recovery environment, not because unknown installations receive a compatibility promise.
It can optionally connect to one personal social account without turning either component
into a runtime dependency of the other.

When connected to GTS Light, Pure Blog Plus owns the customizable combined website.
GTS Light directs anonymous profile requests to the blog and remains the sole owner of ActivityPub,
statuses, replies, follows, and federation.

## Canonical ownership

| Concern | Owner |
| --- | --- |
| Articles, pages, blog media, themes, search, and feeds | Pure Blog Plus |
| Micropub, IndieAuth, and Webmentions | Pure Blog Plus |
| ActivityPub identities, statuses, replies, follows, and federation | GTS Light |
| Combined public website and presentation | Pure Blog Plus |
| Connected social account and its canonical status identifiers | GTS Light |
| Read-only social projection used by the combined website | Pure Blog Plus |

There is one author identity per Pure Blog Plus installation and at most one connected
social account. Each component has its own private database and storage.

## Connector contract

Only the configured GTS Light account is supported. OAuth and HTTPS carry
account and status data. Local notifications carry IDs into the event queue.
Initial and manual repairs use the same queue and never start periodic polling.

Pure Blog Plus keeps a durable, read-only local projection of public connected-account
content and copies public media needed by that projection. While connected, source edits
and deletions are reconciled. After disconnection, the last synchronized projection stays
available as an immutable local archive until the owner explicitly removes it.

Blog articles remain canonical in Pure Blog Plus. Per-article syndication can create a
link announcement in the connected social account, and the returned remote status ID is
stored so retries, edits, and deletions are deterministic.

Social replies remain part of social threads. Webmentions to blog articles are a separate,
moderated reaction type; the two are not collapsed into a second universal comment model.

## Local-first recovery boundary

The CMS development and recovery mode must work with PHP, SQLite, the local filesystem,
and a local background-job mechanism. Production is owned by fischr.org and may require
its reviewed CDN, object storage, backup, and identity adapters.

Markdown mutations use one installation-wide writer lock. New content is flushed to a
same-directory temporary file and atomically renamed; slug/date changes and legacy image-folder
moves are committed or rolled back together. Deletes first move content and its legacy media to
private trash before cleanup, so readers never observe half a rename or delete.

The event producer and consumer share a local notification inbox on the same host.
They own separate data directories, credentials, sessions and databases.

## Extension boundary

Reusable CMS behavior required by fischr.org belongs in this repository. Site-specific
themes, navigation, infrastructure, content imports, and compatibility migrations remain
in fischr.org. A boundary is generalized for another installation only after that
installation exists; hypothetical consumers do not create compatibility obligations.

Existing fischr.org URLs and metadata will be handled by a bounded importer with an explicit
removal condition. Permanent dual reads, dual writes, and Eleventy compatibility branches
are not part of the product architecture.

## Non-goals

- Implement ActivityPub a second time in Pure Blog Plus.
- Turn GTS Light into a long-form blog CMS.
- Require GTS Light, Cloudflare, R2, GitHub Actions, or another hosted service.
- Share credentials, sessions, a database, or private storage between the two products.
- Add multi-author or multiple-connected-account behavior without a fischr.org requirement.
- Move fischr.org-specific rendering, infrastructure, or migration rules into the CMS core.
- Provide a general installation, support, plugin-compatibility, or in-app update promise.

## Historical delivery order

1. Establish the maintained fork, upstream update workflow, and unchanged baseline.
2. Define module, migration, job, and capability boundaries inside Pure Blog Plus.
3. Add local IndieWeb foundations: authentication, Micropub, Webmentions, and media.
4. Add the optional social connector and durable read-only projection.
5. Migrate fischr.org through an explicit importer and remove superseded external paths.

Each stage had to keep the local recovery boundary usable and delete any superseded path
in the same migration that replaced it. New work is now driven by the fischr.org product
contract rather than a separate Pure Blog Plus roadmap.
