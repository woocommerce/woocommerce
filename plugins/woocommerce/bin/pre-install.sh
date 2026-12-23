#!/usr/bin/env bash

# Existing checkouts keep the ignored vendor directory of the removed bin/composer/phpunit namespace.
# `composer bin all install` would uninstall its packages and delete the shared vendor/bin/phpunit with
# them, so remove it first. Binaries that belong to Core stay, as `composer update --no-install` would
# not link them again.
if [ -d bin/composer/phpunit ]; then
	rm -rf bin/composer/phpunit
	for binary in vendor/bin/phpunit vendor/bin/php-parse; do
		if [ ! -e "$binary" ] || grep -q 'bin/composer/phpunit' "$binary"; then
			rm -f "$binary"
		fi
	done
fi
