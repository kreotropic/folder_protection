# Changelog

## [2.6.2] - Unreleased

### Changed
- **Files and plain folders can be copied and moved out of a protected folder.** Until
  now any copy or move whose source was inside a protected folder was refused, unless
  the destination was protected too. Now the content of a protected folder (files, and
  folders with no protected folder inside) can be copied or moved anywhere. Still
  refused: copying or moving a protected folder itself, and a folder that contains a
  protected folder, except between protected folders.
- Moving out of a protected folder takes items away from it like deleting them, so the
  mass deletion guard counts it the same way, as it already counted moves and renames
  inside protected folders. A user who moves many items out in a short time is stopped
  like one who deletes them. With the guard off, moves out are not limited, just like
  deletions. "Restore deleted items" only brings back what went to the trash bin; moved
  items stay where they were moved to.

### Fixed
- **Copying or moving from a protected folder into a protected Team folder was
  refused** ("The files are locked"), although the same copy between two protected
  folders of the same storage was allowed. Between the user's own files and a Team
  folder the check ignored that the destination was protected.
- Refusing to copy a folder that contains a protected folder said that the folder itself
  was protected. The message now says that it contains protected folders.

## [2.6.1] - 2026-12-02

Recommended for every 2.6.0 installation, urgently where the mass deletion guard is
enabled and Team folders or shared folders are in use.

### Fixed
- **The mass deletion guard could make the server unreachable.** When the guard stopped
  a user, 2.6.0 gave a new etag (the value desktop clients compare to decide what to
  re-read) to every folder of the protected folder, up to 10 000, and did it again when
  the stop ended, by an admin's Release or after the configured hours. An etag is stored
  once per folder, not per user: in a Team folder or a shared folder, the desktop client
  of every member re-read the whole tree at the same time, twice per stop. On a server
  with about 200 users this kept PHP-FPM saturated with PROPFIND requests for about
  20 minutes. Now the guard writes no etag at all. The user who was stopped gets
  different etags in the answers to them only, and only for the folders on the path to
  a deletion that was refused (when the stop ends, also for the folders their client
  listed in the meantime). Their desktop client still restores what it deleted locally;
  no other client re-reads anything.
- **Refusing to delete a folder that contains a protected folder changed everything
  below it.** Up to 10 000 files and folders below it got a new etag and a new
  modification time, so every client of every user of that storage downloaded those
  files again, and the Files app showed them as just modified. Now only the refused
  folder and the folders above it get a new etag, and no modification time changes.
  Refused moves and folder creations no longer change modification times either.
- After a refused deletion, the new etag did not reach the folders above, so desktop
  clients syncing from higher up did not notice it and kept retrying the deletion.
- **"Restore deleted items" and "Release" could do nothing in the desktop client.** The
  notification kept the server address of the request that tripped the guard (or
  `overwrite.cli.url` when the background job sent it). When that address differs from
  the one the desktop client uses, for example behind a reverse proxy or with an
  internal host name, the client sent the action to an address it could not reach and
  nothing happened. The links are now built for the address of whoever reads the
  notification, which also fixes notifications sent before the update.
- While the guard paused deletions in a folder, its subfolders showed the lock icon
  with "Contains protected subfolders", and Copy was missing from their menu.
- An internal error in the WebDAV lock checks named a class that does not exist, so it
  failed with a different error than intended.

### Added
- **The Files app says why the Delete action is gone.** While the guard pauses a user's
  deletions in a folder, the Files app drops Delete for its content, with no
  explanation. A "Deletion paused" action now takes its place, in the row menu and in
  the selection bar. It shows until when deleting is paused and that an administrator
  can release it sooner.
- `occ folder-protection:guard:list [--all]` lists the guard's stops with their IDs, which
  the admin page does not show.
- `occ folder-protection:guard:end <id> [--no-touch]` (also `folder_protection:guard:end`)
  ends a stop, like the Release button. On a stop that was already ended, for example in
  the database by hand, it dismisses the admins' notification that was left behind and
  makes the stopped user's desktop client re-read the folders it saw during the stop.
  With `--no-touch` no etag changes at all; that user's client may then keep restoring
  what they delete in those folders until the folders change.
