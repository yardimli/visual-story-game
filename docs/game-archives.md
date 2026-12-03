# Game archives

My Stories has an **Export game** link on each story and an **Import a game** form. Imports always create a new story owned by the signed-in user. The source story is unchanged; archives can be shared between accounts and installations.

The `.vsg.zip` contains `manifest.json` and deduplicated media files named by SHA-256. It includes all story pages (including soft-deleted pages), revision snapshots, story chat messages and proposals, images, audio, video and reference frames, character profiles, extraction/container plans, generation records, API request/response logs, and audio search history. Account-wide companion conversations, account credentials, credit grants, and public-share/worker credentials are excluded. Missing source media causes export to fail rather than produce an incomplete archive.

The manifest identifies `format: visual-story-game`, integer `format_version`, `app_version`, and `exported_at`. The current application release identifier is maintained in `config/archive.php`. Increment `StoryArchive::FORMAT_VERSION` when the archive schema changes, and add sequential transformations in `StoryArchive::upgrade()` for older manifests before validation/import. Unknown versions are rejected without creating data. Application release versions and archive schema versions are independent.

Import allocates new database IDs, rewrites references, stores media in a fresh private directory, and creates records in one database transaction. Any failure rolls back records and removes the copied files. ZIP entry names, unpacked size, entry count, manifest size, and media checksums are validated. ZIP paths are never extracted to disk directly.

Imported API logs retain their historical status, cost, tokens, and contents, but use `funding=imported` and zero active reservation. Budget settlement, reservation expiry, image-cost reconciliation, and speech reconciliation exclude these logs. Import never dispatches generation jobs. In-progress generation jobs and streaming chats become failed/stopped records; a new user-requested generation follows normal billing. Public sharing must be enabled again on the new story.

Archive limits are configured in `config/archive.php` (500 MiB upload, 1 GiB unpacked, 32 MiB manifest by default). PHP `upload_max_filesize` and `post_max_size`, reverse-proxy body limits, request timeouts, and available disk space must also accommodate the desired archive size. PHP's ZIP extension is required. Built-in UI theme assets ship with the app; the selected theme ID is included with the story.

Run archive regression coverage with `php artisan test --filter=StoryArchiveTest`.
