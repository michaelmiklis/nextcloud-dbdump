#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
# Installs the packaged app in Nextcloud with MariaDB and SQLite, creates dumps
# with every method and compares the restored data with the original.
# KEEP=1 leaves the containers running (http://localhost:8081 and :8082, admin / Adm1n-test-pw!).
set -euo pipefail
cd "$(dirname "$0")/../.."

db_password='p"a\b#c'
admin=(-e NEXTCLOUD_ADMIN_USER=admin -e NEXTCLOUD_ADMIN_PASSWORD='Adm1n-test-pw!')

# in_container SERVICE COMMAND...; passes stdin on
in_container() { local service=$1; shift; docker exec -i "dbdump-test-$service" "$@"; }
occ() { local service=$1; shift; docker exec -u www-data "dbdump-test-$service" php occ "$@"; }
sql() { in_container db mariadb -uroot -proot-test --default-character-set=utf8mb4 "$@"; }
remove() {
	docker rm -fv dbdump-test-db dbdump-test-mysql dbdump-test-sqlite >/dev/null 2>&1 || true
	docker network rm dbdump-test >/dev/null 2>&1 || true
}
fail() { echo "FAILED: $*" >&2; exit 1; }
cleanup() { [ "${KEEP:-0}" = 1 ] || remove; }
trap cleanup EXIT

pids=()
mkdir -p build
make dist >/dev/null
remove
docker network create dbdump-test >/dev/null
docker run -d --name dbdump-test-db --network dbdump-test -e MARIADB_ROOT_PASSWORD=root-test \
	-e MARIADB_DATABASE=nextcloud -e MARIADB_USER=nextcloud -e MARIADB_PASSWORD="$db_password" mariadb:11.8 >/dev/null
docker run -d --name dbdump-test-sqlite --network dbdump-test -p 127.0.0.1:8082:80 "${admin[@]}" \
	-e SQLITE_DATABASE=nextcloud nextcloud:35-apache >/dev/null
for _ in $(seq 60); do
	in_container db healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break
	sleep 1
done
docker run -d --name dbdump-test-mysql --network dbdump-test -p 127.0.0.1:8081:80 "${admin[@]}" \
	-e MYSQL_HOST=dbdump-test-db -e MYSQL_DATABASE=nextcloud -e MYSQL_USER=nextcloud -e MYSQL_PASSWORD="$db_password" \
	nextcloud:35-apache >/dev/null

for service in mysql sqlite; do
	(
		# "installed: true" is reported before the installer has created the first files.
		# The entrypoint only replaces itself with Apache once everything is finished.
		ready=0
		for _ in $(seq 90); do
			[ "$(in_container "$service" cat /proc/1/comm </dev/null 2>/dev/null)" = apache2 ] && ready=1 && break
			sleep 2
		done
		[ "$ready" = 1 ] || fail "$service: container did not become ready"
		occ "$service" status | grep 'installed: true' >/dev/null || fail "$service: Nextcloud is not installed"
		docker exec -i -u www-data "dbdump-test-$service" tar xzf - -C custom_apps < build/dbdump.tar.gz
		occ "$service" app:enable dbdump
	) &
	pids+=($!)
done
for pid in "${pids[@]}"; do wait "$pid" || fail 'installation'; done

echo '== Test data'
sql nextcloud <<'SQL'
CREATE TABLE oc_dbdump_parent (id INT PRIMARY KEY) ENGINE=InnoDB;
CREATE TABLE oc_dbdump_test (
	id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
	parent INT NULL,
	t LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
	b LONGBLOB NULL, v VARBINARY(20) NULL, bits BIT(10) NULL,
	d DECIMAL(30,10) NULL, f DOUBLE NULL, ts TIMESTAMP NULL, dt DATETIME(6) NULL,
	g INT AS (`odd ``name` * 2) VIRTUAL, s INT AS (`odd ``name` * 3) STORED,
	`odd ``name` INT DEFAULT 5,
	FOREIGN KEY (parent) REFERENCES oc_dbdump_parent (id)
) ENGINE=InnoDB;
INSERT INTO oc_dbdump_parent VALUES (0), (1);
INSERT INTO oc_dbdump_test (parent, t, b, v, bits, d, f, ts, dt) VALUES
	(1, 'äöü 😀 ''"\\ \n\r\t \0 \Z %_', 0x00FF1A275C, '', b'1010000001', 12345678901234567890.0123456789, 0.1, '2026-03-29 01:30:00', '2026-01-01 00:00:00.123456'),
	(0, '', '', 0x00, 0, -1, -1.5e-300, NULL, NULL),
	(NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL),
	(1, REPEAT('😀', 600000), REPEAT(0x00FF, 1000000), NULL, NULL, 0, 0, NULL, NULL);
