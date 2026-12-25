<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Dumper;

use OCA\DbDump\Exception\DumpException;

/** Translates PDO driver options to options of the MySQL/MariaDB clients */
class MysqlSslOptions {
	private const FILES = [
		'SSL_CA' => 'ssl-ca',
		'SSL_CAPATH' => 'ssl-capath',
		'SSL_CERT' => 'ssl-cert',
		'SSL_KEY' => 'ssl-key',
		'SSL_CIPHER' => 'ssl-cipher',
	];

	/** Value of a MySQL specific PDO attribute. The PDO::MYSQL_* constants are deprecated since PHP 8.5. */
	public static function attribute(string $name): int {
		return class_exists(\Pdo\Mysql::class)
			? constant('Pdo\Mysql::ATTR_' . $name)
			: constant('PDO::MYSQL_ATTR_' . $name);
	}

	/**
	 * Options only known to one of the two clients are prefixed with "loose-",
	 * which makes the other one ignore them.
	 *
	 * @return array<string, string|null> option => value, null for flags
	 * @throws DumpException if an option has no equivalent
	 */
	public static function toClientOptions(array $driverOptions): array {
		$files = [];
		foreach (self::FILES as $attribute => $option) {
			$files[self::attribute($attribute)] = $option;
		}
		$verifyAttribute = self::attribute('SSL_VERIFY_SERVER_CERT');

		$options = [];
		$verify = null;
		foreach ($driverOptions as $attribute => $value) {
			if (isset($files[$attribute])) {
				$options[$files[$attribute]] = (string)$value;
			} elseif ($attribute === $verifyAttribute) {
				$verify = (bool)$value;
			} else {
				throw new DumpException('The entry ' . $attribute . ' of dbdriveroptions is not supported by the native tools.');
			}
		}

		// Same default as PHP: the certificate is verified if a CA is configured
		if ($verify ?? isset($options['ssl-ca'])) {
			$options['loose-ssl-verify-server-cert'] = null;
			$options['loose-ssl-mode'] = 'VERIFY_IDENTITY';
		} else {
			$options['loose-skip-ssl-verify-server-cert'] = null;
			if ($options !== ['loose-skip-ssl-verify-server-cert' => null]) {
				$options['loose-ssl-mode'] = 'REQUIRED';
			}
		}
		return $options;
	}
}
