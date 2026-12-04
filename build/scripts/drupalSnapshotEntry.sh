#!/usr/bin/env sh
set -e

# Creates a named, self-describing snapshot after bootstrapping Drupal the way the cron job does.
# The snapshot itself is the snapshot job task, /scripts/jobs.d/snapshot.sh, which takes the same
# options; /scripts/drupalJobEntry.sh snapshot runs it with the job bootstrap instead.

# Cron is an efficient way to bootstrap Drupal without duplicating code.
# Skipping the cron itself at the end.
rm /scripts/pre-init.cron.d/94_drupal_cron.sh
/scripts/drupalCronEntry.sh

exec /scripts/jobs.d/snapshot.sh "$@"
