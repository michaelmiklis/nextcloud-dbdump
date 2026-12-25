<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Dumper;

use OCA\DbDump\Exception\DumpException;
use OCA\DbDump\Service\ConnectionParams;
use Psr\Log\LoggerInterface;

/** Dumps MySQL/MariaDB without external tools */
class MysqlPhpDumper implements IDumper {
	private const MAX_INSERT_BYTES = 1024 * 1024;
	private const BINARY_TYPES = '/^(binary|varbinary|tinyblob|blob|mediumblob|longblob|bit|vector|geometry|point|linestring|polygon|multi\w+|geomcollection|geometrycollection)\b/i';

	public function __construct(
		private LoggerInterface $logger,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'php';
	}

	#[\Override]
	public function dump(ConnectionParams $params, string $target): void {
		$pdo = $this->connect($params);
		$writer = new GzipWriter($target);

		$writer->write(
			"-- Nextcloud dbdump\n"
			. '-- Server version: ' . $pdo->query('SELECT VERSION()')->fetchColumn() . "\n\n"
			. "SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT, @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS, @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION;\n"
			. "SET NAMES utf8mb4;\n"
			. "SET @OLD_TIME_ZONE=@@TIME_ZONE, TIME_ZONE='+00:00';\n"
			. "SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0;\n"
			. "SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;\n"
			. "SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n"
		);

		$skipped = [];
		foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(\PDO::FETCH_NUM) as [$table, $type]) {
			if (in_array($type, ['BASE TABLE', 'SYSTEM VERSIONED'], true)) {
				$this->dumpTable($pdo, $writer, $table);
			} else {
				$skipped[] = $table;
			}
		}
		foreach ($pdo->query('SHOW TRIGGERS')->fetchAll(\PDO::FETCH_NUM) as $trigger) {
			$skipped[] = $trigger[0];
		}

		$writer->write(
			"\nSET TIME_ZONE=@OLD_TIME_ZONE;\n"
			. "SET SQL_MODE=@OLD_SQL_MODE;\n"
			. "SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS;\n"
			. "SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS;\n"
			. "SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT, CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS, COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION;\n"
			. "\n-- Dump completed\n"
		);
		$writer->finish();

		if ($skipped !== []) {
			$this->logger->warning('The PHP dump method only supports tables, views and triggers were skipped: {names}', ['names' => implode(', ', $skipped)]);
		}
	}

	private function connect(ConnectionParams $params): \PDO {
		$dsn = 'mysql:dbname=' . $params->dbName . ';charset=utf8mb4';
		if ($params->socket !== null) {
			$dsn .= ';unix_socket=' . $params->socket;
		} else {
			$dsn .= ';host=' . $params->host . ($params->port !== null ? ';port=' . $params->port : '');
		}
		$pdo = new \PDO($dsn, $params->user, $params->getPassword(), [
			\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
			\PDO::ATTR_STRINGIFY_FETCHES => true,
		] + $params->getDriverOptions());

		// The empty SQL mode makes quoting and SHOW CREATE TABLE independent of the server configuration
		$pdo->exec("SET SESSION sql_mode='', time_zone='+00:00', net_write_timeout=600, sql_quote_show_create=1");
		$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
		$pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
		return $pdo;
	}

	private function dumpTable(\PDO $pdo, GzipWriter $writer, string $table): void {
		$quotedTable = $this->quoteName($table);
		$create = $pdo->query('SHOW CREATE TABLE ' . $quotedTable)->fetch(\PDO::FETCH_NUM)[1];
		$writer->write("\nDROP TABLE IF EXISTS " . $quotedTable . ";\n" . $create . ";\n");

		$select = $names = $binary = [];
		foreach ($pdo->query('SHOW COLUMNS FROM ' . $quotedTable)->fetchAll(\PDO::FETCH_ASSOC) as $column) {
			// DEFAULT_GENERATED only marks a default expression
			if (preg_match('/\b(VIRTUAL|STORED|PERSISTENT)\b/i', $column['Extra'])) {
				continue;
			}
			$name = $this->quoteName($column['Field']);
			$isBinary = preg_match(self::BINARY_TYPES, $column['Type']) === 1;
			$names[] = $name;
			$binary[] = $isBinary;
			$select[] = $isBinary ? 'HEX(' . $name . ')' : $name;
		}

		$insert = 'INSERT INTO ' . $quotedTable . ' (' . implode(',', $names) . ") VALUES\n";
		$buffer = '';
		$attribute = MysqlSslOptions::attribute('USE_BUFFERED_QUERY');
		$pdo->setAttribute($attribute, false);
		$rows = $pdo->query('SELECT ' . implode(',', $select) . ' FROM ' . $quotedTable);
		while (($row = $rows->fetch(\PDO::FETCH_NUM)) !== false) {
			$values = [];
			foreach ($row as $i => $value) {
				$values[] = match (true) {
					$value === null => 'NULL',
					$binary[$i] => $value === '' ? "''" : '0x' . $value,
					default => $pdo->quote($value),
				};
			}
			$tuple = '(' . implode(',', $values) . ')';
			if ($buffer !== '' && strlen($buffer) + strlen($tuple) > self::MAX_INSERT_BYTES) {
				$writer->write($insert . $buffer . ";\n");
				$buffer = '';
			}
			$buffer .= ($buffer === '' ? '' : ",\n") . $tuple;
		}
		if (!in_array($rows->errorCode(), [null, '', '00000'], true)) {
			throw new DumpException('Reading table ' . $table . ' failed: ' . implode(' ', $rows->errorInfo()));
		}
		$rows->closeCursor();
		$pdo->setAttribute($attribute, true);
		if ($buffer !== '') {
			$writer->write($insert . $buffer . ";\n");
		}
	}

	private function quoteName(string $name): string {
		return '`' . str_replace('`', '``', $name) . '`';
	}
}
