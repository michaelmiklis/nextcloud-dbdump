<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\BackgroundJob;

use OCA\DbDump\Service\DumpService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/** One-time dump requested in the admin settings */
class RunNowJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private DumpService $dumpService,
	) {
		parent::__construct($time);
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
