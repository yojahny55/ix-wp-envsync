# Changelog

All notable changes to IX WP EnvSync. Versions follow the plugin header. Releases from
0.9.13 on are tagged `vX.Y.Z`; earlier entries are reconstructed from the commit history.

## 0.9.28 — 2026-12-02
- `push --plan=<file>` and `push --yes` reusing the last diff's plan no longer fail with "cannot apply that plan: wp_postmeta changed here" when nothing changed locally. The plan hashes local rows with the remote's URL and path as placeholders too, but the check before applying it hashed them with the local ones only, so any local row that carried the remote's URL (an absolute link in `post_content` or page-builder JSON, escaped or not) read as changed every time. The plan now records the remote URL, path and extra values it was hashed with, and the check builds the same placeholders. A plan saved by an older hub is planned again (or, with `--plan`, refused with a request for a new diff).

## 0.9.27 — 2026-11-23
- A paged read (`/hash/rows`, `/dump`, ...) on a remote where every request pays a high fixed cost (a slow WordPress bootstrap on shared hosting) no longer slides its page down to 100 rows (#99). A page slower than 10 seconds is still halved, but if the smaller page is not clearly faster (more than 75% of the bigger page's time), the hub goes back to the bigger page and stops shrinking on time for that table. A dry run on a ~117k-row table then takes about 25 requests again instead of about 1,200. Shrinking after a timeout or a 500 is unchanged.

## 0.9.26 — 2026-11-16
- A `diff` or `push` whose plan fails partway (a network outage longer than the retries, a crash, Ctrl-C) no longer starts over from the first table (#96). Each table whose remote row hashes it finished is saved under `plan-resume/<env>/` in the storage folder, keyed by everything those hashes depend on: scope, environment settings, hash algo, byte mode, remote plugin version and table prefixes. The relaunch prints `resuming plan: N of M tables already hashed` and asks only for the rest. A saved table is used for up to 60 minutes and only while the remote's row count for it is unchanged. The saved hashes are dropped once a plan finishes and by `--flush-cache`, which `push` now takes too. A plan built only to check a saved `--plan` file against the remote never uses them, and the push still checks every remote row it touches.

## 0.9.25 — 2026-11-16
- A connect or DNS failure during a paged read (`/hash/rows`, `/dump`, ...) no longer shrinks the page: no byte reached the remote, so the page size is not the cause (#93). The hub keeps the page and retries after 5, 15, 30, 60 and 120 seconds instead of 2, 5 and 15, so a short network outage no longer kills a long plan. Once the remote has answered in a run, every other request whose connection never opened waits the same 5 to 120 seconds, up to five retries, instead of 2, 5 and 15: it reached nothing, so a push step is safe to send again. Before the first answer, a mistyped host or port still fails after the short waits. Requests sent with `no_retry` (the admin status panel) still fail at once. curl errors 6 and 7 and error 28 with `Connection timed out` or `Resolving timed out` count as connect failures; `Operation timed out` is still a transfer timeout and still halves the page.
- When it gives up on a connect failure, the error says that the network dropped and that the command can be relaunched, instead of suggesting a larger `--timeout`.
- The connect timeout, DNS included, is no longer fixed at 10 seconds. It defaults to 30 seconds, never above the request's own timeout. `env add --connect-timeout=<seconds>` stores another value for an environment, and `--connect-timeout` on `pull`, `diff`, `push`, `self-update` and `status` overrides it for one run. It applies to single requests too, through `http_api_curl`, not only to parallel ones.

## 0.9.24 — 2026-11-13
- `job/start`'s `plan_meta` now carries the hub's label for the environment (`prod`, `staging` or `local`), stored in the job's `meta.json` under `plan.label` (blank when invalid). `IXES_Applier::job_label( $job = '' )` reads it back on the remote (empty argument = the locked job, else the most recent one; `''` when unknown; in `job/step` the request's job always equals the locked one), so a site plugin can apply its own policy, for example refusing database writes on prod.

## 0.9.23 — 2026-11-11
- Path excludes honour globs (`*`, `?`, `[...]`), as table and option excludes already did (#89). `uploads/wpo_wcpdf_*/` used to match nothing, so the folder it named travelled on push. A folder glob is matched against the same number of leading segments, so it stays anchored at wp-content. A file glob matches the path or the file name. Patterns without glob characters behave as before. The remote filters its own list with the same rule once it runs this version.
- `env add --add-exclude=` warns when a path matches no local file.

## 0.9.22 — 2026-10-28
- A push that turns on a plugin the remote had installed but never activated now runs its activation as the first administrator, through `activate_plugin()`, instead of writing `active_plugins` raw. Before, the plugin's first install ran on the next request with no user, and a plugin like Elementor Pro could fail it with `Access denied.` (#85). Plugins are activated in passes, so one listed before the plugin it `Requires Plugins` waits for it. A plugin whose files are not on the remote is listed without activation. An activation error fails the step with the plugin named, and the hub rolls back. If the hub aborts during the step, the remote writes back the list the job started from.
- The hub sends that step with the batch timeout, since a plugin's first install can take minutes.
- `wp envsync jobs <env>` lists a remote's push snapshots with state and size, and `--delete=<job>` deletes one. The running push's job is refused.
- `wp envsync prune-jobs <env>` applies the retention rules on the remote now. `--keep=<n>` keeps only the newest n after asking (`--yes` skips the question), and `--dry-run` lists what would go.
- `status <env>` shows a `snapshots:` line and recommends `prune-jobs <env> --keep=1` when more than one snapshot weighs 500 MB or more (`IXES_SNAPSHOTS_WARN_MB`). A push ends with the same warning.
- New REST routes `GET /jobs`, `POST /jobs/prune` and `POST /jobs/delete`, announced by the `jobs` cap. A remote older than 0.9.22 gets a message to run `self-update`.

## 0.9.21 — 2026-10-28
- Push snapshots no longer pile up on the remote: it keeps the last three jobs (`IXES_KEEP_JOBS`) and none older than 14 days (`IXES_JOB_TTL_DAYS`). It prunes at every job start, finish, abort and unlock, and once a day by cron, so an aborted, unlocked or crashed push no longer leaves its copy behind for good. The locked job is never touched, and a rolled-back job does not count toward the three.
- Each job's `meta.json` records whether it finished, was rolled back cleanly or was unlocked.
- Tools → EnvSync lists the push snapshots with their state and size, with a Delete button per job and "Delete all but the last".
- `wp envsync prune-jobs [--dry-run]` frees the space now, on the remote.
- A plan whose rollback copy passes 200 MB or 1000 files (`IXES_SNAPSHOT_WARN_MB`, `IXES_SNAPSHOT_WARN_FILES`) warns before you confirm, and `push --yes` prints the warning.

## 0.9.20 — 2026-10-26
- A self-update rolled back by the health check no longer leaves a keyed remote answering 404 on `/session` with no guidance: the 404 now says to run `env add --token`.
- After the rollback the hub forgets the key only when the restored remote answers 404 on `/session`; any other failure keeps it, so a slow or failing remote is not silently downgraded to token mode.

## 0.9.19 — 2026-10-20
- Documentation and branding assets: logo, icons, banners, diagrams, screenshots, LICENSE, CONTRIBUTING.
- Redrawn diagrams: aligned arrows, a joined three-way merge, and what each side holds.
- CI actions moved to Node 24 releases.
- No change to plugin behaviour.

## 0.9.18 — 2026-10-14
- Signed sessions: once a remote holds the hub's public key, the token stops travelling.
- The public key is bound to the token it was derived from.

## 0.9.17 — 2026-10-09
- A pulled site renders its own URLs: caches are cleared after a pull.

## 0.9.16 — 2026-10-09
- A signed per-request nonce refuses replayed requests.
- The push lock is taken atomically.
- No file is served through a symlink that leaves `wp-content`.
- Hardening when the remote loses the capability.

## 0.9.15 — 2026-10-09
- No `active_plugins` step is planned when that option is excluded.

## 0.9.14 — 2026-10-01
- A paged read that crashes the remote with a 500 shrinks its page and retries.

## 0.9.13 — 2026-10-01
- Windows path separators are normalised in file listings.

## 0.9.12 — 2026-09-30
- Elementor's cache is cleared after push, rollback and pull.

## 0.9.11 — 2026-09-30
- `push` reuses the dry run's plan (`--plan`) and writes `progress.json`.
- A reused plan is refused once pushed, or when the remote's active plugins changed.

## 0.9.10 — 2026-09-30
- Every plugin on either side is listed, with presence and orphan folders.

## 0.9.9 — 2026-09-30
- `--exclude-options` keeps option rows out on both sides.
- `--exclude-tables` with a `@logs` preset, plus per-environment table defaults.

## 0.9.8 — 2026-09-30
- `diff --id` says where a row is; `diff --list` names the rows in a column.
- Diff counts are accurate: a pushed row hashes the same on both sides afterwards.

## 0.9.7 — 2026-09-30
- mu-plugins section with staged upload and a bare rescue.

## 0.9.4 – 0.9.6 — 2026-09-28 to 2026-09-30
- `wp envsync self-update <env>` installs EnvSync on a remote and rolls back if the site breaks.
- Transient network failures are retried; resume keeps the matching scope.

## 0.8.0 – 0.9.3 — 2026-09-28
- Batched, compressed, parallel file transfer (`--parallel=<n>`).
- Pull seeds files from wordpress.org when they match the remote's hash.
- Binary and non-UTF-8 cells travel losslessly.

## 0.7.x — 2026-09-25 to 2026-09-28
- Dropped tables propagate, checked and backed up first (`--drop-tables`).
- Pull creates the tables and columns the other side has.

## 0.6.x — 2026-09-25
- Table-prefix translation between sites with different prefixes.
- A default `--only` scope per environment; `push --mirror` for a first deploy.

## 0.5.x — 2026-09-22 to 2026-09-25
- Rescue endpoint and failure menu for a push that breaks the remote.
- HTTP Basic Auth for remotes behind it (`env add --basic-auth`).
- Tables and progress bars; `--format=json` for agents.

## 0.4.x — 2026-09-22
- `wp envsync status` and an admin Status panel with the recommended next command.

## 0.3.x and earlier — 2026-09-07 to 2026-09-22
- Token and HMAC request signing, 3-way differ, baseline store, REST transfer, rollback.
- Selective sync with `--only`, `--tables` and `--paths`; resumable pull.
- Exclude manager on the Tools → EnvSync page.
