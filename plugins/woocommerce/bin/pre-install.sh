#!/usr/bin/env sh

# Existing checkouts keep the ignored files of the removed PHPUnit bin namespace. Composer's bin
# plugin would treat them as an empty namespace and delete the shared binaries in vendor/bin.
legacy=bin/composer/phpunit
[ -e "$legacy/composer.json" ] && exit 0
rm -rf "$legacy"

# Binaries that point into the old namespace have to go too, so Composer links Core's copies.
for binary in vendor/bin/phpunit vendor/bin/php-parse; do
	if [ -f "$binary" ] && grep -Fq "$legacy/vendor/" "$binary"; then
		rm -f "$binary"
	fi
done
