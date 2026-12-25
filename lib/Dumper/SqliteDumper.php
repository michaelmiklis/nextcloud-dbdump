<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Dumper;

use OCA\DbDump\Exception\DumpException;
use OCA\DbDump\Service\ConnectionParams;

class SqliteDumper implements IDumper {
	#[\Override]
	public function getName(): string {
		return 'sqlite';
	}

	#[\Override]
	public function dump(ConnectionParams $params, string $target): void {
		if (!is_file($params->sqlitePath)) {
			throw new DumpException('The SQLite database ' . $params->sqlitePath . ' was not found.');
		}

		$copy = $target . '.tmp';
		try {
			// VACUUM INTO accepts an existing file if it is empty
			if (!@touch($copy) || !chmod($copy, 0600)) {
				throw new DumpException('Could not create ' . $copy);
			}
			$pdo = $this->open($params->sqlitePath);
			$pdo->exec('VACUUM INTO ' . $pdo->quote($copy));
			$pdo = null;

			$pdo = $this->open($copy);
			$check = $pdo->query('PRAGMA quick_check')->fetchColumn();
			$pdo = null;
			if ($check !== 'ok') {
				throw new DumpException('The integrity check of the database copy failed: ' . $check);
			}
			$this->compress($copy, $target);
		} finally {
			foreach (['', '-journal', '-wal', '-shm'] as $suffix) {
				@unlink($copy . $suffix);
			}
		}
	}

	private function open(string $path): \PDO {
		return new \PDO('sqlite:' . $path, null, null, [
			\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
			\PDO::ATTR_TIMEOUT => 60,
		]);
	}

	private function compress(string $source, string $target): void {
		$file = fopen($source, 'rb');
		if ($file === false) {
			throw new DumpException('Could not read ' . $source);
		}
		$writer = new GzipWriter($target);
		while (!feof($file)) {
			$chunk = fread($file, 1024 * 1024);
			if ($chunk === false) {
				throw new DumpException('Could not read ' . $source);
			}
			$writer->write($chunk);
		}
		fclose($file);
		$writer->finish();
	}
}
