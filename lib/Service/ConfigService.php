<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Service;

use OCP\AppFramework\Services\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;

class ConfigService {
	public const METHODS = ['auto', 'native', 'php'];
	public const DEFAULT_RETENTION = 7;
	public const DEFAULT_INTERVAL_HOURS = 24;

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
		private IUserManager $userManager,
		private DirectoryValidator $directoryValidator,
	) {
	}

	/** The directory as configured, empty for the default */
	public function getConfiguredDirectory(): string {
		return trim($this->appConfig->getAppValueString('directory'));
	}

	public function getDefaultDirectory(): string {
		return $this->getDataDirectory() . '/dbdump';
	}

	/** @throws \InvalidArgumentException */
	public function getDirectory(): string {
		return $this->validateDirectory($this->getConfiguredDirectory());
	}

	public function getRetention(): int {
		return $this->appConfig->getAppValueInt('retention', self::DEFAULT_RETENTION);
	}

	public function getIntervalHours(): int {
		return $this->appConfig->getAppValueInt('interval_hours', self::DEFAULT_INTERVAL_HOURS);
	}

	public function getMethod(): string {
		return $this->appConfig->getAppValueString('method', 'auto');
	}

	/**
	 * Checks the stored values, which may have been changed using occ.
	 *
	 * @throws \InvalidArgumentException
	 */
	public function assertValid(): void {
		$this->validate($this->getConfiguredDirectory(), $this->getRetention(), $this->getIntervalHours(), $this->getMethod());
	}

	/** @throws \InvalidArgumentException */
	public function save(string $directory, int $retention, int $intervalHours, string $method): void {
		$directory = trim($directory);
		$this->validate($directory, $retention, $intervalHours, $method);
		$this->appConfig->setAppValueString('directory', $directory);
		$this->appConfig->setAppValueInt('retention', $retention);
		$this->appConfig->setAppValueInt('interval_hours', $intervalHours);
		$this->appConfig->setAppValueString('method', $method);
	}

	public function getLastRun(): array {
		return $this->appConfig->getAppValueArray('last_run', lazy: true);
	}

	public function setLastRun(array $lastRun): void {
		$this->appConfig->setAppValueArray('last_run', $lastRun, lazy: true);
	}

	/** Only consists of characters that are safe in file names */
	public function getInstanceId(): string {
		return preg_replace('/[^A-Za-z0-9]/', '', $this->config->getSystemValueString('instanceid')) ?: 'nextcloud';
	}

	private function getDataDirectory(): string {
		return rtrim($this->config->getSystemValueString('datadirectory', \OC::$SERVERROOT . '/data'), '/');
	}

	private function validate(string $directory, int $retention, int $intervalHours, string $method): void {
		if ($retention < 1) {
			throw new \InvalidArgumentException('At least one dump must be kept.');
		}
		if ($intervalHours < 1) {
			throw new \InvalidArgumentException('The interval must be at least one hour.');
		}
		if (!in_array($method, self::METHODS, true)) {
			throw new \InvalidArgumentException('Unknown dump method.');
		}
		$this->validateDirectory($directory);
	}

	private function validateDirectory(string $directory): string {
		return $this->directoryValidator->validate(
			$directory === '' ? $this->getDefaultDirectory() : $directory,
			$this->getDataDirectory(),
			\OC::$SERVERROOT,
			fn (string $uid): bool => $this->userManager->userExists($uid),
		);
	}
}
