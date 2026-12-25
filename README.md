# Database Dump für Nextcloud

Die App legt über den Nextcloud-Cron regelmäßig einen komprimierten Dump der Nextcloud-Datenbank auf dem Server ab und löscht alte Dumps.

- **Nextcloud:** 35
- **Datenbanken:** MySQL/MariaDB und SQLite. PostgreSQL, Oracle und Sharding werden nicht unterstützt.
- **Standardverzeichnis:** `<datadirectory>/dbdump`

> Die App sichert nur die Datenbank. Für ein vollständiges Backup brauchst du zusätzlich das Datenverzeichnis und `config/config.php`. Bewahre Kopien außerdem auf einem anderen System auf.

## Installation

```sh
make dist                                           # erzeugt build/dbdump.tar.gz
tar -xzf dbdump.tar.gz -C /pfad/zu/nextcloud/custom_apps   # oder apps/
chown -R www-data:www-data /pfad/zu/nextcloud/custom_apps/dbdump
sudo -u www-data php occ app:enable dbdump
```

Für ein Update den alten Ordner `dbdump` durch den neuen ersetzen und `occ upgrade` ausführen. Beim Deaktivieren oder Entfernen der App bleiben vorhandene Dumps erhalten.

## Konfiguration

In der Weboberfläche unter **Verwaltungseinstellungen → Datenbank-Dump** oder per `occ`:

| Schlüssel | Standard | Bedeutung |
|---|---|---|
| `directory` | leer | Absoluter Pfad, leer bedeutet `<datadirectory>/dbdump` |
| `retention` | `7` | Anzahl aufzubewahrender Dumps, mindestens 1 |
| `interval_hours` | `24` | Abstand zwischen zwei Dumps in Stunden, mindestens 1 |
| `method` | `auto` | `auto`, `native` oder `php` (nur MySQL/MariaDB) |

```sh
occ config:app:set dbdump retention --value=14
occ dbdump:run       # sofort einen Dump erstellen
occ dbdump:status    # Einstellungen, letzter Lauf, vorhandene Dumps
```

Im gewählten Verzeichnis legt die App eine `.htaccess` an, die den Webzugriff sperrt. Unter nginx wirkt sie nicht. Liegt das Datenverzeichnis dort im Webroot, muss der Zugriff in der nginx-Konfiguration gesperrt sein, wie es Nextcloud ohnehin empfiehlt.

### Zeitpunkt

- Die Hintergrundaufgaben sollten auf **Cron** stehen. Bei AJAX oder Webcron können große Dumps am Zeitlimit scheitern.
- Ab einem Intervall von 24 Stunden läuft der Dump im Wartungsfenster, falls `maintenance_window_start` in `config.php` gesetzt ist.
- Wird das Intervall per `occ` von mindestens 24 auf weniger Stunden gesenkt, bleibt der Job an das Wartungsfenster gebunden. Ändere es dann in der Weboberfläche.

### Methoden bei MySQL/MariaDB

- `native` nutzt `mariadb-dump` oder `mysqldump`. Die Programme müssen auf dem Server (bzw. im Nextcloud-Container) installiert sein.
- `php` kommt ohne externe Programme aus. Views und Trigger werden dabei mit einer Warnung übersprungen, Nextcloud selbst verwendet keine.
- `auto` versucht `native` und weicht bei Fehlern auf `php` aus. Fehlt das Programm dauerhaft, steht bei jedem Lauf eine Warnung im Log. Mit `php` als fester Einstellung entfällt sie.

SQLite wird unabhängig davon mit `VACUUM INTO` kopiert. Dafür wird vorübergehend zusätzlich Platz in Größe der unkomprimierten Datenbank benötigt.

## Logging

Die App schreibt mit `app=dbdump` in das normale Nextcloud-Log. Fehler und Warnungen erscheinen immer. Erfolgreiche Dumps haben das Level *Info* und werden beim Standard-Log-Level nicht geschrieben. So schaltest du sie nur für diese App frei:

```sh
occ config:system:get log.condition                               # vorhandene Einträge prüfen
occ config:system:set log.condition apps 0 --value=dbdump         # 0 durch den nächsten freien Index ersetzen
```

## Wiederherstellung

Vorher den Wartungsmodus einschalten und den aktuellen Stand der Datenbank sichern.

**MySQL/MariaDB** in eine leere Datenbank:

```sh
occ maintenance:mode --on
gunzip -c dbdump_<instanz>_<zeit>.sql.gz | mariadb -u nextcloud -p nextcloud
occ maintenance:mode --off
```

Dumps von neueren `mariadb-dump`-Versionen beginnen mit einer Zeile `/*M!999999\- enable the sandbox mode */`. Der `mysql`-Client und ältere MariaDB-Clients brechen daran ab. In dem Fall die Zeile entfernen: `gunzip -c … | tail -n +2 | mysql …`

**SQLite:**

```sh
occ maintenance:mode --on
rm -f data/owncloud.db-wal data/owncloud.db-shm
gunzip -c dbdump_<instanz>_<zeit>.sqlite.gz > data/owncloud.db   # Name laut dbname in config.php
occ maintenance:mode --off
```

Danach empfiehlt sich `occ maintenance:data-fingerprint`, damit die Sync-Clients den zurückgesetzten Stand erkennen.

## Entwicklung

```sh
make test                          # Unit-Tests (PHP 8.3 oder neuer)
make l10n                          # Übersetzungsdateien aus l10n/de.json erzeugen (Node.js)
tests/integration/run.sh           # Test gegen MariaDB und SQLite (Docker)
```

Lizenz: AGPL-3.0-or-later
