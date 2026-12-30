# Pure Blog Plus

Pure Blog Plus is the public CMS component maintained for
[fischr.org](https://fischr.org). It is a fork of
[Pure Blog](https://github.com/kevquirk/pureblog), created by
[Kev Quirk](https://kevquirk.com), and retains Pure Blog's license, attribution,
Markdown-first foundation, and mergeable upstream history.

The current Plus line is based on Pure Blog 3.9.6 and extends it with the IndieWeb,
media, gallery, and optional GoToSocial capabilities required by fischr.org. The
repository stays public so its fork history and component changes remain reviewable.
It is not a separately supported distribution: there is no compatibility promise for
unknown installations, no general support channel, and no in-app updater. Changes are
driven by the real fischr.org product path; a second deployment is generalized only
when it actually exists.

See [the Plus architecture](docs/plus-architecture.md) for the agreed product boundaries
and [the upstream workflow](docs/upstream.md) for how this fork follows Pure Blog. The
[Plus runtime](docs/plus-runtime.md) documents lazy SQLite migrations, capabilities, and
the local background-job queue used by optional protocols and connectors.
The [IndieAuth server](docs/indieauth.md) lets compatible applications obtain narrowly
scoped credentials through the existing admin login and MFA flow. The local
[Micropub server](docs/micropub.md) uses those credentials to create, read, update, and
delete Markdown posts and to upload media without a hosted publishing service. The local
[Webmention support](docs/webmentions.md) sends reactions and verifies incoming ones in the
private admin inbox without an external Webmention service. Public comments and reactions
remain private moderation data and are not rendered as public comments.
The [bundled plugin contract](docs/plugins.md) keeps local media as the standalone default
and lets an owner explicitly select optional storage and alt-text providers.
The optional [social connector](docs/social-connector.md) connects one Mastodon-compatible
account through OAuth, keeps a local read-only microblog projection, and can announce selected
blog posts without making either product depend on the other.

## Persistent content projection

Pure Blog Plus stores a rebuildable SQLite projection in `data/content-index.sqlite`.
Public collection and slug lookups read that projection instead of reparsing every
Markdown file per PHP request. The canonical writers update the Markdown source and
projection under the shared content-mutation lock; an interrupted mutation leaves an
invalid marker so the next read performs one locked rebuild. Filesystem imports and
restores must call `rebuild_content_index()` before serving changed content.

Markdown remains the canonical source. The projection is deliberately excluded from
backups and can be recreated after restore or upgrade.

## Pure Blog foundation

Pure Blog is a simple, flat‑file blogging platform with a Markdown‑first editor and a lightweight admin area. It stores posts and pages as Markdown files on disk—no database required.

## Features
- Flat-file content using Markdown and front matter.
- A clean, distraction-free admin dashboard for writing and organising posts/pages.
- Draft previews so you can check your work before publishing.
- Optional tags and tag archives for grouping related posts.
- Automatic pagination when your post list grows long.
- An RSS feed so readers can follow along however they like.
- Built-in search that helps readers find exactly what they’re looking for.
- A settings page that allows you to customise and configure your blog.

## Requirements

- PHP 8.1 or newer
- A standard web server (Apache or Nginx)
- **Required PHP extensions:** `mbstring`, `xml`
- **Recommended PHP extensions:** `curl`, `zip`, and `gd` or `imagick` for responsive media variants
- **Required for Plus protocols and connectors:** `pdo_sqlite`, `fileinfo`
- **Required for cross-origin IndieAuth clients:** `curl`
- Write access to `/config`, `/content`, and `/data`

> **Nginx users:** configure PHP-FPM and include the deny rules from
> [`docs/nginx-security.conf.example`](docs/nginx-security.conf.example) in the site `server`
> block. They prevent direct downloads of the private SQLite database, credentials, drafts,
> and Markdown sources. Apache installations receive equivalent rules from `.htaccess`.

## Development use

The component keeps a local PHP/SQLite/filesystem mode because it is the smallest
reproducible development and recovery environment for fischr.org. It is not an
independently supported installation path. Production updates are assembled, verified,
backed up, and rolled back by the owning deployment; the CMS never downloads or installs
a release itself.

Scheduled posts are published only by an explicit local scheduler, never as a side effect
of a public or admin request. Run the following command from cron, systemd, or the owning
deployment's serialized job runner:

```sh
php bin/publish-scheduled.php
```

The command prints a JSON result and exits non-zero on failure. Content mutations are
additionally serialized by the component writer.

Deployments that keep content writable can set `PUREBLOG_DISABLE_LOCAL_PHP=1` to
disable PHP hooks, includes, routes, and layouts from mutable configuration and content
directories. A reviewed, read-only integration hook can then be supplied explicitly via
`PUREBLOG_RUNTIME_HOOKS_PATH`.

The built-in public page cache accepts only queryless requests or the bounded canonical
`page` parameter. HTML/feed and generated Open Graph entries have hard age, individual-entry,
file-count, and total-byte ceilings and are published atomically. Open Graph generation accepts
only existing content slugs. Cache write or quota failures never replace the response with a
retry loop; the current request is served without persisting the generated entry.

## Content
Posts live in `content/posts` and pages live in `content/pages`. New admin and Micropub
uploads share the selected media provider. The default stores public files under
`content/media/YYYY/MM`; older `content/images/[post/page-slug]` URLs remain compatible.
The post and page editors accept images plus MOV, MP4, and WebM videos. Managed videos
referenced through Micropub appear in the same editor media list as direct admin uploads.

## Notes
- Pure Blog is intentionally minimal and designed for personal sites.
- HTML in Markdown is supported.
- Pure Blog Plus preserves the original Pure Blog license and attribution. See
  [LICENSE.md](LICENSE.md).

### Event-driven Social archives

In 3.9.6-plus.7 the CLI worker accepts verified status changes through
`social_apply_events()`. Configure `PUREBLOG_SOCIAL_EVENT_MODE=1` and register
`_pureblog_social_reconcile` in the trusted CLI runtime hooks. Manual sync
asks this handler to enqueue IDs for the same event pipeline. A partial account
listing cannot establish that an archived reply was deleted. The first event
batch marks its archive in the Plus data directory. Preserve that directory
when restoring the database. Without the handler, polling that archive fails
closed. Independent installations without an event source retain polling.