- App settings without a page (`occ config:app:set folder_protection <key> --value=<n> --type=integer`):
  - `guard_dirs_max` (default 5000): folders recorded per stop. Past it, the stopped
    user's client re-reads the whole protected folder once instead, and a warning with
    the counts is logged.
  - `subtree_touch_max_nodes` (default 0, off): for desktop clients older than 3.4.4,
    which restore a protected folder deleted locally but not its content. When set, a
    refused deletion also gives up to that many entries below the folder a new etag,
    with a warning in the log every time. Every client of every user of the storage
    then downloads those files again, so leave it off unless such clients exist.

### Changed
- Folder listings cost much less. For every listed file and folder the app read the
  cache about six times; it now reads it twice per request, whatever the size of the
  listing. A listing of 1000 items in a Team folder with 50 protected folders went from
  about 2.9 s to 0.56 s, the same as without the app.

### Upgrading
- A stop that is active during the upgrade was started by 2.6.0, which already
  re-tagged its folder for everyone. When it ends, the stopped user's desktop client
  re-reads that protected folder once (that user only).
- If you ended a stop in the database, run `occ folder-protection:guard:list --all` and
  `occ folder-protection:guard:end <id>` for it: the admins' notification goes away, and
  the user's client stops restoring what they delete in that folder.

## [2.6.0] - 2026-11-29

### Added
- **Mass deletion guard.** Content inside a protected folder can still be deleted, but a
  user who deletes too much of it in a short time is now stopped. This closes the gap
  left when a protected folder is deleted in Windows Explorer without the Recycle Bin
  (Shift+Delete, or a folder too large for it): Explorer removes the files one by one,
  the desktop client syncs half way and deletes them on the server one by one, and only
  the protected folder itself survived. Past the limit, further deletions in that folder
  by that user are refused, the content is advertised to them without the delete
  permission so the desktop client restores what Explorer removed, and they get a
  notification with a button that restores the deleted items from the trash bin.
  Admins get a notification with a button to release the block, which otherwise ends on
  its own. Limits are set in the admin settings: number of items and/or size (MB) within
  a number of minutes, per user and per protected folder, and how long the block lasts.
  Deleting a subfolder counts everything inside it (a folder sent to the Recycle Bin
  reaches the server as a single DELETE), and a deletion that would go over a limit is
  refused before anything is deleted; only a single file may cross the size limit, so
  large files stay deletable.
  Defaults: 100 items in 10 minutes, no size limit, 24 hours. Requires a memory cache
  (Redis or APCu) to count deletions; the admin page warns when there is none.

### Changed
- **Admin page split into two tabs.** "Protected folders" (with the total count) holds
  a search field that filters by name, path and reason, the Add protection button and
  the list. "Settings" holds the display option and the mass deletion guard. The active
  tab is kept in the URL (`#folders`, `#settings`), so links and the browser's back and
  forward buttons work. Each folder shows its name (the Team folder name, or the last
  part of the path), a "Team folder" badge, the reason, and a grey line with the path
  (or internal ID of a Team folder) and who protected it when. Removing a protection now uses an open lock
  icon instead of a trash can, and the confirmation says the folder is not deleted.
- **Paused deletions appear as a banner above the tabs**, only while someone is paused,
  with a "Release" button for each user and folder, the same action as in the admins'
  notification.
- **Mass deletion guard settings:** the unit is shown inside each field, a sentence
  below the fields spells out what the current limits do, the fields are disabled while
  the guard is off, and Save stays disabled until something changed or while a value
  would be refused (both limits at 0, a window or pause of 0).
- **"Show lock icons" now applies to every user.** It was stored in the browser of the
  admin who changed it, so it only ever affected that browser. It is now an app setting
  (`show_lock_icons`, on by default) that the Files app reads for every user; it is
  still saved as soon as it is switched.
