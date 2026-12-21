#!/usr/bin/env bash

# Existing checkouts keep the ignored vendor directory of the removed bin/composer/phpunit namespace.
# `composer bin all install` would uninstall its packages and delete the shared vendor/bin/phpunit with
# them, so remove it first. The install that follows links Core's own binaries again.
if [ -d bin/composer/phpunit ]; then
	rm -rf bin/composer/phpunit vendor/bin/phpunit vendor/bin/php-parse
fi
