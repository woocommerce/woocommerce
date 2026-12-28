#!/usr/bin/env sh

# Composer relinks binaries after dumping the autoloader during an install or update.
# The hooks clear WC_COMPOSER_INSTALL before any standalone dump, including the
# one in the release build where bin/ is excluded.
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
