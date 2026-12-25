<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Command;

use OCA\DbDump\Service\ConfigService;
use OCA\DbDump\Service\RetentionService;
use OCP\Util;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Status extends Command {
	public function __construct(
		private ConfigService $configService,
		private RetentionService $retentionService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('dbdump:status')
			->setDescription('Show settings, last run and existing database dumps');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$write = static fn (string $line) => $output->writeln($line, OutputInterface::OUTPUT_RAW);

		$write('Retention: ' . $this->configService->getRetention());
		$write('Interval:  ' . $this->configService->getIntervalHours() . ' h');
		$write('Method:    ' . $this->configService->getMethod());

		$lastRun = $this->configService->getLastRun();
		$write('Last run:  ' . ($lastRun === []
			? 'never'
			: gmdate('Y-m-d H:i:s', $lastRun['time']) . ' UTC, ' . ($lastRun['success'] ? 'successful' : 'failed: ' . $lastRun['error'])));

		try {
			$directory = $this->configService->getDirectory();
			$this->configService->assertValid();
		} catch (\InvalidArgumentException $e) {
			$write('Invalid settings: ' . $e->getMessage());
			return self::FAILURE;
		}
		$write('Directory: ' . $directory);
		foreach ($this->retentionService->listDumps($directory, $this->configService->getInstanceId()) as $dump) {
			$write('  ' . $dump['name'] . '  ' . Util::humanFileSize($dump['size']));
		}
		return self::SUCCESS;
	}
}
