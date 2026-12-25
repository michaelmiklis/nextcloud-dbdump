<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Settings;

use OCA\DbDump\AppInfo\Application;
use OCA\DbDump\Service\ConfigService;
use OCA\DbDump\Service\RetentionService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\Settings\ISettings;
use OCP\Util;

class Admin implements ISettings {
	public function __construct(
		private ConfigService $configService,
		private RetentionService $retentionService,
		private IConfig $config,
		private IAppConfig $appConfig,
		private IDateTimeFormatter $dateTimeFormatter,
		private IL10N $l,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		Util::addScript(Application::APP_ID, 'admin');
		Util::addStyle(Application::APP_ID, 'admin');

		$error = '';
		$dumps = [];
		try {
			$this->configService->assertValid();
			foreach ($this->retentionService->listDumps($this->configService->getDirectory(), $this->configService->getInstanceId()) as $dump) {
				$dumps[] = [
					'name' => $dump['name'],
					'size' => Util::humanFileSize($dump['size']),
					'time' => $this->dateTimeFormatter->formatDateTime($dump['time']),
				];
			}
		} catch (\InvalidArgumentException $e) {
			$error = $this->l->t($e->getMessage());
		}

		$lastRun = $this->configService->getLastRun();
		if ($lastRun !== []) {
			$lastRun['time'] = $this->dateTimeFormatter->formatDateTime($lastRun['time']);
			$lastRun['size'] = Util::humanFileSize($lastRun['size']);
		}

		return new TemplateResponse(Application::APP_ID, 'admin', [
			'directory' => $this->configService->getConfiguredDirectory(),
			'defaultDirectory' => $this->configService->getDefaultDirectory(),
			'retention' => $this->configService->getRetention(),
			'intervalHours' => $this->configService->getIntervalHours(),
			'method' => $this->configService->getMethod(),
			'isMysql' => $this->config->getSystemValueString('dbtype') === 'mysql',
			'cronMode' => $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax'),
			'logCommand' => $this->getLogCommand(),
			'error' => $error,
			'lastRun' => $lastRun,
			'dumps' => $dumps,
		], TemplateResponse::RENDER_AS_BLANK);
	}

	#[\Override]
	public function getSection(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getPriority(): int {
		return 10;
	}

	/** Command that makes successful runs appear in the log, empty if they already do */
	private function getLogCommand(): string {
		$condition = $this->config->getSystemValue('log.condition', []);
		$apps = is_array($condition) && is_array($condition['apps'] ?? null) ? $condition['apps'] : [];
		if ((int)$this->config->getSystemValue('loglevel', 2) <= 1 || in_array(Application::APP_ID, $apps, true)) {
			return '';
		}
		$index = $apps === [] ? 0 : (int)max(array_keys($apps)) + 1;
		return 'occ config:system:set log.condition apps ' . $index . ' --value=' . Application::APP_ID;
	}
}
