<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Dumper;

use OCA\DbDump\Exception\DumpException;
use OCA\DbDump\Service\ConnectionParams;

interface IDumper {
	/** Short name of the method, used for log and status */
	public function getName(): string;

	/**
	 * Writes a complete, gzip compressed dump to $target, which must not exist.
	 * An incomplete file may be left behind on failure.
	 *
	 * @throws DumpException|\PDOException
	 */
	public function dump(ConnectionParams $params, string $target): void;
}
