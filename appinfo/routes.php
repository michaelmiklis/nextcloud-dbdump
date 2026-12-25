<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

return [
	'routes' => [
		['name' => 'settings#save', 'url' => '/settings', 'verb' => 'POST'],
		['name' => 'settings#run', 'url' => '/run', 'verb' => 'POST'],
	],
];
