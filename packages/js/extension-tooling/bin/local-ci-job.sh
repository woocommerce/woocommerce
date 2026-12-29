#!/usr/bin/env bash
# Jobs that install their own dependencies must not mutate another rule's worktree.
set -euo pipefail

job=$1
server=
if [[ $job == phpunit ]]; then
	if [[ ${LOCAL_CI:-} != 1 || ! -f /.dockerenv || $EUID == 0 ]]; then
		echo 'Run PHPUnit as a non-root user in a dedicated Docker image with gh local-ci --docker.' >&2
		exit 1
	fi
	tools=(git jq curl tar mysqld mysql mysqladmin composer svn wp)
else
	tools=(git jq curl zip unzip npm)
fi
for tool in "${tools[@]}"; do
	command -v "$tool" >/dev/null || { echo "Missing $tool for the $job job." >&2; exit 1; }
done
[[ $2 != --check ]] || exit 0

work=$(mktemp -d)
cleanup() {
	if [[ -n $server ]]; then
		kill "$server" 2>/dev/null || true
		wait "$server" || true
	fi
	rm -rf -- "$work"
}
trap cleanup EXIT
work=$(cd "$work" && pwd -P)
# Another user can own the Docker checkout. Git only reads this exception from a config file.
checkout=$(pwd -P)
git config --file "$work/gitconfig" --add safe.directory "$checkout"
git config --file "$work/gitconfig" --add safe.directory "$checkout/.git"
GIT_CONFIG_GLOBAL="$work/gitconfig" git -c advice.detachedHead=false clone -q --no-local "$checkout" "$work/plugin"
cd "$work/plugin"

if [[ $job == qit-package ]]; then
	# Run the checker from the woocommerce/.github commit that the plugin's PR
	# workflow pins, including package discovery and both reporters.
	url=https://raw.githubusercontent.com/woocommerce/.github/$3/actions/plugin-release-tools/qit-prepare.sh
	curl --fail --silent --show-error --proto '=https' --max-time 60 --retry 2 -o "$work/check.sh" "$url"
	RUNNER_TEMP="$work" PLUGIN_SLUG="$2" bash "$work/check.sh" check
	exit 0
fi

[[ $job == phpunit ]]
export LEG=$2 RUN_UNIT_TESTS=1
export WP_CORE_DIR="$work/wordpress" WP_TESTS_DIR="$work/wordpress-tests-lib" WC_CORE_DIR="$work/woocommerce"
mkdir "$work/ini"
jq -r '(.config.woo.phpunit.ini // "") | split(",")[]' package.json > "$work/ini/plugin.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$work/ini"
PHP_VERSION=$(jq -er .php <<< "$LEG")
WP_VERSION=$(jq -er .wp <<< "$LEG")
WC_VERSION=$(jq -er .wc <<< "$LEG")
export PHP_VERSION WP_VERSION WC_VERSION
[[ $(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;') == "$PHP_VERSION" ]]
jq -e '.coverage == false and .provision == "install" and .pluginVersions == {}' <<< "$LEG" >/dev/null

# The installer recreates its database. Give it a new server reachable only
# on a private socket inside this job, never a developer's existing server.
socket="$work/mysql.sock"
mysqld --no-defaults --initialize-insecure --datadir="$work/data"
mysqld --no-defaults --datadir="$work/data" --socket="$socket" --skip-networking --mysqlx=OFF --secure-file-priv=NULL --pid-file="$work/mysql.pid" &
server=$!
for ((i=0; i<60; i++)); do
	kill -0 "$server"
	mysqladmin --no-defaults -uroot --socket="$socket" ping 2>/dev/null && break
	sleep 1
done
mysql --no-defaults -uroot --socket="$socket" -e "ALTER USER 'root'@'localhost' IDENTIFIED BY 'root'"

composer install --prefer-dist --no-progress --no-ansi --no-interaction --optimize-autoloader --ignore-platform-reqs
export PATH="$PWD/vendor/bin:$PATH"
bash bin/install.sh wordpress_test root root "localhost:$socket" "$WP_VERSION" "$WC_VERSION"
if jq -e .floor <<< "$LEG" >/dev/null; then
	# shellcheck disable=SC2016
	php -r 'require getenv("WP_CORE_DIR") . "/wp-includes/version.php"; exit(version_compare($wp_version, $argv[1], "==") ? 0 : 1);' "$WP_VERSION"
	installed=$(awk '/^[[:space:]]*\*[[:space:]]*Version:/{print $NF; exit}' "$WC_CORE_DIR/woocommerce.php")
	# shellcheck disable=SC2016
	php -r 'exit(version_compare($argv[1], $argv[2], "==") ? 0 : 1);' "$installed" "$WC_VERSION"
fi

while IFS= read -r -d '' pair; do
	export "${pair?}"
done < <(jq -j '.env | to_entries[] | select(.key | test("^[A-Z][A-Z0-9_]*$")) | "\(.key)=\(.value)\u0000"' <<< "$LEG")
script=$(jq -er .script <<< "$LEG")
composer run "$script" --
if [[ -f bin/hooks/php-tests.sh ]]; then
	SUITE=unit WOO_PHPUNIT_SCRIPT="$script" bash bin/hooks/php-tests.sh
fi
