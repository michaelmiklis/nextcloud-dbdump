<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Service;

class RetentionService {
	/**
	 * Lists the finished dumps of one instance, newest first. Everything not
	 * matching the exact file name pattern is ignored.
	 *
	 * @return list<array{name: string, path: string, size: int, time: int}>
	 */
	public function listDumps(string $directory, string $instanceId): array {
		$pattern = '/^dbdump_' . preg_quote($instanceId, '/') . '_(\d{8}-\d{6})\.(sql|sqlite)\.gz$/D';
		$dumps = [];
		foreach (@scandir($directory) ?: [] as $name) {
			$path = $directory . '/' . $name;
			if (!preg_match($pattern, $name, $matches) || is_link($path) || !is_file($path)) {
				continue;
			}
			$time = \DateTimeImmutable::createFromFormat('Ymd-His', $matches[1], new \DateTimeZone('UTC'));
			if ($time === false) {
				continue;
			}
			$dumps[] = ['name' => $name, 'path' => $path, 'size' => (int)filesize($path), 'time' => $time->getTimestamp()];
		}
		usort($dumps, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);
		return $dumps;
	}

	/**
	 * Deletes all but the $keep newest dumps.
	 *
	 * @return array{deleted: list<string>, failed: list<string>} file names
	 */
	public function prune(string $directory, string $instanceId, int $keep): array {
		$result = ['deleted' => [], 'failed' => []];
		foreach (array_slice($this->listDumps($directory, $instanceId), max(1, $keep)) as $dump) {
			$result[@unlink($dump['path']) ? 'deleted' : 'failed'][] = $dump['name'];
		}
		return $result;
	}
}
