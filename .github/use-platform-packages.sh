#!/usr/bin/env bash
# Tests on MongoDB run with the core that has the services for it
set -euo pipefail

composer require --no-update --no-interaction \
    "se7enxweb/exponential-platform-dxp-core:${CORE_VERSION:-dev-services-on-mongodb as 6.0.0.99}" \
    "se7enxweb/doctrine-schema:${DOCTRINE_SCHEMA_VERSION:-6.x-dev}" \
    "se7enxweb/doctrine-migrations:${DOCTRINE_MIGRATIONS_VERSION:-6.x-dev}"
