#!/usr/bin/env sh
# Refuse to start in prod if development-only modules are enabled.
#
# DRUPAL_ALLOW_PROD_UI_MODULES set to any non-empty value permits field_ui and
# views_ui in prod. devel and dblog remain forbidden regardless.
if [ "$DEPLOY_ENV" = "prod" ]; then
  FORBID_MODULES="devel dblog"
  if [ -n "$DRUPAL_ALLOW_PROD_UI_MODULES" ]; then
    echo "[i] DRUPAL_ALLOW_PROD_UI_MODULES set; permitting field_ui and views_ui in prod."
  else
    FORBID_MODULES="$FORBID_MODULES field_ui views_ui"
  fi
  for MODULE in $FORBID_MODULES; do
    if ${DRUSH} pm:list --status=enabled --type=module --format=list | grep -q "^$MODULE$"; then
      echo "Error: Module '$MODULE' is enabled in production environment. Please disable it before deploying."
      exit 1
    fi
  done
fi
