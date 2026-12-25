<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
// Tests for the classes that do not need a Nextcloud server. Run with: php tests/unit/run.php

use OCA\DbDump\Dumper\GzipWriter;
use OCA\DbDump\Dumper\MysqlNativeDumper;
use OCA\DbDump\Dumper\MysqlSslOptions;
use OCA\DbDump\Exception\DumpException;
use OCA\DbDump\Service\ConnectionParams;
use OCA\DbDump\Service\DirectoryValidator;
use OCA\DbDump\Service\RetentionService;

error_reporting(E_ALL);
set_error_handler(static function (int $no, string $message, string $file, int $line): bool {
	if (error_reporting() & $no) {
		throw new ErrorException($message, 0, $no, $file, $line);
	}
	return false;
});
spl_autoload_register(static function (string $class): void {
	$file = __DIR__ . '/../../lib/' . str_replace('\\', '/', substr($class, strlen('OCA\DbDump\\'))) . '.php';
	if (str_starts_with($class, 'OCA\DbDump\\') && is_file($file)) {
		require $file;
	}
});

$failures = 0;
$count = 0;
function same(mixed $expected, mixed $actual, string $name): void {
	global $failures, $count;
	$count++;
	if ($expected !== $actual) {
		$failures++;
		echo "FAIL $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
	}
}
function thrown(callable $call): string {
	try {
		$call();
	} catch (InvalidArgumentException|DumpException $e) {
		return $e->getMessage();
	}
	return '';
}

$tmp = realpath(sys_get_temp_dir()) . '/dbdump-test-' . bin2hex(random_bytes(4));
mkdir($tmp . '/www/data', 0700, true);
mkdir($tmp . '/dumps');

// Host parsing
same(['db', null, null], ConnectionParams::splitHost('db'), 'host only');
same(['db', 3307, null], ConnectionParams::splitHost('db:3307'), 'host and port');
same(['localhost', null, '/run/my.sock'], ConnectionParams::splitHost('localhost:/run/my.sock'), 'socket');
same(['[::1]', null, null], ConnectionParams::splitHost('[::1]'), 'IPv6');
same(['[::1]', 3306, null], ConnectionParams::splitHost('[::1]:3306'), 'IPv6 and port');

// Directory validation
$validator = new DirectoryValidator();
$check = static fn (string $dir): string => thrown(fn () => $validator->validate($dir, $tmp . '/www/data', $tmp . '/www', fn (string $uid): bool => $uid === 'alice'));
symlink($tmp . '/www', $tmp . '/link');
foreach (['/www/data/dbdump', '/dumps', '/dumps/new/sub', '/www-other', '/www/data/dbdump/'] as $dir) {
	same('', $check($tmp . $dir), 'accepts ' . $dir);
}
foreach (['', '/', '/www', '/www/data', '/www/apps', '/www/data/alice', '/www/data/alice/files', '/www/data/appdata_x/y', '/dumps/../www', '/link/apps'] as $dir) {
	same(true, $check($tmp . $dir) !== '', 'rejects ' . $dir);
}
foreach (['relative', '', '/'] as $dir) {
	same(true, $check($dir) !== '', 'rejects "' . $dir . '"');
}

// Retention
$own = array_map(static fn (int $i): string => "dbdump_abc_2026010$i-000000.sql.gz", range(1, 4));
$own[] = 'dbdump_abc_20260105-000000.sqlite.gz';
$foreign = ['dbdump_abcd_20250101-000000.sql.gz', 'dbdump_abc_20250101-000000.sql.gz.bak', 'dbdump_abc_current.partial', 'notes.txt'];
foreach ([...$own, ...$foreign] as $name) {
	touch($tmp . '/dumps/' . $name);
}
$retention = new RetentionService();
same(['deleted' => [$own[2], $own[1], $own[0]], 'failed' => []], $retention->prune($tmp . '/dumps', 'abc', 2), 'prune');
same([$own[4], $own[3]], array_column($retention->listDumps($tmp . '/dumps', 'abc'), 'name'), 'newest are kept');
same([], array_filter($foreign, static fn (string $n): bool => !file_exists($tmp . '/dumps/' . $n)), 'foreign files are kept');
$retention->prune($tmp . '/dumps', 'abc', 0);
same(1, count($retention->listDumps($tmp . '/dumps', 'abc')), 'one dump is always kept');

// Gzip
$data = random_bytes(3_000_000) . str_repeat('a', 1_000_000);
$writer = new GzipWriter($tmp . '/x.gz');
$writer->write($data);
$writer->write('end');
$writer->finish();
same(true, gzdecode(file_get_contents($tmp . '/x.gz')) === $data . 'end', 'gzip roundtrip');
same('600', decoct(fileperms($tmp . '/x.gz') & 0777), 'file mode');

// MySQL client options
same(['loose-skip-ssl-verify-server-cert' => null], MysqlSslOptions::toClientOptions([]), 'no TLS options');
$ssl = MysqlSslOptions::toClientOptions([MysqlSslOptions::attribute('SSL_CA') => '/ca.pem']);
same(['ssl-ca' => '/ca.pem', 'loose-ssl-verify-server-cert' => null, 'loose-ssl-mode' => 'VERIFY_IDENTITY'], $ssl, 'CA implies verification');
$ssl = MysqlSslOptions::toClientOptions([MysqlSslOptions::attribute('SSL_CA') => '/ca.pem', MysqlSslOptions::attribute('SSL_VERIFY_SERVER_CERT') => false]);
same(['ssl-ca' => '/ca.pem', 'loose-skip-ssl-verify-server-cert' => null, 'loose-ssl-mode' => 'REQUIRED'], $ssl, 'verification disabled');
same(true, thrown(fn () => MysqlSslOptions::toClientOptions([MysqlSslOptions::attribute('INIT_COMMAND') => 'x'])) !== '', 'unknown driver option');
$params = new ConnectionParams('mysql', '[::1]', 3307, null, 'nc', 'a"b\\c#', 'nextcloud', [], '');
same("[client]\nuser=\"nc\"\npassword=\"a\\\"b\\\\c#\"\nhost=\"::1\"\nport=\"3307\"\nprotocol=\"tcp\"\nloose-skip-ssl-verify-server-cert\n", MysqlNativeDumper::buildOptionFile($params), 'option file');

// Remove the test directory
unlink($tmp . '/link');
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
	$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($tmp);

echo "$count checks, $failures failures\n";
exit($failures === 0 ? 0 : 1);
