# Appdata Backup Dashboard

An Unraid plugin that shows how your **Appdata Backup** backups are
doing: what's wrong, what's covered, how big the sets are, and when the backup
share will fill up. It adds a page under **Tools › Backups › Backup Dashboard** and a
tile on the Unraid **Dashboard** (7.2+).

It is a separate plugin and only reads your backups; it never changes or
deletes them. It changes Appdata Backup's settings in one case only: when you
press **Set up for me**, which sets the pre-run script, post-run script and
**Include extra files** (after saving a copy of the settings, and never
replacing a script you already set). See
[What it reads, and what it writes](#what-it-reads-and-what-it-writes).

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
VM-metadata warning, long container downtime and empty archives. A failed
container image update is never one of these criticals: it happens after the
archives are written, so it is reported as a warning and the run still counts
as a successful backup. Every issue is recomputed live from the current
server state, so it disappears as soon as the situation does; issues that
have been showing for more than a day carry a *Seen since* date so you can
tell a fresh problem from an old one you are living with.

## Install

In Unraid go to **Plugins › Install Plugin**, paste

```
https://raw.githubusercontent.com/techanonymous/AppdataBackupDashboard/main/AppdataBackupDashboard.plg
```

and click **Install**. Then open **Tools › Backups › Backup Dashboard**. Unraid checks
this repository for updates like any other plugin.

**One-click setup.** The first time you open the dashboard, the Issues list
shows **Record container versions with each backup** with a **Set up for me**
button. Press it once and the dashboard sets Appdata Backup's pre-run and
post-run script and **Include extra files** for you (see
[Container version record](#container-version-record)). It copies Appdata
Backup's settings to `config.json.bak-abd-YYYYMMDD-HHMMSS` first, never
replaces a script you already set, and won't run while a backup is running.
That is the whole setup. If you have Appdata Backup's settings page open in another tab, reload
it before saving there, or it will write back the old values.

Requires Unraid 7.0 or later and the Appdata Backup plugin (tested with
2026.12.08). The Dashboard tile needs Unraid 7.2 or later.

## What it reads, and what it writes

Reads:

- `/boot/config/plugins/appdata.backup/config.json` (changed only by **Set up for me**, below), `status.json` and `appdata_backup.cron`
- the destination folder: `ab_YYYYMMDD_HHMMSS[-failed]` sets, their `backup.log`, `checksums.sha256` and file sizes, and loose files in its root
- `/tmp/appdata.backup/ab.log` while a backup is running
- `docker ps` / `docker inspect` for container mounts, images and their version labels
- the appdata source folders, sized by `du` in the background at idle CPU and I/O priority, at most every six hours

Writes its own cache in `/tmp/abdashboard/` (RAM), a container version
record on the flash drive (below), the issues you acknowledge in
`/boot/config/plugins/AppdataBackupDashboard/acks.json`, and when each
issue was first seen in `seen.json` next to it (a few writes a day at most).

It changes Appdata Backup's `config.json` only when you press **Set up for
me**, and then only `preRunScript` and `postRunScript` (each only if empty)
and `includeFiles` (adds the versions folder). It first copies the file to
`config.json.bak-abd-YYYYMMDD-HHMMSS` next to it, and refuses while a backup
is running. Nothing else in Appdata Backup's settings or your backup sets is
ever changed.

The **Check checksums** button runs
`sha256sum -c` inside the newest set at idle priority; it reads the files and
writes its result to `/tmp/abdashboard/` only.

### Container version record

Appdata Backup's log says a container was updated but not from which version
to which, and Docker forgets the old version once an update is installed. So
the plugin keeps its own record in
`/boot/config/plugins/AppdataBackupDashboard/versions/`:

- `current.json`: every container's image, tag, short image ID and version
  (from the image's version label, e.g. linuxserver's `build_version`; images
  without one are identified by tag and image ID)
- `history.json`: each change, old → new, with the time it was seen

It is written by Appdata Backup's pre-run script (the versions each backup
is made from) and post-run script (the versions its updates installed), and
only rewritten when something changed. There is no timer, so updates you
install by hand show up as the "before" version at the next backup. To set
it up, press **Set up for me** on the dashboard, or do it by hand:

1. In Appdata Backup, set the **pre-run script** to
   `/usr/local/emhttp/plugins/AppdataBackupDashboard/scripts/record_versions.sh`
   and the **post-run script** too (that is what records old → new). The
   script only reads Docker and always exits 0, so it never stops a backup.
2. Add `/boot/config/plugins/AppdataBackupDashboard/versions` to **Include
   extra files**, so every set holds the versions it was made from.

The **Container updates** panel then shows old → new for each update. The
record is kept if the plugin is removed.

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
