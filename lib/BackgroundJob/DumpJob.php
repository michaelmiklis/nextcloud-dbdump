<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\BackgroundJob;

use OCA\DbDump\Service\ConfigService;
use OCA\DbDump\Service\DumpService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

class DumpJob extends TimedJob {
	/**
	 * Half of the usual cron interval of 5 minutes. Otherwise a run starting a
	 * few seconds early would be skipped and the time would shift every day.
	 */
	private const TOLERANCE_SECONDS = 150;

	public function __construct(
		ITimeFactory $time,
		ConfigService $configService,
		private DumpService $dumpService,
	) {
		parent::__construct($time);
		$hours = max(1, $configService->getIntervalHours());
		$this->setInterval($hours * 3600 - self::TOLERANCE_SECONDS);
		$this->setTimeSensitivity($hours >= 24 ? IJob::TIME_INSENSITIVE : IJob::TIME_SENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run($argument): void {
		try {
			$this->dumpService->run();
		} catch (\Throwable) {
			// Already logged by the service
		}
	}
}
