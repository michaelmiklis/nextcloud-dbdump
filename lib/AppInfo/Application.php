<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\AppInfo;

use OCP\AppFramework\App;

class Application extends App {
	public const APP_ID = 'dbdump';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}
}
