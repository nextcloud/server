#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

set -euo pipefail

php -r '
	require "lib/base.php";
	if (!(\OCP\Server::get(\OC\Security\Bruteforce\Backend\IBackend::class) instanceof \OC\Security\Bruteforce\Backend\MemoryCacheBackend)) {
		fwrite(STDERR, "Expected the Redis-backed brute-force backend\n");
		exit(1);
	}
'

php occ config:system:set auth.bruteforce.protection.enabled --type=boolean --value=true
php occ config:system:set auth.bruteforce.protection.testing --type=boolean --value=true
php occ config:system:set trusted_domains 1 --value=127.0.0.1

token=$(NC_PASS=admin php occ user:auth-tokens:add --no-interaction --password-from-env --name=redis-webdav-ci admin | tail -n 1)
token_id=$(php occ user:auth-tokens:list --output=json admin | php -r '
	foreach (json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR) as $token) {
		if ($token["name"] === "redis-webdav-ci") {
			echo $token["id"];
			exit;
		}
	}
	fwrite(STDERR, "Cannot find the WebDAV test token\n");
	exit(1);
')

log=$(mktemp)
php -S 127.0.0.1:8080 >"$log" 2>&1 &
server_pid=$!
cleanup() {
	local result=$?
	kill "$server_pid" 2>/dev/null || true
	wait "$server_pid" 2>/dev/null || true
	if [[ $result != 0 ]]; then
		cat "$log" >&2
	fi
	rm -f "$log"
}
trap cleanup EXIT

base_url=http://127.0.0.1:8080
curl --silent --show-error --fail --retry 5 --retry-connrefused "$base_url/status.php" >/dev/null

assert_status() {
	local expected=$1 status
	status=$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' \
		--user "admin:$token" --request PROPFIND --header 'Depth: 0' "$base_url/remote.php/webdav/")
	if [[ "$status" != "$expected" ]]; then
		printf 'Expected WebDAV HTTP %s, got %s\n' "$expected" "$status" >&2
		return 1
	fi
}

assert_status 207
php occ user:auth-tokens:delete admin "$token_id"
assert_status 401
