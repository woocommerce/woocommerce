#!/usr/bin/env bash

# Git leaves the old PHPUnit vendor directory behind. Only clean it on install,
# when Composer will recreate any shared binaries that pointed into it.
legacy=bin/composer/phpunit
if [ -d "$legacy/vendor" ] && [ ! -L "$legacy" ] && [ ! -e "$legacy/composer.json" ]; then
	rm -rf "$legacy/vendor"
	rmdir "$legacy" 2>/dev/null || true
	for binary in vendor/bin/phpunit vendor/bin/php-parse; do
		if [ ! -e "$binary" ] || grep -q 'bin/composer/phpunit' "$binary"; then
			rm -f "$binary"
		fi
	done
fi
