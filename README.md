# Appdata Backup Dashboard

A read-only Unraid plugin that shows how your **Appdata Backup** backups are
doing: what's wrong, what's covered, how big the sets are, and when the backup
share will fill up. It adds a page under **Tools › Backups › Backup Dashboard** and a
tile on the Unraid **Dashboard** (7.2+).

It is a separate plugin. It never changes Appdata Backup's settings or touches
your backups; it only reads them.

![icon](icon.png)

## Screenshots

The screenshots use the test data in `tests/fixtures`, not a live server.

![Backup Dashboard, top of the page](docs/screenshots/overview-light.png)

| Dashboard tile, light theme | Dashboard tile, dark theme |
| --- | --- |
| ![Tile, light](docs/screenshots/tile-light.png) | ![Tile, dark](docs/screenshots/tile-dark.png) |

Full page: [light theme](docs/screenshots/page-light.png) · [dark theme](docs/screenshots/page-dark.png)

## What it shows

| Panel | From |
| --- | --- |
| **Overall status** with plain-English issues and recommendations | everything below |
| **Last backup, coverage, last set size, sets kept, destination free** | sets, logs, `df` |
| **Destination**: share usage, space retention needs, when it runs out | `config.json` retention, set sizes, free space |
| **Last 30 days** calendar, scheduled vs manual | set folder names + the cron schedule |
| **Backup sets** with duration, size, warnings, updates, deletions | each set's `backup.log` |
| **Largest containers**: archive size, backup time, container downtime, change since the previous set | `backup.log`, archive files, folder sizes |
| **Coverage**: archived / stop-only / skipped / no volumes / not in last run, appdata folders no container mounts, external data left out, exclusions | `docker inspect`, `config.json`, `backup.log` |
| **Configuration and verification**: archive verification, checksums per set, optional checksum check of the newest set | `config.json`, `checksums.sha256` |

### Issues it detects

Last run failed or never finished, a container that didn't restart, no
successful backup within the schedule (26 h for daily), schedule switched off,
retention that won't fit in the free space (and roughly when the share fills),
destination over 90% full, gaps between kept sets, warnings in the last log,
verification off or failed, checksums missing or not matching, containers not
in the last backup, appdata folders not in any backup, stop-only containers
whose data isn't backed up, flash zips piling up in the destination root, the
VM-metadata warning, long container downtime and empty archives.

## Install

In Unraid go to **Plugins › Install Plugin**, paste

```
https://raw.githubusercontent.com/techanonymous/AppdataBackupDashboard/main/AppdataBackupDashboard.plg
```

and click **Install**. Then open **Tools › Backups › Backup Dashboard**. Unraid checks
this repository for updates like any other plugin.

Requires Unraid 7.0 or later and the Appdata Backup plugin (tested with
2026.12.08). The Dashboard tile needs Unraid 7.2 or later.

## What it reads, and what it writes

Reads (never modifies):

- `/boot/config/plugins/appdata.backup/config.json`, `status.json` and `appdata_backup.cron`
- the destination folder: `ab_YYYYMMDD_HHMMSS[-failed]` sets, their `backup.log`, `checksums.sha256` and file sizes, and loose files in its root
- `/tmp/appdata.backup/ab.log` while a backup is running
- `docker ps` / `docker inspect` for container mounts
- the appdata source folders, sized by `du` in the background at idle CPU and I/O priority, at most every six hours

Writes only its own cache in `/tmp/abdashboard/` (RAM). The **Check
checksums** button runs `sha256sum -c` inside the newest set at idle priority;
it reads the files and writes its result to `/tmp/abdashboard/` only.

## Development

```
source/usr/local/emhttp/plugins/AppdataBackupDashboard/   installed files
  AppdataBackupDashboard.page        Tools page
  AppdataBackupDashboard_Tile.page   Dashboard tile (7.2+)
  include/logparse.php               backup.log parser
  include/sources.php                readers: sets, cron, docker, df, sizes
  include/model.php                  builds the dashboard model
  include/issues.php                 issue rules and overall status
  include/view.php                   page and tile HTML
  include/cache.php                  /tmp model cache
  data.php, verify.php               AJAX endpoints
  scripts/appdata_sizes.sh           background du
  scripts/verify_set.sh              on-demand checksum check
tests/                               core-PHP tests on a fixture from a real server
tools/abd-probe.php                  single-file, read-only probe (see below)
```

- `bash tests/run.sh` runs the tests (PHP 8.2+, no Composer).
- `php tests/preview.php > preview.html` renders the dashboard from the test fixture.
- `ssh tower php < tools/abd-probe.php` runs the whole model against a real
  server without installing anything and prints a JSON summary. Rebuild it
  with `bash tools/build-probe.sh` after changing anything under `include/`.

### Releasing

Add a `###YYYY.MM.DD###` block (or `YYYY.MM.DD.N` for a same-day fix) at the
top of `<CHANGES>` in `AppdataBackupDashboard.plg` and merge to `main`. That's
the whole release: when the top version has no release yet, the workflow
publishes it. Pushing a tag or Actions › release › Run workflow also work.

The release workflow runs the tests, builds `abdashboard.txz`, patches the
version, md5 and download URL in the plg on `main`, and publishes the release.

## License

MIT, see [LICENSE](LICENSE).
