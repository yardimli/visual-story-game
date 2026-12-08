# Named game IDs and media filenames

Game entities and variables use ASCII underscore slugs, with a maximum of 20 characters before the numeric suffix: `ingrid_smiling-001`. Numbers are padded to at least three digits and continue through `-1000`; they never wrap. Empty names fall back to the story title, then a timestamp. Renaming an entity does not change its ID or break its references.

`App\Services\NamedIds::next($text, $story)` is the PHP allocator. Browser code calls `namedId(text)` from `resources/js/named-ids.js`, which POSTs to the authenticated, CSRF-protected `/named-ids` endpoint. Allocation is transactional and globally scoped by prefix because character/video primary keys are global. Gaps are normal (canceled actions, failed requests and filenames already on disk). `NamedIds::path()` retries if a proposed destination already exists. Legacy UUIDs remain accepted during rollout.

Internal idempotency/request keys, credentials, queue framework IDs, external provider IDs and temporary DOM IDs retain their original formats. They are not game identifiers and must not be rewritten across external service boundaries. Numeric database IDs are unchanged. Existing preset keys such as `front` are also unchanged.

## Deploy and inspect

Back up the database and the entire `storage/app` media directory before converting existing data. Deploy the code and run:

```sh
php artisan migrate --force
npm run build
php artisan ids:convert
```

The last command is a dry run: it prints counts and example mappings without changing counters, database records or media. It scans application database columns/JSON (including historical snapshots and review data), allocated game IDs, story variable definitions, and referenced media. UUID-named orphan media in `stories`, `videos` and `imports` is also included. File extensions are preserved; new imported media without an extension remains extensionless.

## Convert existing data

Let active generation/chat jobs finish, drain the queue, resolve/discard failed jobs, then stop all queue/video workers and cron processes which write to this application. Put this application in maintenance mode; do not run the conversion with `--force` workers still writing:

```sh
php artisan down
php artisan ids:convert --apply
```

The command refuses active generations or queued/failed jobs. Maintenance mode does not itself stop workers: stopping those processes is an operator step. A local lock prevents overlapping conversions. The command writes a recovery journal under `storage/app/named-id-backups`, copies each file to its collision-checked destination, verifies checksums, commits database changes in a transaction, then removes the original files. Empty UUID directories are removed. Unrelated directories and websites are not touched.

The JSON journal contains before/after database rows and file mappings; keep it private. If copying or updating fails before the database commits, new copies are removed and database updates roll back. If a process is killed or original-file cleanup fails after commit, the journal identifies both paths for recovery; never blindly rerun an interrupted conversion without checking the journal and database state.

After successful conversion, restart workers/cron, run `php artisan up`, and reload every open editor/player tab. Browser bookmarks containing old scene/character IDs and previously exported games or player saves are not rewritten. Pending proposal fingerprints can be stale after a structural rename; request a fresh review rather than applying an old one. No AI generation or paid requests run during conversion.

## Restore before further edits

While workers remain stopped and the app stays in maintenance mode, use the exact journal path printed by the command:

```sh
php artisan ids:convert --restore=named-id-backups/PRINTED-FILENAME.json
```

Restore checks that affected database rows still match the converted state and refuses to overwrite divergent files. Counters stay reserved so issued IDs are not reused. If the app has been edited since conversion, use the full database/media backup rather than overwriting newer changes with the journal. A second completed conversion is a no-op for already converted IDs/files.
