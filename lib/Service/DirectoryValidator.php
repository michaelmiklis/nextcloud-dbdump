<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Service;

/**
 * Decides whether a directory is acceptable as dump target. The messages are
 * constant strings so that they can be translated by the caller.
 */
class DirectoryValidator {
	/**
	 * @param callable(string): bool $userExists
	 * @return string the normalized directory
	 * @throws \InvalidArgumentException
	 */
	public function validate(string $directory, string $dataDirectory, string $serverRoot, callable $userExists): string {
		if (!str_starts_with($directory, '/') || str_contains($directory, "\0")) {
			throw new \InvalidArgumentException('The directory must be an absolute path.');
		}
		if (in_array('..', explode('/', $directory), true)) {
			throw new \InvalidArgumentException('The directory must not contain "..".');
		}

		$directory = $this->resolve($directory);
		$dataDirectory = $this->resolve($dataDirectory);
		$serverRoot = $this->resolve($serverRoot);

		// Also covers parents: the .htaccess written there would block Nextcloud itself.
		if ($this->contains($directory, $dataDirectory) || $this->contains($directory, $serverRoot)) {
			throw new \InvalidArgumentException('The directory must not be the data directory, the Nextcloud directory or one of their parents.');
		}

		if ($this->contains($dataDirectory, $directory)) {
			$first = explode('/', substr($directory, strlen(rtrim($dataDirectory, '/')) + 1))[0];
			if (str_starts_with($first, 'appdata_') || $userExists($first)) {
				throw new \InvalidArgumentException('The directory belongs to a user or to internal data of Nextcloud.');
			}
		} elseif ($this->contains($serverRoot, $directory)) {
			throw new \InvalidArgumentException('Inside the Nextcloud directory, dumps may only be stored below the data directory.');
		}

		return $directory;
	}

	/** Whether $path equals $parent or is located below it */
	private function contains(string $parent, string $path): bool {
		return $path === $parent || str_starts_with($path, rtrim($parent, '/') . '/');
	}

	/** Resolves symlinks for the part of the path that already exists */
	private function resolve(string $path): string {
		$path = '/' . implode('/', array_filter(explode('/', $path), static fn (string $p): bool => $p !== '' && $p !== '.'));
		$missing = '';
		$existing = $path;
		while ($existing !== '/' && ($real = @realpath($existing)) === false) {
			$missing = '/' . basename($existing) . $missing;
			$existing = dirname($existing);
		}
		$real = $existing === '/' ? '' : rtrim($real, '/');
		return ($real . $missing) ?: '/';
	}
}
