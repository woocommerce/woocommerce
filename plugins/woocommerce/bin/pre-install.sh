#!/usr/bin/env bash

# Git leaves the old PHPUnit vendor directory behind. Only clean it on install,
# when Composer will recreate any shared binaries that pointed into it.
legacy=bin/composer/phpunit
if [ -L "$legacy" ] || [ -e "$legacy/composer.json" ]; then
	exit 0
fi

if [ -d "$legacy/vendor" ]; then
	rm -rf "$legacy/vendor"
	rmdir "$legacy" 2>/dev/null || true
fi

# An interrupted install can leave proxies behind without the old vendor directory.
for binary in vendor/bin/phpunit vendor/bin/php-parse; do
	if [ -L "$binary" ]; then
		case "$(readlink "$binary")" in
			*"$legacy/vendor/"*) rm -f "$binary" ;;
		esac
	elif [ -f "$binary" ] && grep -Fq "$legacy/vendor/" "$binary"; then
		rm -f "$binary"
	fi
done
