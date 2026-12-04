FROM ghcr.io/unb-libraries/drupal:11.x-1.x

ENV DRUPAL_REDIS_HOSTNAME=drupal-redis-lib-unb-ca
ENV ENABLE_NEWRELIC=false
ENV ENABLE_NEWRELIC_TRACING=false

COPY ./build /build
RUN $RSYNC_MOVE /build/scripts/ /scripts/&& \
  /scripts/linkDrupalCronEntryInitUnb.sh && \
  /scripts/linkDrupalJobEntryInitUnb.sh && \
  mkdir -p /app/php && \
  cp /build/php-src/ContainerStderrLogger.php \
     /build/php-src/services.yml \
     /build/php-src/global.settings.php \
     /app/php/

ARG BUILD_DATE
ARG VCS_REF=11.x-1.x-unblib
ARG VERSION
LABEL org.opencontainers.image.title="drupal" \
  org.opencontainers.image.description="docker-drupal is the base drupal image at UNB Libraries." \
  org.opencontainers.image.vendor="University of New Brunswick Libraries" \
  org.opencontainers.image.authors="UNB Libraries <libsupport@unb.ca>" \
  org.opencontainers.image.url="https://github.com/unb-libraries/docker-drupal" \
  org.opencontainers.image.source="https://github.com/unb-libraries/docker-drupal" \
  org.opencontainers.image.version="$VERSION" \
  org.opencontainers.image.revision="$VCS_REF" \
  org.opencontainers.image.created="$BUILD_DATE"

# pre-init.d stamps $settings['deployment_identifier'] (service-container / APCu / Twig
# cache key) from DRUPAL_DEPLOYMENT_IDENTIFIER, which each site sets in its own last layers:
#   ARG VERSION
#   ENV DRUPAL_DEPLOYMENT_IDENTIFIER=$VERSION
# Not set here with ONBUILD: that ran right after the site's FROM, so the per-build VERSION
# invalidated every cached layer of every site build. Unset => the pre-init step no-ops.
