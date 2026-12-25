<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Service;

use OCA\DbDump\Exception\DumpException;
use OCP\IConfig;

/**
 * Database connection settings from config.php, interpreted in the same way as
 * \OC\DB\ConnectionFactory does. The password is private so that it does not
 * end up in logged stack traces.
 */
class ConnectionParams {
	public function __construct(
		public readonly string $type,
		public readonly string $host,
		public readonly ?int $port,
		public readonly ?string $socket,
		public readonly string $user,
		#[\SensitiveParameter]
		private readonly string $password,
		public readonly string $dbName,
		private readonly array $driverOptions,
		public readonly string $sqlitePath,
	) {
	}

	/** @throws DumpException */
	public static function fromConfig(IConfig $config): self {
		$type = $config->getSystemValueString('dbtype', 'sqlite');
		$type = $type === 'sqlite3' ? 'sqlite' : $type;
		if (!in_array($type, ['mysql', 'sqlite'], true)) {
			throw new DumpException('Database type "' . $type . '" is not supported, only MySQL/MariaDB and SQLite are.');
		}
		if ($config->getSystemValue('dbsharding', []) !== []) {
			throw new DumpException('Database sharding is not supported.');
		}

		[$host, $port, $socket] = self::splitHost($config->getSystemValueString('dbhost', ''));
		$dbName = $config->getSystemValueString('dbname', 'owncloud');
		$dataDirectory = $config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data');
		$driverOptions = $config->getSystemValue('dbdriveroptions', []);

		return new self(
			$type,
			$host,
			$port,
			$socket,
			$config->getSystemValueString('dbuser', ''),
			$config->getSystemValueString('dbpassword', ''),
			$dbName,
			is_array($driverOptions) ? $driverOptions : [],
			$dataDirectory . '/' . $dbName . '.db',
		);
	}

	/** @return array{0: string, 1: ?int, 2: ?string} host, port, socket */
	public static function splitHost(string $host): array {
		if (preg_match('/^(.*):([^\]:]+)$/', $host, $matches)) {
			return is_numeric($matches[2])
				? [$matches[1], (int)$matches[2], null]
				: [$matches[1], null, $matches[2]];
		}
		return [$host, null, null];
	}

	public function getPassword(): string {
		return $this->password;
	}

	public function getDriverOptions(): array {
		return $this->driverOptions;
	}
}
