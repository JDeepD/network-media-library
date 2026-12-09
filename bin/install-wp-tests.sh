#!/usr/bin/env bash

set -euo pipefail

if [[ $# -lt 3 || $# -gt 5 ]]; then
	echo "Usage: $0 <db-name> <db-user> <db-password> [db-host[:port]] [wp-version]" >&2
	exit 1
fi

db_name=$1
db_user=$2
db_password=$3
db_host=${4:-127.0.0.1}
wp_version=${5:-latest}

if [[ ! $db_name =~ ^[a-zA-Z0-9_]+$ ]]; then
	echo "Use letters, numbers, and underscores in the test database name." >&2
	exit 1
fi

if [[ $wp_version == latest ]]; then
	wp_version=$(curl -fsSL --retry 2 --connect-timeout 10 --speed-time 20 --speed-limit 1024 'https://api.wordpress.org/core/version-check/1.7/' |
		php -r '$data = json_decode( stream_get_contents( STDIN ), true ); echo $data["offers"][0]["version"] ?? "";')
fi

if [[ ! $wp_version =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]]; then
	echo "Could not resolve a stable WordPress release. Supply a version such as 7.1.5." >&2
	exit 1
fi

repo_dir=$(cd "$(dirname "$0")/.." && pwd)
tests_dir=${WP_TESTS_DIR:-"$repo_dir/.wp-tests"}
mkdir -p "$tests_dir"
tests_dir=$(cd "$tests_dir" && pwd)

# Keep WordPress and its matching test library together. A new release gets its own directory.
release_dir="$tests_dir/wordpress-$wp_version"
staging_dir=$(mktemp -d "$tests_dir/install.XXXXXX")
trap 'rm -rf "$staging_dir"' EXIT

if [[ ! -d "$release_dir" ]]; then
	mkdir "$staging_dir/release"
	curl -fsSL --retry 2 --connect-timeout 10 --speed-time 20 --speed-limit 1024 "https://wordpress.org/wordpress-$wp_version.tar.gz" -o "$staging_dir/wordpress.tar.gz"
	tar -xzf "$staging_dir/wordpress.tar.gz" -C "$staging_dir/release"


	# wordpress-develop tags major releases with a .0 patch number (7.2 is tagged 7.2.0).
	develop_tag=$wp_version
	if [[ $develop_tag =~ ^[0-9]+\.[0-9]+$ ]]; then
		develop_tag="$develop_tag.0"
	fi

	curl -fsSL --retry 2 --connect-timeout 10 --speed-time 20 --speed-limit 1024 "https://codeload.github.com/WordPress/wordpress-develop/tar.gz/refs/tags/$develop_tag" -o "$staging_dir/wordpress-develop.tar.gz"
	test_library="wordpress-develop-$develop_tag/tests/phpunit"
	tar -xzf "$staging_dir/wordpress-develop.tar.gz" -C "$staging_dir/release" --strip-components=3 "$test_library/includes" "$test_library/data"

	mv "$staging_dir/release" "$release_dir"
fi

# Pin the fixture to the same release used for the ACF integration tests.
scf_version=6.9.10
scf_release="secure-custom-fields-$scf_version"
if [[ ! -d "$tests_dir/$scf_release" ]]; then
	curl -fsSL --retry 2 --connect-timeout 10 --speed-time 20 --speed-limit 1024 "https://downloads.wordpress.org/plugin/secure-custom-fields.$scf_version.zip" -o "$staging_dir/secure-custom-fields.zip"
	unzip -q "$staging_dir/secure-custom-fields.zip" -d "$staging_dir"
	mv "$staging_dir/secure-custom-fields" "$tests_dir/$scf_release"
fi
printf '%s\n' "$scf_release" > "$staging_dir/scf-release-name"
mv "$staging_dir/scf-release-name" "$tests_dir/scf-release-name"

# Pin the fixture for the Distributor network connection tests.
distributor_version=2.3.2
distributor_release="distributor-$distributor_version"
if [[ ! -d "$tests_dir/$distributor_release" ]]; then
	curl -fsSL --retry 2 --connect-timeout 10 --speed-time 20 --speed-limit 1024 "https://github.com/10up/distributor/releases/download/$distributor_version/distributor.zip" -o "$staging_dir/distributor.zip"
	unzip -q "$staging_dir/distributor.zip" -d "$staging_dir"
	mv "$staging_dir/distributor" "$tests_dir/$distributor_release"
fi
printf '%s\n' "$distributor_release" > "$staging_dir/distributor-release-name"
mv "$staging_dir/distributor-release-name" "$tests_dir/distributor-release-name"

mysql_args=(--host="${db_host%:*}" --user="$db_user")
if [[ $db_host == *:* ]]; then
	mysql_args+=(--protocol=TCP --port="${db_host##*:}")
fi
mysql_client=$(command -v mysql || command -v mariadb || true)
if [[ -z $mysql_client ]]; then
	echo "Install a MySQL or MariaDB client (mysql or mariadb) to create the test database." >&2
	exit 1
fi
MYSQL_PWD="$db_password" "$mysql_client" "${mysql_args[@]}" --execute="CREATE DATABASE IF NOT EXISTS \`$db_name\`"

# Generate the config with quoted PHP literals so credentials can contain special characters.
php -r '
	$config = [
		"DB_NAME"         => $argv[1],
		"DB_USER"         => $argv[2],
		"DB_PASSWORD"     => $argv[3],
		"DB_HOST"         => $argv[4],
		"DB_CHARSET"      => "utf8mb4",
		"DB_COLLATE"      => "",
		"WP_TESTS_DOMAIN" => "example.org",
		"WP_TESTS_EMAIL"  => "admin@example.org",
		"WP_TESTS_TITLE"  => "Network Media Library Tests",
		"WP_DEBUG"        => true,
	];
	echo "<?php\n";
	foreach ( $config as $name => $value ) {
		printf( "define( %s, %s );\n", var_export( $name, true ), var_export( $value, true ) );
	}
	echo "define( \"WP_PHP_BINARY\", escapeshellarg( PHP_BINARY ) );\n";
	echo "define( \"ABSPATH\", __DIR__ . \"/wordpress/\" );\n";
	echo "\$table_prefix = \"wptests_\";\n";
' "$db_name" "$db_user" "$db_password" "$db_host" > "$staging_dir/wp-tests-config.php"

chmod 600 "$staging_dir/wp-tests-config.php"
mv "$staging_dir/wp-tests-config.php" "$release_dir/wp-tests-config.php"
printf '%s\n' "wordpress-$wp_version" > "$staging_dir/release-name"
mv "$staging_dir/release-name" "$tests_dir/release-name"

echo "WordPress $wp_version test library installed in $tests_dir."
