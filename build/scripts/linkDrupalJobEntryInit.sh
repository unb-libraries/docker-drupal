#!/usr/bin/env sh
# Lays out the steps drupalJobEntry.sh runs around every job task.
#
# job-bootstrap.d holds the setup a task needs to bootstrap Drupal, in order. Images built on
# this one add their own steps here or to job-teardown.d, and hooks for one task to
# jobs.d/<task>.d.
mkdir -p /scripts/job-bootstrap.d /scripts/job-teardown.d

for step in \
  52_process_container_yaml.sh \
  52_process_settings.sh \
  53_process_settings_tokens.sh \
  55_wait_for_mysql_server.sh \
  61_add_base_settings_include.sh \
  62_set_deployment_identifier.sh \
  71_set_public_file_permissions.sh \
  72_secure_config_sync_dir.sh \
  72_secure_filesystems.sh; do
  ln -s "/scripts/pre-init.d/$step" /scripts/job-bootstrap.d/
done