- **"Add Folder Protection" dialog rebuilt** with Nextcloud's own dialog components:
  it traps focus and closes with Escape, the "/files/" prefix sits inside the path field,
  which says whether the folder exists, the warning for a partly protected Team folder
  is shown in the list instead of a tooltip, and the folder tree has labelled expand
  buttons and says "Already protected" in text instead of a lock emoji. Confirmations
  (remove a protection, reason for a Team folder) are Nextcloud dialogs too.
- **Same wording and look across the app.** Team folders are called team folders
  everywhere, as Nextcloud itself names them since 31, instead of "Group folders"; labels
  use sentence case; the success and error messages use the same words wherever the same
  thing happens ("Folder protected", "Protection removed"); protected folders show the
  same grey lock in Files, on the admin page, in the add dialog and on the dashboard; and
  "Created by" became "Protected by", since it names who protected the folder, not who
  created it.
- **Dashboard widget rebuilt** with Nextcloud's standard widget layout: each folder opens
  in Files, sizes use the same format as Files, and the lock emoji is gone.
- **Messages from the server use one style and are all translated**, including the errors
  the desktop client and WebDAV clients receive (one of them still had an emoji and
  capitals). The "blocked" notification now says what was blocked ("Deleting "Projects"
  was blocked") instead of an internal action name such as "prop_patch".
- The admin page is built with `@nextcloud/vue` components, and the whole frontend
  passes ESLint (`@nextcloud/eslint-config`, `npm run lint`).

### Fixed
- Folder and user names containing `&`, `<` or `>` were shown HTML-escaped (`&amp;`)
  in the admin page's messages.
- Errors from the server were shown untranslated on the admin page (for example
  "Folder is already protected"), sometimes with the text of an internal exception.
- In "Add folder protection", typing the name of a team folder showed "Folder found"
  next to the warning that team folders must be protected from their own tab.
- Protecting several folders from the folder tree stopped at the first one that failed;
  the others are now protected anyway and the message says how many failed.
- **Files deleted inside a protected personal folder skipped the trash bin and were
  lost for good.** The trash bin "deletes" an item by moving it into `files_trashbin/`,
  and the storage layer refused that move as a move out of the protected folder. When
  that move fails, Nextcloud deletes the original permanently instead. Subfolders were
  deleted even though the client got a 403, which also left the desktop client in a
  sync error. A move into the trash bin now follows the delete rules: allowed for
  anything that may be deleted, still refused for the protected folder itself and for
  folders that contain one. Team folders and external storage were not affected.
- **Uploading a new file into a protected personal folder failed with 423 Locked** (#20).
  An upload is written to a `.part` file next to the target and then moved onto the
  real name. That move used a code path without the "inside the same protected folder"
  exception that renames already had. Both now share the same rules.

## [2.5.2] - 2026-10-15

### Changed
- **Fuller App Store description.** The store page only showed the one-line
  `<description>` from `info.xml` (the store never reads the README). It now describes
  what protection does, how to manage it and the supported languages, in Markdown.
- README: the translations list now includes German, Spanish and French, and a stale
  note claiming `js/folder-protection-ui.js` is not built by webpack was removed.

### Fixed
- **No lock icon in the Files grid view, and "Move or copy" offered for protected
  folders there.** The Files app renders no inline file actions in grid view, so the
  lock badge introduced in 2.5.0 (drawn through `renderInline()`) only appeared in the
  list view. The context-menu hiding keys off that badge, so in grid view "Move or copy"
  was offered again for protected folders (the server still refused it). Grid cards now
  get the lock overlaid on the folder icon, and the menu is cleaned up as in the list
  view.

## [2.5.1] - 2026-10-15

### Changed
- **The App Store now shows the current screenshots.** The store serves screenshots
  through an image proxy that keeps the first copy of each URL forever, so the
  screenshots retaken for 2.5.0 (and an earlier refresh in 2.2.1) never replaced the
  originals there: they had been updated under the same file names. Screenshot files
  now carry the version they were taken for (`Widget-2.5.1.png`), so every retake gets
  a new URL. No change to the app itself.

## [2.5.0] - 2026-10-15

### Added
- **Nextcloud 35 support.** Declared compatibility widens from Nextcloud 33–34 to 33–35
  (`info.xml` now reads `min-version="33" max-version="35"`). Nothing in the app used
  an API removed in 35. Checked against a disposable instance of each version, each
  with the `groupfolders` release built for it: the unit suite (25 tests) and the
  integration suite (15 tests) pass, and in a real browser the lock badge, the hidden
  row and selection-bar actions, the admin page and the dashboard widget work on 33,
  34 and 35. Every instance ran PHP 8.3 or newer, so the PHP requirement stays at 8.3.
  Contributed by Maxime Guerin (Netsyst) in #19.
- **German, Spanish and French translations** (79 strings each). Previously only
  English and Portuguese existed.

### Fixed
- **The dashboard widget could stay on its loading spinner forever.** The dashboard
  mounts registered widgets in one pass, right after its first API call returns, and
  on Nextcloud 35 never mounts a widget that registers after that. The widget waited
  for `OCA.Dashboard` by polling every 300 ms, which on a responsive server lost that
  race nearly every time (0 of 15 page loads on a local 35 instance). It now registers
  the moment `OCA.Dashboard` is assigned (15 of 15), with a short poll kept as a fallback.
- **The dashboard widget showed Team folders by their internal path**
  (`/__groupfolders/3`) instead of their name. It now shows the Team folder's name, as
  the admin page already did.

### Changed
- **The lock badge in the Files list no longer appears late.** It used to be added by
  a `MutationObserver` after a separate REST request, so it showed up a beat after the
  row (and after the favorite star). It is now rendered through `@nextcloud/files`'
  public `registerDavProperty()` / `registerFileAction()` API, the same one core uses
  for the favorite star, from the `nc:is-protected` property already present in the
  listing's own PROPFIND. Hiding "Move or copy" and "Delete" in the row menu and the
  selection bar now keys off the rendered badge.
- The admin settings page showed the badge as a 🔒 emoji; it now uses the same SVG
  icon as the Files list.
- `occ folder-protection:clear-notifications` declares `configure(): void` like the
  other commands, so it keeps working if Symfony Console ever types that method.
- The README still said "Nextcloud 28–33, PHP 8.1 or later", out of date since 2.4.0
  narrowed `info.xml`. It now matches `info.xml`.

## [2.4.1] - 2026-09-11

### Fixed
- **Renaming a file or folder inside a protected Team folder was wrongly rejected.**
  Reported as a Windows sync error ("missing right") right after creating a new folder
  inside a protected Team folder and trying to rename it. Team folders protected through
  the admin picker are stored as `/__groupfolders/{id}`, but a MOVE destination doesn't
  exist yet when Sabre asks for it, so `getInternalPathCandidates()` fell back to
  mount-point-only candidates and never produced the `/__groupfolders/{id}` form the
  protection is actually stored under. `beforeMove()`'s "allow when source and destination
  are in the same protected scope" carve-out could then never match for a Team folder, so
  a plain rename inside an otherwise-untouched protected folder was blocked — the exact
  regression this app's own `issue #18` describes. `getInternalPathCandidates()` now
  resolves the destination's parent node (which does exist) and appends the basename when
  the destination itself can't be resolved yet, producing the group-folder-ID candidate too.

## [2.4.0] - 2026-08-02

### Fixed
- **A protected folder reserved its name across the whole server.** With
  `/files/a/b/gama` protected, no user could create a folder called `gama` anywhere —
  `MKCOL /files/gama` returned 403. This was documented as a known limitation up to
  v2.1.0 and believed fixed in v2.2.0: `9363b42` removed the `isAnyProtectedWithBasename`
  heuristic from `StorageWrapper` and the README line was dropped. But the same heuristic
  had been added to `ProtectionPlugin::beforeBind` three months earlier, for a different
  purpose, and was never removed — and DAV is the path both Explorer and the web UI use,
  so the limitation survived in full while no longer being documented. The `beforeBind`
  block is now gone; protection is genuinely path-based again.

- **Rejecting a desktop-client move left an empty folder at the destination.** This is
  what the server-wide name block was really guarding against: the Windows client sends
  `MKCOL destination` before `MOVE`, so refusing the move stripped nothing back out.
  `beforeMove` already had a `deleteEmptyNode()` call for it, but that code was
  unreachable — Sabre emits `beforeUnbind` for the move *source* before `beforeMove`, and
  a protected source aborts the request there. The cleanup now runs from `beforeUnbind`
  via `cleanUpMoveSteppingStone()`, which reads the `Destination` header when the request
  method is MOVE. The orphan is removed for the one folder involved, instead of every
  user being denied the name.

- **Deleting the parent of a protected folder broke desktop sync unrecoverably.** Deleting
  the protected folder itself was fine — it came straight back — but deleting an ancestor
  left the client in a sync error that only a manual re-copy cleared.

  What makes the direct case work is not a retry, it is that the client never attempts the
  delete: `ProtectionPropertyPlugin` strips `D` from `oc:permissions`, so the folder is
  advertised as non-deletable and the client restores it locally. That strip was keyed on
  `isProtected()` — an exact match — so an ancestor still advertised `RGDNVCK`. The client
  deleted it, hit the 403 that `beforeUnbind` raises for a protected descendant, and had
  nowhere to go. Both the property plugin and `StorageWrapper::getPermissions()` now strip
  `D` when `hasProtectedDescendant()` is true as well, so the whole ancestor chain is
  advertised as non-deletable and matches what the server actually enforces.

  `beforeUnbind` additionally calls `touchSubtree()` in this case, giving the subtree fresh
  etags (bounded at 10000 entries) so a client that already removed the contents locally
  pulls them back rather than reading them as a deletion to propagate.

- **The "Move or copy" entry stayed visible in a protected folder's row menu.** The
  selector looked for action id `copy`; Nextcloud's id is `move-copy` — the same one the
  selection bar was already matching correctly. Delete was hidden, copy was not, so the
  action was clickable and only failed once a destination had been picked.

- **Notifications never reached the user.** The notifier was declared only through an
  `<notifications><notifier>` block in `appinfo/info.xml`. That element is not read by the
  server and does not exist in the App Store `info.xsd` — no core app uses it; they all call
  `registerNotifierService()`. The notifier was therefore absent from
  `RegistrationContext::getNotifierServices()`, so every "action blocked" notification was
  created and then discarded in `Notification\Manager::prepare()`. `Application::register()`
  now calls `$context->registerNotifierService()`.

- **`occ folder-protection:protect` had no effect for up to 300 seconds.** The command
  inserted the row and returned success, but never invalidated the protection cache the
  way `AdminController::protect()` does. `isProtected()` caches negative results for 300s,
  and any earlier PROPFIND or MKCOL on the path will have populated it — so a folder
  protected from the CLI could still be deleted or moved straight afterwards. Both
  `Protect` and `Unprotect` now call `clearCacheForPath()`. Found by testing on NC 34;
  it affected NC 33 identically.

  Note the fix only holds where `memcache.distributed` is configured (Redis or similar).
  Falling back to APCu means the CLI and Apache have *separate* caches and no
  invalidation from a command can reach the web process — see `build/README.md`.

- **`occ folder-protection:unprotect` was unusable from a script.** Its confirmation prompt
  resolves to its default under `-n`/`--no-interaction`, and that default is "no" — so the
  command printed `Cancelled.` and exited 0, reporting success while having done nothing.
  It now takes `--force` to confirm non-interactively, and refuses with exit code 1 rather
  than pretending to have run. Piping an answer (`echo y | occ …`) still works.

### Security
- Removed `#[NoCSRFRequired]` from the state-changing POST endpoints (`protect`, `unprotect`,
  `updateReason`, `clearCache`). The attribute disables the CSRF check for *all* HTTP methods,
  so an authenticated admin visiting a malicious page could have folders protected or
  unprotected cross-site. Read-only GETs keep the attribute. The frontend uses
  `@nextcloud/axios`, which sends the request token automatically.
- Removed the `#[AdminRequired]` attribute and its import. **No such attribute exists in
  Nextcloud** (only `NoAdminRequired` and `SubAdminRequired`); it was silently inert. The
  endpoints were in fact protected, because admin-only is the default in
  `SecurityMiddleware::checkSecurity` — but the attribute suggested a guarantee it never
  provided, and the `use` statement pointed at a non-existent class.

### Changed
- `hasProtectedDescendant()` answers from the cached protection list instead of running a
  `COUNT(*)` with a `LIKE`. It is now called once per node on every PROPFIND, where a query
  per listed file was not affordable. The cached list is already invalidated by
  `clearCacheForPath()` on every protect/unprotect, so it is no more stale than
  `isProtected()`. Comparing in PHP also drops the `LIKE` wildcard escaping, where an
  unescaped `_` in a folder name matched any character.

- **Nextcloud 34 compatibility**: `max-version` raised to 34, `min-version` to 33, and the
  PHP requirement to 8.3 (NC 34 requires 8.3+; 8.2 is deprecated).
- Removed the `<dav><properties>` and `<notifications>` blocks from `info.xml`. Neither is a
  valid element in the App Store schema and neither is parsed by the server; both would fail
  XSD validation on upload. The DAV properties are registered by `DAV\ProtectionPropertyPlugin`.
- `folder-protection-ui.js` is now bundled by webpack from `src/` and imports `generateUrl`
  from `@nextcloud/router` instead of using the deprecated `OC.generateUrl` global.
- `AdminApp.vue` uses `translate` from `@nextcloud/l10n` instead of the deprecated
  `OC.L10N.translate` global.
- Aligned `package.json` with its declared dependency versions (`@nextcloud/l10n` was pinned at
  1.6.0 on disk while the manifest asked for ^3.4.1) and with the `info.xml` version number.
- Reordered `info.xml`: its elements are an `xs:sequence`, and `<dependencies>` sat before
  `<website>` while `<admin>` sat after `<admin-section>`. Both violated the schema, so the
  file had never validated and the app could not have been uploaded to the App Store.
- Added `build/docker-compose.nc34.yml` and `build/README.md` — a disposable NC 34 instance
  (port 8085) that verifies the declared `max-version` instead of assuming it. Verified there:
  23/23 unit and 14/14 integration on NC 34.0.2 / PHP 8.5.8.
- Dropped the deprecated `curl_close()` from the integration tests; PHP 8.5, which NC 34
  ships, warns on it and it has been a no-op since 8.0.

### Note
- The 2.3.0 entry below claims `IResult::fetch()` was "removed in NC33". That is incorrect —
  `fetch()` is `@since 21.0.0` and is still present in NC 33 and 34, carrying only a `@note`
  recommending `fetchAssociative()`/`fetchNumeric()`. It is not deprecated. Conversely,
  `fetchAssociative()` is `@since 33.0.0` and does **not** exist in NC 32 or earlier.

## [2.3.2] - 2026-07-02

### Fixed
- `ProtectionChecker::hasProtectedDescendant()` now escapes LIKE wildcards (`_`, `%`) in the folder path before running the descendant lookup. Folder names commonly contain `_`, which LIKE treats as "any single character" — this produced false positives that could wrongly block delete/move/copy operations on folders with no protected descendants.

### Changed
- Corrected the misleading comment on `ProtectedFoldersWidget::load()` (it claimed there was no custom Vue widget while loading exactly that script; the Vue component provides the richer dashboard rendering, while `getItems()` still serves API/mobile clients).

## [2.3.1] - 2026-06-11

### Security
- `/api/status` (`getFolderStatuses`, accessible to any logged-in user for the file-list lock badges) no longer returns the `reason` and `created_by` of protected folders — it now exposes only the paths, preventing information disclosure to non-admin users.

### Fixed
- `ProtectionChecker::normalizePath()` now collapses duplicate slashes (`/a//b` → `/a/b`), so a path entered with redundant slashes produces the same `path_hash` the DAV layer computes. Aligns PHP normalisation with the JS UI.
- Hide the delete action in the file-list context menu for protected folders (the `hideBlockedActionsInMenu` selectors now cover delete in addition to copy).

### Changed
- **Refactor**: the near-identical DAV node→DB path resolution duplicated across `ProtectionPlugin`, `LockPlugin` and `ProtectionPropertyPlugin` is now a single shared `GroupFolderStorageTrait::getNodePathCandidates()`, removing ~120 lines and the leading-slash inconsistency between the copies.
- Removed redundant `StorageWrapper` overrides (`__call`, `is_dir`, `file_exists`) already provided identically by the parent `Wrapper`, and dropped the stray `false` argument passed to `FolderLocked`.
- Removed dead code: the unreachable `file_id` branch and `getSizeByFileId()` in the dashboard widget data service (the `file_id` column is never populated).
- Lowered per-request/per-operation DAV log lines from `info` to `debug` to reduce log noise in production (block events remain `warning`; admin protect/unprotect actions remain `info`).

## [2.3.0] - 2026-05-25

### Changed
- **Nextcloud 33 compatibility**: Replaced all uses of `IResult::fetch()` (removed in NC33) with `fetchAssociative()` across `AdminController`, `ListProtected`, `Unprotect`, `ProtectionChecker`, and the migration class.
- **Nextcloud 33 compatibility**: `Notifier::prepare()` now throws `\OCP\Notification\UnknownNotificationException` instead of `\InvalidArgumentException` (required since NC30, the old class was removed in NC33).
- **NC34 future-proofing**: Replaced all `OC::$server->getUserSession()`, `OC::$server->getNotificationManager()`, and `OC::$server->get(LoggerInterface::class)` calls in `StorageWrapper` and `ProtectionPlugin` with `\OCP\Server::get(...)` (the `OC::$server` global is removed in NC34).
- Removed compat wrappers (`method_exists($result, 'fetchAssociative') ? … : $result->fetch()`) now that `min-version="28"` guarantees `fetchAssociative()` is always available.

## [2.2.1] - 2026-05-22

### Fixed
- Notifier registration corrected to prevent startup warnings
- Lock path resolution fixed for edge cases in LockPlugin
- COPY operation now correctly blocks descendants of protected folders, not just the root
- Removed dead code paths in protection check flow

### Changed
- Admin UI: added edit button to update the protection reason inline
- Admin UI: lock icon overlay on folder entries, styled confirmation dialog (replaces browser native confirm), "Configurações" section label, internal ID shown as monospace chip, reason displayed with label
- Translations: added missing strings for en/pt_PT (lock icon toggle, folder existence check, edit reason)

## [2.2.0] - 2026-05-22

### Fixed
- **MySQL/MariaDB installation failure** (issue #9): `CREATE TABLE` failed with error 1071 ("Specified key was too long") on MySQL/MariaDB with `utf8mb4` charset because the `path` column (TEXT) exceeded the 3072-byte InnoDB index limit. Fixed by adding a `path_hash` column (MD5 of the normalised path, 32 chars) and using it as the unique index instead.
- **Rename-to-protected-path bypass via storage layer** (issue #10): `StorageWrapper::rename()` only checked the source path, allowing a folder to be renamed INTO a protected path. Now also checks the target path and throws `FolderLocked` if the destination is protected.
- **External storage path mismatch** (issue #11): Protection checks silently failed for external storage (SMB, S3, local mount, etc.) because the storage wrapper received paths relative to the external storage root (e.g. `subfolder`) instead of the full user-relative path (`files/extname/subfolder`). Fixed across `StorageWrapper` and all three DAV plugins by reconstructing the full path from the mount-point suffix.
- **DBAL compatibility** (issue #12): `fetchAssociative()` call in the upgrade migration used the wrong method on older Nextcloud/Doctrine DBAL versions. Now uses a compatibility wrapper that falls back to `fetch()` when needed.

## [2.1.1] - 2026-03-10

### Fixed
- Fixed false positive in `beforeBind()` where chunked upload paths (`/uploads/.../1`, `/2`, etc.) matched protected GroupFolder IDs, blocking file uploads larger than `upload_chunk_size` (128 MB default)
- Affected both web browser and desktop client uploads


## [2.0.1] - 2026-02-22

### Fixed
- DELETE and MOVE operations on regular (non-group) folders are now correctly blocked; previously these were registered in `beforeMethod` which fires too late in the Sabre event lifecycle — moved to `beforeUnbind` / `beforeMove`
- MKCOL blocked operations now correctly return **403 Forbidden** instead of **201 Created**; the old `sendErrorResponse(403) + return false` pattern in `beforeBind` was overridden by Sabre's internal response setter — fixed by throwing `Sabre\DAV\Exception\Forbidden`
- Desktop client rename-bypass via stepping-stone folder (MKCOL with neutral name + MOVE to protected name) is now blocked; the orphaned stepping-stone folder is automatically deleted from the server
- ETag changes now propagate up to all ancestor directories after a blocked MKCOL so the sync client re-lists parent folders and discards its local-only copy
- `ProtectionChecker::getProtectionInfo()` cache now correctly stores a sentinel for "not found" entries (avoids repeated DB queries for unprotected paths)
- `AdminController::protect()` now reads `userId` from the server-side `IUserSession` instead of trusting a client-supplied parameter
- `Notifier` class moved to correct namespace `OCA\FolderProtection\Notification` (was `OCA\FolderProtection\DAV`)
- Removed dead `OperationForbidden` exception class and unused `getCommands()` method
- `LockPlugin::getInternalPath()` no longer checks the parent directory name (causing false positives)
- `AdminApp.vue` add-protection modal now resets to the Group Folders tab when reopened
- `oc:permissions` is no longer modified for protected folders; keeping `D` and `V` allows the desktop client to attempt MOVE/DELETE, receive a 403 with the folder name, and show it in the "Not Synced" activity panel — the folder is restored within ~30 s via ETag-driven re-sync
- DAV error messages now include the visible folder name (e.g. "The folder 'novo_teste' is protected") instead of generic text

---

## [2.0.0] - 2026-02-20

### Added
- Group Folder support: protect group folders by their internal ID (`/__groupfolders/N`) without requiring the admin to be a group member
- Admin panel: two-tab modal ("Group Folders" and "Custom Path") for adding protections; gracefully degrades to single form when the groupfolders app is not installed
- API endpoint `GET /api/groupfolders` listing all group folders with their protection status
- API endpoint `GET /api/status` now emits `/files/<mountPoint>` aliases for group folder paths so the web UI badge system can match them by visible name
- ProtectionPropertyPlugin: removes the `D` flag from `oc:permissions` for protected folders so the Nextcloud desktop client does not attempt deletion locally

### Changed
- Desktop sync recovery: on a blocked DELETE or MOVE, the server updates the node's ETag and mtime so the sync client detects the server state as "newer" and restores the folder instead of showing a permanent sync error
- Database migrations consolidated from versions 1–4 into a single clean migration (Version 2); existing installations are not affected
- App version bumped to 2.0.0
- Admin list now shows the *visible* mount point name alongside internal `/__groupfolders/N` paths, making it easier to remember which folder is which

### Fixed
- Group folder path detection in ProtectionPlugin and ProtectionPropertyPlugin: DAV nodes backed by a group folder storage are now correctly resolved to `__groupfolders/N` by traversing the storage wrapper chain via `getWrapperStorage()` / `getFolderId()`
- Lock icon badge now appears on group folders in the web file browser (path alias fix in `/api/status`)
- COPY operations on group folders are now correctly blocked

---

## [1.0.0] - 2025-11-12

### Added
- Initial release
- Protect folders from delete/move/copy operations
- Two-layer protection system (WebDAV plugin + Storage wrapper)
- OCC commands for CLI management: `folder-protection:list`, `folder-protection:protect`, `folder-protection:unprotect`, `folder-protection:check`
- Web admin interface (Vue.js)
- Distributed cache support (Redis/Memcached) with 5-minute TTL
- Rate-limited Nextcloud notifications on blocked operations
- Database schema with indexed `path`, `file_id`, and `created_at` columns
