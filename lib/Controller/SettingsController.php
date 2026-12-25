<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Controller;

use OCA\DbDump\AppInfo\Application;
use OCA\DbDump\BackgroundJob\DumpJob;
use OCA\DbDump\BackgroundJob\RunNowJob;
use OCA\DbDump\Service\ConfigService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\BackgroundJob\IJobList;
use OCP\IL10N;
use OCP\IRequest;

/** Without further attributes, all methods are restricted to admins and CSRF protected */
class SettingsController extends Controller {
	public function __construct(
		IRequest $request,
		private ConfigService $configService,
		private IJobList $jobList,
		private IL10N $l,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PasswordConfirmationRequired]
	public function save(string $directory, int $retention, int $intervalHours, string $method): JSONResponse {
		$oldInterval = $this->configService->getIntervalHours();
		try {
			$this->configService->save($directory, $retention, $intervalHours, $method);
		} catch (\InvalidArgumentException $e) {
			return new JSONResponse(['message' => $this->l->t($e->getMessage())], Http::STATUS_BAD_REQUEST);
		}
		if ($oldInterval >= 24 && $intervalHours < 24) {
			// The server never lifts the restriction to the maintenance window on its own
			$this->jobList->remove(DumpJob::class);
			$this->jobList->add(DumpJob::class);
		}
		return new JSONResponse(['message' => $this->l->t('Settings saved.')]);
	}

	public function run(): JSONResponse {
		$this->jobList->add(RunNowJob::class);
		return new JSONResponse(['message' => $this->l->t('The dump will be created with the next cron run.')]);
	}
}
