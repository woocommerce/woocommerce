#!/bin/sh
# Builds every WooCommerce admin and blocks script with @wordpress/build.
# A first pass scans the scripts that share code, so the second knows what
# goes into `wc-cart-checkout-base` (see getSharedModules() in targets.mjs).
set -e
cd "$( dirname "$0" )/.."
node bin/generate-packages.mjs --scan
WC_BUILD_SCAN=1 wp-build
node bin/generate-packages.mjs
wp-build
node bin/install-assets.mjs
