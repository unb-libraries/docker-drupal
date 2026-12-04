#!/usr/bin/env sh
# Runs one Drupal job task in a pod of its own, apart from nginx and php-fpm.
#
#   /scripts/drupalJobEntry.sh <task> [task arguments]
#
# A task is a script in /scripts/jobs.d/<task>.sh. The job:
#   1. sets PHP's memory_limit from the container's memory limit (sizePhpMemoryForJob.sh);
#   2. runs /scripts/job-bootstrap.d/*.sh in order, the setup every task needs;
#   3. runs the task with its arguments;
#   4. runs the task's hooks, /scripts/jobs.d/<task>.d/*.sh, when the task succeeded;
#   5. always runs /scripts/job-teardown.d/*.sh, whose failures never change the job's status.
#
# The first failing step ends the job with that step's status. A stop ends it after the
# teardown: SIGQUIT, the stop signal the image inherits from nginx, with 131, and SIGTERM with 143.
set -eu

# As the container's first process the shell would ignore stop signals and never reap drush's
# batch workers, so the job runs under tini, which forwards signals to the whole process group.
if [ "$$" -eq 1 ] && [ -x /sbin/tini ]; then
  exec /sbin/tini -g -- "$0" "$@"
fi

JOB_TASKS_DIR=/scripts/jobs.d

list_tasks() {
  for script in "$JOB_TASKS_DIR"/*.sh; do
    [ -e "$script" ] || continue
    printf '  %s\n' "$(basename "$script" .sh)"
  done
}

if [ $# -eq 0 ]; then
  echo "Usage: $0 <task> [task arguments]. Tasks:" >&2
  list_tasks >&2
  exit 64
fi

JOB_TASK=$1
shift
case "$JOB_TASK" in
  '' | .* | */*) JOB_TASK_VALID=no ;;
  *) JOB_TASK_VALID=yes ;;
esac
if [ "$JOB_TASK_VALID" = no ] || [ ! -x "$JOB_TASKS_DIR/$JOB_TASK.sh" ]; then
  echo "Unknown job task '$JOB_TASK'. Tasks:" >&2
  list_tasks >&2
  exit 64
fi
export JOB_TASK

JOB_START=$(date +%s)

run_steps() {
  for step in "$1"/*.sh; do
    [ -e "$step" ] || continue
    echo "[job] $(basename "$step")"
    "$step"
  done
}

teardown() {
  status=$?
  trap - EXIT
  for step in /scripts/job-teardown.d/*.sh; do
    [ -e "$step" ] || continue
    echo "[job] $(basename "$step")"
    "$step" || echo "[job] $(basename "$step") failed; the job's status stays $status" >&2
  done
  echo "[job] $JOB_TASK finished in $(($(date +%s) - JOB_START))s with status $status"
  exit "$status"
}
trap teardown EXIT
trap 'exit 131' QUIT
trap 'exit 143' TERM
trap 'exit 130' INT

echo "[job] $JOB_TASK starting"
/scripts/sizePhpMemoryForJob.sh
run_steps /scripts/job-bootstrap.d
"$JOB_TASKS_DIR/$JOB_TASK.sh" "$@"
run_steps "$JOB_TASKS_DIR/$JOB_TASK.d"