INSERT INTO oc_dbdump_test (t, b) SELECT CONCAT('row ', seq), UNHEX(SHA2(seq, 256)) FROM seq_1_to_20000;
SQL

# Checksums of all tables except the one that contains the status of the last run
checksums() {
	sql -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema = '$1' AND table_name <> 'oc_appconfig' ORDER BY 1" |
		while read -r table; do echo "CHECKSUM TABLE \`$table\` EXTENDED;"; done |
		sql -N "$1" | sed "s/^$1\.//"
}

check_mysql() {
	local method=$1 expected=$2 output file
	occ mysql config:app:set dbdump method --value="$method" >/dev/null
	checksums nextcloud > build/before.txt
	output=$(occ mysql dbdump:run) || fail "$method: $output"
	echo "$output"
	[[ $output == *"method $expected)"* ]] || fail "$method: unexpected method"
	file=${output%% (*}
	checksums nextcloud > build/source.txt
	diff build/before.txt build/source.txt || fail "$method: the source database changed during the test"
	sql -e 'DROP DATABASE IF EXISTS restored; CREATE DATABASE restored'
	in_container mysql gunzip -c "$file" | sql restored
	checksums restored > build/after.txt
	if ! diff build/before.txt build/after.txt; then
		for database in nextcloud restored; do
			in_container db mariadb-dump -uroot -proot-test --skip-extended-insert --skip-comments --hex-blob "$database" > "build/$database.sql"
		done
		diff build/nextcloud.sql build/restored.sql | cut -c1-300 | head -n 40 || true
		fail "$method: restored data differs"
	fi
	[ "$(wc -l < build/before.txt)" -gt 50 ] || fail 'too few tables compared'
	echo "OK: $method restored identically ($(wc -l < build/before.txt | tr -d ' ') tables)"
}

echo '== MariaDB, PHP (the image does not contain mariadb-dump)'
check_mysql php php
echo '== MariaDB, automatic with fallback'
check_mysql auto php
echo '== MariaDB, native'
in_container mysql sh -c 'apt-get update -qq && apt-get install -y -qq mariadb-client' >/dev/null 2>&1 || fail 'could not install mariadb-client'
check_mysql native native
check_mysql auto native

echo '== Nextcloud on the restored database'
sql -e "GRANT ALL ON restored.* TO 'nextcloud'@'%'"
occ mysql config:system:set dbname --value=restored >/dev/null
occ mysql user:list | grep admin >/dev/null || fail 'Nextcloud does not work with the restored database'
occ mysql config:system:set dbname --value=nextcloud >/dev/null
echo 'OK'

echo '== SQLite'
output=$(occ sqlite dbdump:run) || fail "$output"
echo "$output"
in_container sqlite sh -c "gunzip -c '${output%% (*}' | head -c 15" | grep 'SQLite format 3' >/dev/null || fail 'not an SQLite database'

echo '== Cron and retention'
for service in mysql sqlite; do
	occ "$service" config:app:set dbdump retention --value=2 >/dev/null
	for _ in 1 2 3; do occ "$service" dbdump:run >/dev/null; done
	[ "$(in_container "$service" sh -c 'ls data/dbdump/*.gz | wc -l')" -eq 2 ] || fail "$service: retention"
	last=$(in_container "$service" sh -c 'ls data/dbdump/*.gz | tail -1')
	docker exec -u www-data "dbdump-test-$service" php cron.php 'OCA\DbDump\BackgroundJob\DumpJob'
	[ "$(in_container "$service" sh -c 'ls data/dbdump/*.gz | tail -1')" != "$last" ] || fail "$service: cron did not create a dump"
done
echo 'All integration tests passed.'
