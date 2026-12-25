<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Service;

use OCA\DbDump\Dumper\IDumper;
use OCA\DbDump\Dumper\MysqlNativeDumper;
use OCA\DbDump\Dumper\MysqlPhpDumper;
use OCA\DbDump\Dumper\SqliteDumper;
use OCA\DbDump\Exception\AlreadyRunningException;
use OCA\DbDump\Exception\DumpException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use OCP\Util;
use Psr\Log\LoggerInterface;

class DumpService {
	private const HTACCESS = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n";

	public function __construct(
		private ConfigService $configService,
		private RetentionService $retentionService,
		private MysqlNativeDumper $nativeDumper,
		private MysqlPhpDumper $phpDumper,
		private SqliteDumper $sqliteDumper,
		private IConfig $config,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Creates a dump and removes outdated ones. The result is logged and stored
	 * as last run, also in case of an error.
	 *
	 * @return array{success: bool, time: int, duration: float, method: string, file: string, size: int, error: string}
	 * @throws \Throwable
	 */
	public function run(): array {
		if (Util::isFunctionEnabled('set_time_limit')) {
			@set_time_limit(0);
		}
		$result = [
			'success' => false,
			'time' => $this->timeFactory->getTime(),
			'duration' => 0.0,
			'method' => '',
			'file' => '',
			'size' => 0,
			'error' => '',
		];
		$start = microtime(true);
		$lock = null;

		try {
			$this->configService->assertValid();
			$params = ConnectionParams::fromConfig($this->config);
			$directory = $this->prepareDirectory($this->configService->getDirectory());
			$lock = $this->lock($directory);

			$file = $this->createDump($params, $directory, $result['method']);
			$result['success'] = true;
			$result['file'] = $file;
			$result['size'] = (int)filesize($file);
			$result['duration'] = round(microtime(true) - $start, 1);
			$this->configService->setLastRun($result);
			$this->logger->info('Database dump {file} created ({size}, {duration} s, method {method})', [
				'file' => $file,
				'size' => Util::humanFileSize($result['size']),
				'duration' => $result['duration'],
				'method' => $result['method'],
			]);
			$this->prune($directory);
			return $result;
		} catch (AlreadyRunningException $e) {
			$this->logger->warning($e->getMessage());
			throw $e;
		} catch (\Throwable $e) {
			$result['error'] = $e->getMessage();
			$result['duration'] = round(microtime(true) - $start, 1);
			$this->logger->error('Database dump failed: ' . $e->getMessage(), ['exception' => $e]);
			$this->configService->setLastRun($result);
			throw $e;
		} finally {
			if ($lock !== null) {
				fclose($lock);
			}
		}
	}

	private function prepareDirectory(string $directory): string {
		if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
			throw new DumpException('Could not create the directory ' . $directory);
		}
		if (!is_writable($directory)) {
			throw new DumpException('The directory ' . $directory . ' is not writable.');
		}
		$htaccess = $directory . '/.htaccess';
		if (!file_exists($htaccess) && @file_put_contents($htaccess, self::HTACCESS) === false) {
			throw new DumpException('Could not write ' . $htaccess);
		}
		return $directory;
	}

	/** @return resource */
	private function lock(string $directory) {
		$lock = @fopen($directory . '/.dbdump_' . $this->configService->getInstanceId() . '.lock', 'c');
		if ($lock === false) {
			throw new DumpException('Could not create the lock file in ' . $directory);
		}
		if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
			fclose($lock);
			throw $wouldBlock
				? new AlreadyRunningException('Another database dump is already running.')
				: new DumpException('Could not lock the directory ' . $directory);
		}
		return $lock;
	}

	/** Creates the dump under a temporary name and returns the path of the finished file */
	private function createDump(ConnectionParams $params, string $directory, string &$method): string {
		$prefix = $directory . '/dbdump_' . $this->configService->getInstanceId() . '_';
		$partial = $prefix . 'current.partial';

		do {
			$target = $prefix . gmdate('Ymd-His') . ($params->type === 'sqlite' ? '.sqlite.gz' : '.sql.gz');
		} while (file_exists($target) && sleep(1) === 0);

		$dumpers = $this->getDumpers($params);
		try {
			foreach ($dumpers as $i => $dumper) {
				$method = $dumper->getName();
				// May be left over from an aborted run or the previous method
				@unlink($partial);
				try {
					$dumper->dump($params, $partial);
					break;
				} catch (\Throwable $e) {
					if (!isset($dumpers[$i + 1])) {
						throw $e;
					}
					$this->logger->warning('Database dump using the method {method} failed, trying {next}: ' . $e->getMessage(), [
						'method' => $method,
						'next' => $dumpers[$i + 1]->getName(),
					]);
				}
			}
			if (!rename($partial, $target)) {
				throw new DumpException('Could not rename the dump to ' . $target);
			}
		} finally {
			@unlink($partial);
		}
		return $target;
	}

	/** @return non-empty-list<IDumper> in the order in which they should be tried */
	private function getDumpers(ConnectionParams $params): array {
		if ($params->type === 'sqlite') {
			return [$this->sqliteDumper];
		}
		return match ($this->configService->getMethod()) {
			'native' => [$this->nativeDumper],
			'php' => [$this->phpDumper],
			default => [$this->nativeDumper, $this->phpDumper],
		};
	}

	private function prune(string $directory): void {
		$pruned = $this->retentionService->prune($directory, $this->configService->getInstanceId(), $this->configService->getRetention());
		if ($pruned['deleted'] !== []) {
			$this->logger->info('Outdated database dumps deleted: {files}', ['files' => implode(', ', $pruned['deleted'])]);
		}
		if ($pruned['failed'] !== []) {
			$this->logger->warning('Outdated database dumps could not be deleted: {files}', ['files' => implode(', ', $pruned['failed'])]);
		}
	}
}
