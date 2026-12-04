#!/usr/bin/env sh
# Adds UNB Libraries' steps to the job layout drupalJobEntry.sh runs (linkDrupalJobEntryInit.sh).

# Mail: postfix runs for the job, and its queue is sent before the pod ends.
ln -s /scripts/pre-init.d/20_enable_postfix.sh /scripts/job-bootstrap.d/
ln -s /scripts/flushEmailsFromPostfix.sh /scripts/job-teardown.d/50_flush_postfix_queue.sh

# Jobs do not report to New Relic.
ln -s /scripts/removeNewRelicIni.sh /scripts/job-bootstrap.d/21_remove_newrelic_ini.sh

# The private filesystem.
ln -s /scripts/pre-init.d/56_create_private_filesystem.sh /scripts/job-bootstrap.d/
