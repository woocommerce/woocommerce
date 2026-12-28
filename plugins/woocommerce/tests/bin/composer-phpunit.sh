#!/usr/bin/env bash
# Requires jq and a completed composer install. Run with composer test:composer-bin.
set -euo pipefail

root=$(cd "$(dirname "$0")/../.." && pwd)
fixture=$(mktemp -d)
trap 'rm -rf "$fixture"' EXIT
cd "$fixture"
unset COMPOSER
export CI=1 COMPOSER_DISABLE_NETWORK=1 COMPOSER_HOME="$fixture/home"

# Exercise Core's real Composer hooks with local packages and no network.
mkdir -p bin/composer/phpunit bin/composer/other tool
cp "$root"/bin/*.sh bin/
jq --arg plugin "$root/vendor/bamarni/composer-bin-plugin" --arg tool "$fixture/tool" '{
	scripts, config, extra: {"bamarni-bin": .extra["bamarni-bin"]},
	"minimum-stability": "dev",
	repositories: [{type: "path", url: $plugin}, {type: "path", url: $tool}, {"packagist.org": false}],
	require: {"bamarni/composer-bin-plugin": "*"}
}' "$root/composer.json" > composer.json
echo '{"name":"test/tools","version":"1.0.0","bin":["phpunit","php-parse"]}' > tool/composer.json
for binary in phpunit php-parse; do
	printf '#!/bin/sh\necho %s\n' "$binary" > "tool/$binary"
	chmod +x "tool/$binary"
done
composer install --no-scripts --quiet
# The first checkout has only the legacy tool. The second also has a Core copy.
composer require 'test/tools:*' --no-install --no-scripts --quiet
test ! -e vendor/test/tools
legacy=bin/composer/phpunit
echo '{"repositories":[{"packagist.org":false}]}' > bin/composer/other/composer.json

for command in update install; do
	# Simulate a checkout where the old namespace installed the shared binaries first.
	jq '{repositories, require: {"test/tools": "*"}}' composer.json > "$legacy/composer.json"
	rm -f vendor/bin/phpunit vendor/bin/php-parse
	composer bin phpunit install --quiet
	grep -q 'bin/composer/phpunit' vendor/bin/phpunit
	cp vendor/bin/phpunit old-proxy
	mv "$legacy/composer.json" local.json
	rm "$legacy/composer.lock"

	composer install --download-only --quiet
	cmp old-proxy vendor/bin/phpunit
	# The release build dumps the autoloader after excluding bin/.
	mv bin/pre-install.sh pre-install.sh
	composer dump-autoload --no-dev --quiet
	mv pre-install.sh bin/pre-install.sh
	cmp old-proxy vendor/bin/phpunit
	composer "$command" --dry-run --quiet
	cmp old-proxy vendor/bin/phpunit
	composer update --lock --no-install --no-audit --quiet
	test "$(vendor/bin/phpunit)" = phpunit
	test "$(vendor/bin/php-parse)" = php-parse
	test -f bin/composer/other/composer.lock
	cmp old-proxy vendor/bin/phpunit

	echo local > "$legacy/phpunit.xml"
	composer "$command" --quiet
	test "$(cat "$legacy/phpunit.xml")" = local
	test ! -e "$legacy/vendor"
	test ! -e "$legacy/composer.json"
	test "$(vendor/bin/phpunit)" = phpunit
	test "$(vendor/bin/php-parse)" = php-parse
done

# Retry after an interruption between removing the old vendor directory and its proxies.
cp old-proxy vendor/bin/phpunit
ln -sf "../../$legacy/vendor/test/tools/php-parse" vendor/bin/php-parse
composer install --quiet
test "$(vendor/bin/phpunit)" = phpunit
test "$(vendor/bin/php-parse)" = php-parse

# An explicitly configured namespace and its installed files belong to the developer.
cp local.json "$legacy/composer.json"
composer bin phpunit install --quiet
echo local > "$legacy/vendor/marker"
composer install --quiet
cmp local.json "$legacy/composer.json"
test "$(cat "$legacy/vendor/marker")" = local
