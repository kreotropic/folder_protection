# Folder Protection for Nextcloud

Protect critical folders from accidental deletion, moving, or copying - preventing server crashes from massive file operations.

## Problem Solved

When users move 300GB+ folders, Nextcloud servers can crash or become unresponsive. This app prevents such operations on designated folders.

## Features

- Block delete, move, and copy of protected folders — protecting a subfolder also implicitly protects all its parent folders
- Two-layer protection (WebDAV + Storage layer)
- External storage support (SMB, S3, local mount, WebDAV, etc.)
- Team folder support (protect any team folder from the admin panel without being a member)
- Distributed cache support (Redis/Memcached) for performance
- OCC commands for CLI management
- Web admin interface with tree-based folder picker (multi-select, expand/collapse)
- Dashboard widget listing all protected folders
- Track who protected each folder and why — editable inline at any time
- Desktop client aware: protected folders have the `D` (delete) permission removed so the desktop sync client never attempts deletion. Move operations are blocked with a descriptive 403 error, shown in the "Not Synced" activity panel
- Mass deletion guard: content inside a protected folder stays deletable, but a user who deletes too much of it in a short time (configurable number of items and/or size within a number of minutes) is stopped, their desktop client restores what was removed locally, and they can restore the deleted items from a notification

## Installation

### Via App Store (Recommended)
1. Go to **Apps** in your Nextcloud
2. Search for "Folder Protection"
3. Click **Install**

### Manual Installation
```bash
cd /path/to/nextcloud/apps
git clone https://github.com/kreotropic/folder_protection.git folder_protection
php occ app:enable folder_protection
```

> **Note:** compiled JavaScript is included in the repository, so `npm install`/`npm run build` are only needed if you modify the frontend source.

## Usage

### Web Interface
Go to **Settings → Administration → Folder Protection**

### OCC Commands

Paths are stored **without the username** — use `/files/foldername`, not `/files/username/foldername`.

```bash
# List all protected folders
php occ folder-protection:list

# Protect a folder
php occ folder-protection:protect "/files/important" --reason="Critical data"

# Protect a team folder (use the numeric ID shown in the admin panel)
php occ folder-protection:protect "/__groupfolders/1" --reason="Shared data"

# Remove protection by ID (use list to find the ID)
php occ folder-protection:unprotect 1

# Check if a path is protected
php occ folder-protection:check "/files/important"

# Clear notification rate-limit cache (useful after testing)
php occ folder-protection:clear-notifications

# Mass deletion guard: list the stops (add --all for ended ones), end one
php occ folder-protection:guard:list
php occ folder-protection:guard:end 12
# ... without changing any etag (the user's client is not told to re-read anything)
php occ folder-protection:guard:end 12 --no-touch
```

### App settings without a page

| Key | Default | What it does |
|---|---|---|
| `guard_dirs_max` | 5000 | Folders the mass deletion guard records per stop, so that only the stopped user's desktop client re-reads them. Past it, that client re-reads the whole protected folder once. |
| `subtree_touch_max_nodes` | 0 (off) | For desktop clients older than 3.4.4 only: when a deletion of a protected folder is refused, also give up to that many entries below it a new etag, so that those clients restore the content too. Every client of every user of the storage downloads them again. |

Set them with `php occ config:app:set folder_protection <key> --value=<n> --type=integer`.

