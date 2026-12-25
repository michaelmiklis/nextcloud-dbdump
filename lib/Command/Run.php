<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Command;

use OCA\DbDump\Service\DumpService;
use OCP\Util;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Run extends Command {
	public function __construct(
		private DumpService $dumpService,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('dbdump:run')
			->setDescription('Create a database dump now and remove outdated ones');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$result = $this->dumpService->run();
		} catch (\Throwable $e) {
			$output->writeln('Database dump failed: ' . $e->getMessage(), OutputInterface::OUTPUT_RAW);
			return self::FAILURE;
		}
		$output->writeln(sprintf(
			'%s (%s, %.1f s, method %s)',
			$result['file'],
			Util::humanFileSize($result['size']),
			$result['duration'],
			$result['method'],
		));
		return self::SUCCESS;
	}
}
