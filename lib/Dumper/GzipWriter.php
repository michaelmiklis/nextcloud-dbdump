<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\DbDump\Dumper;

use OCA\DbDump\Exception\DumpException;

/**
 * Writes a gzip file. Unlike gzopen()/gzclose(), a full disk is reliably
 * reported as an error.
 */
class GzipWriter {
	/** @var resource */
	private $file;
	private \DeflateContext $deflate;

	public function __construct(string $path) {
		$file = @fopen($path, 'xb');
		if ($file === false) {
			throw new DumpException('Could not create ' . $path);
		}
		chmod($path, 0600);
		$this->file = $file;
		$this->deflate = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
	}

	public function write(string $data): void {
		$this->writeRaw(deflate_add($this->deflate, $data, ZLIB_NO_FLUSH));
	}

	public function finish(): void {
		$this->writeRaw(deflate_add($this->deflate, '', ZLIB_FINISH));
		if (!fflush($this->file) || !@fsync($this->file) || !fclose($this->file)) {
			throw new DumpException('Could not finish writing the dump file.');
		}
	}

	private function writeRaw(string|false $data): void {
		if ($data === false) {
			throw new DumpException('Could not compress the dump.');
		}
		if ($data !== '' && @fwrite($this->file, $data) !== strlen($data)) {
			throw new DumpException('Could not write the dump file, the disk may be full.');
		}
	}
}