### Team folders
If the [Team folders](https://github.com/nextcloud/groupfolders) app (formerly Group folders) is installed, the "Add folder protection" dialog shows a **Team folders** tab where you can protect any team folder without being a member of it.

### External Storage
Folders inside external storage mounts (SMB, S3, local mount, WebDAV, etc.) are fully supported. Protect the mount path as it appears in the user's files, e.g. `/files/myexternal`.

## Known Limitations

- **Protection is path-based, not per-user.** A protected path like `/files/reports` applies to every user who has a folder at that path. There is no way to protect a folder for one user without also protecting the same-named folder for all other users.

- **"Copy" button hidden in bulk selection** when any protected folder is included, even alongside non-protected ones. Copying a protected folder is blocked server-side anyway; hiding the button avoids a confusing error. To copy non-protected items, deselect any protected folders first.

- **Deletion is always reverted automatically.** The server rejects DELETE and the folder reappears on the next sync. For regular protected folders the desktop client also suppresses the delete attempt entirely (no `D` permission). For team folders the folder is re-mounted from the database regardless.

- **The content of a protected folder can be deleted; only the folder itself cannot.** Protected folders are meant to be working folders. When a protected folder is deleted in Windows Explorer and it goes to the Recycle Bin, the desktop client restores it with all its content. When Explorer deletes it permanently instead (Shift+Delete, or a folder too large for the Recycle Bin), it removes the files one by one and the desktop client deletes them on the server one by one; only the folder survives. The mass deletion guard (admin settings) stops this after the configured limit, and everything deleted goes to the trash bin. The guard also covers a subfolder deleted in one go (for example sent to the Recycle Bin, which reaches the server as a single DELETE): it counts everything inside it and refuses the deletion before anything is deleted when that goes over a limit. A single file may still cross the size limit, so large files stay deletable. The guard counts deletions made through WebDAV (desktop clients and the web interface), and only the user who was stopped can restore the items from their notification, because the trash bin restores as the logged-in user. The content can also be copied and moved out freely. A move out, and a rename or move inside protected folders, counts as a deletion for the guard, so mass moves and mass renames are stopped the same way; moved items are not in the trash bin, so "Restore deleted items" does not bring them back.

- **Dragging a regular protected folder is blocked cleanly.** The desktop client sends a single `MOVE` request; the server rejects it and nothing is left behind.

- **Dragging a protected team folder, or cut-and-paste of any protected folder, leaves a spurious local copy.** In these cases the client sends `MKCOL` at the destination then `DELETE` at the source. The server blocks both, but the local OS copy is already created before the server responds. The sync client marks it as a sync error and does not remove it after "Sync Now". **Workaround:** delete the spurious copy manually in Explorer or Finder: the client will send `DELETE` to the server, receive a 404, and clear the error. The original protected folder is unaffected.

## Translations

The app interface is available in:

- **English** (default)
- **Portuguese (Portugal)** / Português (Portugal)
- **German** / Deutsch
- **Spanish** / Español
- **French** / Français

Contributions for additional languages are welcome — add a `l10n/<locale>.json` and the corresponding `l10n/<locale>.js` file.

## Requirements

- Nextcloud 33–35
- PHP 8.3 or later
- Redis or Memcached recommended (app works without it, using in-process cache). The mass deletion guard needs a memory cache (Redis or APCu) to count deletions.

## License

AGPL-3.0

## Development

### Tests

Development dependencies (PHPUnit) are not shipped — install them first:

```bash
composer install
```

Tests must run **inside the Nextcloud environment** (the `OCP\` namespace is provided by the server's autoloaders), e.g. inside your Nextcloud container or on the host where Nextcloud is installed.

```bash
# Unit tests (no running server required)
vendor/bin/phpunit -c phpunit.xml

# Integration tests — drive real WebDAV operations against a running server.
# Provide the target server and an admin account via environment variables:
FP_TEST_BASE_URL=http://localhost \
FP_TEST_USER=admin \
FP_TEST_PASSWORD=your-admin-password \
  vendor/bin/phpunit -c phpunit.integration.xml
```

Integration tests are skipped automatically if `FP_TEST_PASSWORD` is not set. They
create and clean up their own folders/protections, but expect a team folder named `team`
and an `exttest` external storage to exist for the group-folder/external-storage cases.
`build/nc-instance.sh` brings up a disposable instance of each supported Nextcloud
version with both fixtures already in place and runs the two suites against it — see
[build/README.md](build/README.md).

### Frontend build

Compiled JavaScript is committed to the repository, so a build is only needed when you
change the Vue/JS sources under `src/`:

```bash
npm install
npm run build      # production build
npm run dev        # watch mode
npm run lint       # ESLint (@nextcloud/eslint-config); needs Node 22.14 or later
```

## Contributing

Pull requests welcome! Please open an issue first to discuss significant changes.
See [Development](#development) above for how to run the tests.

## Screenshots

![Admin Interface](screenshots/Admin_Interface-2.6.0.png)

![Add Protection Dialog](screenshots/Add_Protection_Interface-2.6.0.png)

![Folder Tree Picker](screenshots/Folder_Picker-2.6.0.png)

![Single Protected Folder](screenshots/Protected_Folder-2.6.0.png)

![Mass Deletion Guard](screenshots/Mass_Deletion_Guard-2.6.0.png)

![Dashboard Widget](screenshots/Widget-2.6.0.png)

*The snapshots above demonstrate the admin panel listing, the "add protection" form with the tree-based folder picker, protected folders in Files, the mass deletion guard settings with a paused user, and the dashboard widget. These images are picked up by the App Store crawler to showcase the app.*

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for the full version history.

## Support

- Issues: [GitHub Issues](https://github.com/kreotropic/folder_protection/issues)
- Forum: [Nextcloud Community](https://help.nextcloud.com)

## Author

Ricardo Ferreira
