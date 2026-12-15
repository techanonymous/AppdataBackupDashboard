#!/bin/bash
# Appdata Backup Dashboard: record container image versions.
# Set this as Appdata Backup's pre-run script (and post-run, to catch the
# updates it installs) so every backup set has a matching version record in
# /boot/config/plugins/AppdataBackupDashboard/versions. It only reads Docker
# and always exits 0, so it can never stop a backup.
timeout 60 php /usr/local/emhttp/plugins/AppdataBackupDashboard/scripts/record_versions.php 2>/dev/null
exit 0
