<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Dumper;

use OCA\DbDump\Exception\DumpException;
use OCA\DbDump\Service\ConnectionParams;
use OCP\IBinaryFinder;
use OCP\ITempManager;
use OCP\Util;

class MysqlNativeDumper implements IDumper {
	public function __construct(
		private IBinaryFinder $binaryFinder,
		private ITempManager $tempManager,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'native';
	}

	#[\Override]
	public function dump(ConnectionParams $params, string $target): void {
		if (!Util::isFunctionEnabled('proc_open')) {
			throw new DumpException('The PHP function proc_open is disabled.');
		}
		$binary = $this->binaryFinder->findBinaryPath('mariadb-dump') ?: $this->binaryFinder->findBinaryPath('mysqldump');
		if ($binary === false) {
			throw new DumpException('Neither mariadb-dump nor mysqldump was found.');
		}

		$optionFile = $this->tempManager->getTemporaryFile('.cnf');
		if ($optionFile === false) {
			throw new DumpException('Could not create a temporary file.');
		}
		try {
			chmod($optionFile, 0600);
			$content = self::buildOptionFile($params);
			if (file_put_contents($optionFile, $content) !== strlen($content)) {
				throw new DumpException('Could not write a temporary file.');
			}
			$this->execute([
				$binary,
				'--defaults-file=' . $optionFile, // has to be the first argument
				'--single-transaction',
				'--quick',
				'--hex-blob',
				'--no-tablespaces',
				'--default-character-set=utf8mb4',
				// Only known to the MySQL variant
				'--loose-column-statistics=0',
				'--loose-set-gtid-purged=OFF',
				'--',
				$params->dbName,
			], $target);
		} finally {
			@unlink($optionFile);
		}
	}

	public static function buildOptionFile(ConnectionParams $params): string {
		$options = ['user' => $params->user, 'password' => $params->getPassword()];
		$socket = $params->socket;
		if ($socket === null && $params->port === null && $params->host === 'localhost') {
			// Prefer the socket PHP uses, the default of the client may differ
			$phpSocket = (string)ini_get('pdo_mysql.default_socket');
			$socket = $phpSocket !== '' && file_exists($phpSocket) ? $phpSocket : null;
		}
		if ($socket !== null) {
			$options['socket'] = $socket;
			$options['protocol'] = 'socket';
		} else {
			$options['host'] = trim($params->host, '[]');
			if ($params->port !== null) {
				$options['port'] = (string)$params->port;
				$options['protocol'] = 'tcp';
			}
		}
		$options += MysqlSslOptions::toClientOptions($params->getDriverOptions());

		$content = "[client]\n";
		foreach ($options as $name => $value) {
			$content .= $value === null ? $name . "\n" : $name . '="' . self::escape($value) . "\"\n";
		}
		return $content;
	}

	private static function escape(#[\SensitiveParameter] string $value): string {
		return strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']);
	}

	/** @param list<string> $command */
	private function execute(array $command, string $target): void {
		$writer = new GzipWriter($target);
		// A file instead of a pipe, so that the process cannot block on it
		$stderr = tmpfile();
		if ($stderr === false) {
			throw new DumpException('Could not create a temporary file.');
		}
		$process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $stderr], $pipes);
		if (!is_resource($process)) {
			throw new DumpException('Could not start ' . $command[0]);
		}

		$tail = '';
		try {
			while (!feof($pipes[1])) {
				$chunk = fread($pipes[1], 1024 * 1024);
				if ($chunk === false) {
					throw new DumpException('Could not read the output of ' . $command[0]);
				}
				$writer->write($chunk);
				$tail = substr($tail . $chunk, -200);
			}
		} catch (\Throwable $e) {
			proc_terminate($process);
			throw $e;
		} finally {
			fclose($pipes[1]);
			$exitCode = proc_close($process);
		}

		if ($exitCode !== 0) {
			throw new DumpException(basename($command[0]) . ' failed with exit code ' . $exitCode . ': ' . self::getErrorMessage($stderr));
		}
		if (!str_contains($tail, '-- Dump completed')) {
			throw new DumpException('The output of ' . basename($command[0]) . ' is incomplete.');
		}
		$writer->finish();
	}

	/** @param resource $stderr */
	private static function getErrorMessage($stderr): string {
		// The relevant message is at the end
		fseek($stderr, max(0, fstat($stderr)['size'] - 2000));
		$lines = explode("\n", trim((string)stream_get_contents($stderr)));
		// Expected warnings about options only the other client knows
		return implode("\n", array_filter($lines, static fn (string $line): bool => !str_contains($line, 'loose-')));
	}
}
