# Media storage

How the media library stores, delivers and checks its files (#489,
[ADR 039](../../02-architecture/decisions/039-managed-media-storage.md)). Operations: [deployment.md](../../05-operations/deployment.md#media-files-shared-across-releases),
[backup-restore.md](../../05-operations/backup-restore.md).

## Storage

Media items (`Media`, admin area *Media library*) are images (JPEG, PNG, WebP) and PDFs of at most 10 MB. Their files
live below the storage root `app.media_storage_dir` (`var/media`; demo: `var/demo/media`):

| Path | Content |
|---|---|
| `originals/<YYYY>/<MM>/<uuid>.<ext>` | the uploaded file, in the month of the upload; never changed |
| `variants/<YYYY>/<MM>/<uuid>/` | derived files such as thumbnails (prepared, none yet); not backed up |
| `.tmp/` | files being written; not backed up |

`media.storage_key` (required) holds the path below the root, `checksum_sha256` and `size` describe the file, `verified_at` is the
last full hash check. The name and extension come from a UUIDv7 and the MIME type detected from the content, not from the
uploaded name, which stays in `original_filename`. Only `MediaStorage` (Content, Infrastructure) touches these files:
it writes through `.tmp/` and one `rename`, so a key never points at a partly written file. Replacing the file of a
media item gives it a new key; the old file and the files of a deleted media item are removed after the commit
(`MediaFileRemovalListener`).

`media.visibility` is `public` for every media item. Restricted media are not delivered until #580 decides who may see
them.

## URLs

| URL | Answer |
|---|---|
| `/media/<YYYY>/<MM>/<uuid>.<ext>` | the file of a public media item, `Cache-Control: public, max-age=31536000, immutable`, `ETag`, inline with the original name |

The route is stateless (no session, no cookie, no usage tracking) and answers `404` for anything that is not a public
media item with an existing file. `MediaPublicUrlResolver` builds the URL of a media item; the snippets of the media
library use it. The old URLs `/uploads/media/<filename>` of
releases before v0.3 answer `404` since v0.4-beta (#1450).

An image snippet pasted into a rich-text field (page rich text, highlight, cards, accordion, blog post) is stored as it
is: the admin editor carries it as a block it does not edit, and saving puts the original snippet back (#2078, details
in [frontend.md](../../03-development/frontend.md)).

An image snippet can carry a caption (#2551). The detail page of an image has the field *Image caption*, prefilled with
the title of the media item. Its text goes into the snippet as `<figcaption>` when the snippet is copied. It is stored
only in the content, not with the media item. The editor does not edit it: to change a caption, delete the image in the
editor and paste a new snippet.

Stateless also applies when the browser sends a session cookie, as it does for every signed-in user. `/media/` has
its own firewall `media` (`stateless: true`, `security: false`) before `main`, so no authenticator reads the token;
the remember-me authenticator would otherwise read it from the session whenever its cookie is sent (#1595). A request
listener that reads the user, the token or the session also skips requests with the `_stateless` attribute, as the
audit session reference and the two-factor obligation do (#1570). Otherwise Symfony throws in debug mode, and in
production the file loses its public caching. Restricted media (#580) will need access control on these paths again.

## Transition from `public/uploads/media` (v0.3, removed in v0.4-beta)

v0.3 moved the files from `public/uploads/media` into the storage (`app:media:migrate-storage`) and rewrote the old
URLs in content (`app:media:rewrite-content-urls`). v0.3 is a mandatory upgrade stop, so v0.4-beta removed both
commands, the old route, the columns `media.filename` and `media.legacy_filename` and every code path that read the
old directory (#1450). The migration that drops the columns stops while a media item has no storage key; such an
installation, or a backup from before v0.3, goes through a v0.3 release first
([restore](../../05-operations/backup-restore.md#backups-from-before-v03)).

## Integrity check

The scheduler runs the check daily at 05:10 (Europe/Berlin, job `media_integrity_check`); by hand it is
`app:media:verify [--full] [--apply]`, which only reports without `--apply`:

| Finding | Detection | Action |
|---|---|---|
| missing | a media item without its file | reported: admin dashboard and `/health` (`media`, degraded), notification `admin.media_integrity_problem` |
| damaged | size, or SHA-256 of a hashed file, differs from the media item | reported like missing; the file stays |
| orphan | a file below `originals/` or a directory below `variants/` that no media item refers to | deleted when older than 24 hours (`app.media_check_grace_hours`) |
| leftover | a file in `.tmp/` | deleted when older than 24 hours |
| outside the layout | any other file below the root | listed by the command only |

- Each run checks existence and size of every file, and hashes the files verified longest ago up to 256 MB
  (`app.media_check_hash_budget_bytes`); every file is therefore hashed about once a month. `--full` hashes all.
- No orphan is deleted when the media library is empty, or when the orphans are more than 10 **and** more than 20 % of
  the files: that points to a wrong database or an incomplete restore. The run reports instead
  (`deletion_blocked_reason`). Every deletion is logged.
- The check takes the lock `backup-maintenance` of backup and restore; a scheduled run that meets it is skipped.
- Results go to `media_integrity_check` (kept 90 days); the health check reads only the latest row. Administrators get
  one notification per set of affected files. The command exits with 1 when files are missing or damaged.

Missing and damaged files are restored from a backup ([backup-restore.md](../../05-operations/backup-restore.md)).
