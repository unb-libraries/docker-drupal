#!/usr/bin/env sh
# Runs Drupal's cron.
set -eu
# DRUSH holds the command and its options, so it is split into words on purpose.
# shellcheck disable=SC2086
$DRUSH core-cron
