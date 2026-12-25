# Database Dump for Nextcloud

This app uses the Nextcloud cron to regularly write a compressed dump of the Nextcloud database to the server and deletes old dumps.

- **Nextcloud:** 35
- **Databases:** MySQL/MariaDB and SQLite. PostgreSQL, Oracle and sharding are not supported.
- **Default directory:** `<datadirectory>/dbdump`

> The app only backs up the database. A complete backup also needs the data directory and `config/config.php`. Keep copies on a different system as well.

## Installation

Run in the Nextcloud directory (use `apps` if there is no `custom_apps`):

```sh
curl -fL https://github.com/michaelmiklis/nextcloud-dbdump/releases/latest/download/dbdump.tar.gz -o /tmp/dbdump.tar.gz
sudo -u www-data tar -xzf /tmp/dbdump.tar.gz -C custom_apps
sudo -u www-data php occ app:enable dbdump
```

To update, replace the old `dbdump` folder with the new one and run `occ upgrade`. Existing dumps are kept when the app is disabled or removed.

## Configuration

In the web interface under **Administration settings → Database dump** or using `occ`:

| Key | Default | Meaning |
|---|---|---|
| `directory` | empty | Absolute path, empty means `<datadirectory>/dbdump` |
| `retention` | `7` | Number of dumps to keep, at least 1 |
| `interval_hours` | `24` | Hours between two dumps, at least 1 |
| `method` | `auto` | `auto`, `native` or `php` (MySQL/MariaDB only) |

```sh
occ config:app:set dbdump retention --value=14
occ dbdump:run       # create a dump now
occ dbdump:status    # settings, last run, existing dumps
```

The app creates an `.htaccess` file in the chosen directory that blocks web access. It has no effect with nginx. If the data directory is inside the web root there, access has to be blocked in the nginx configuration, as Nextcloud recommends anyway.

### Schedule

- Background jobs should be set to **Cron**. With AJAX or Webcron, large dumps may hit the time limit.
- With an interval of 24 hours or more, the dump runs in the maintenance window if `maintenance_window_start` is set in `config.php`.
- If the interval is lowered from 24 hours or more to less than 24 hours using `occ`, the job stays bound to the maintenance window. Use the web interface for this change.

### Methods for MySQL/MariaDB

- `native` uses `mariadb-dump` or `mysqldump`. They must be installed on the server (or in the Nextcloud container).
- `php` works without external programs. Views and triggers are skipped with a warning, Nextcloud itself does not use any.
- `auto` tries `native` and falls back to `php` on errors. If the program is permanently missing, every run logs a warning. Setting the method to `php` avoids that.

SQLite databases are always copied using `VACUUM INTO`. This temporarily needs additional disk space of the size of the uncompressed database.

## Logging

The app writes to the regular Nextcloud log with `app=dbdump`. Errors and warnings appear with the default log level. Successful dumps have the level *Info*, which is not written by default. To enable it for this app only:

```sh
occ config:system:get log.condition                               # check existing entries
occ config:system:set log.condition apps 0 --value=dbdump         # replace 0 with the next free index
```

## Restore

Back up the current state of the database first.

**MySQL/MariaDB**, into an empty database:

```sh
occ maintenance:mode --on
gunzip -c dbdump_<instance>_<time>.sql.gz | mariadb -u nextcloud -p nextcloud
occ maintenance:mode --off
```

Dumps created by recent `mariadb-dump` versions start with the line `/*M!999999\- enable the sandbox mode */`. The `mysql` client and older MariaDB clients fail on it. In that case, remove the line: `gunzip -c … | tail -n +2 | mysql …`

**SQLite:**

```sh
occ maintenance:mode --on
rm -f data/owncloud.db-wal data/owncloud.db-shm
gunzip -c dbdump_<instance>_<time>.sqlite.gz > data/owncloud.db   # file name according to dbname in config.php
occ maintenance:mode --off
```

Afterwards, run `occ maintenance:data-fingerprint` so that the sync clients detect the restored state.

## Development

```sh
make dist                          # build build/dbdump.tar.gz
make test                          # unit tests (PHP 8.3 or newer)
make l10n                          # generate translation files from l10n/de.json (Node.js)
tests/integration/run.sh           # test with MariaDB and SQLite (Docker)
```

To publish a release, update the version in `appinfo/info.xml` and `CHANGELOG.md`, commit, and push a matching tag. GitHub Actions runs all tests and creates the release only if they pass:

```sh
git tag v1.0.0
git push origin v1.0.0
```

License: AGPL-3.0-or-later
