#!/usr/bin/env sh

# Bamarni treats even a directory without a manifest as a namespace. On a
# lock-only update this would uninstall the old PHPUnit binaries without relinking them.
if [ ! -d bin/composer/phpunit ] || [ -f bin/composer/phpunit/composer.json ]; then
	exec composer bin all "$@"
fi

status=0
for manifest in bin/composer/*/composer.json; do
	[ -f "$manifest" ] || continue
	namespace=${manifest%/composer.json}
	composer bin "${namespace##*/}" "$@" || status=$?
done
exit "$status"
