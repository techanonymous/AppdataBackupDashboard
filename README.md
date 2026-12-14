# AppdataBackupDashboard

An Unraid plugin that adds a dashboard for monitoring the
Appdata Backup plugin.

## Goals

- **Health and issues**: surface failed or partial backup runs, warnings and errors from the backup logs, and stale backups (no successful run within an expected window).
- **Coverage**: show which Docker containers and appdata folders are included, excluded or missing from backups.
- **Size and growth**: total backup size, per-container archive sizes, and how they change over time.
- **History**: recent runs with duration, outcome and retention status.
- **At a glance**: a compact widget on the Unraid Dashboard tab, plus a full page under Settings or Tools.

## Status

Early planning. Nothing to install yet.

## Planned layout

```
plugin/                 .plg installer manifest
src/                    files installed to /usr/local/emhttp/plugins/<name>/
  *.page                Unraid page definitions (dashboard tile and full page)
  include/              PHP helpers that read Appdata Backup config, logs and archives
  scripts/              shell helpers
  assets/               CSS and JS
```

## License

MIT, see [LICENSE](LICENSE).
