<?php

declare(strict_types=1);

// The CLI running this script, the PHPT workers and tpc never load Swoole.
// Only SKIPIF and the resulting Embed programs receive the extra ini directory.
function runSuite(array $tests, string $name, string $scanDir): void
{
    if (!$tests) {
        throw new RuntimeException("No tests selected for $name");
    }
    $report = "build/async/$name.txt";
    $compiler = PHP_OS_FAMILY === 'Windows' ? '.\\tpc.exe' : './tpc';
    $args = [PHP_BINARY, 'run-tests.php', '-q', '--compiler', $compiler, '-W', $report];
    // For a single test tpc can use PHP_COMPILER_JOBS directly. Parallel
    // PHPT workers each pass --job 1 to their own compiler.
    if (count($tests) > 1) {
        $args[] = '-j' . getenv('BUILD_JOBS');
    }
    if ($sanitize = getenv('TYPEPHP_PHPT_SANITIZE')) {
        array_push($args, '--sanitize', $sanitize);
    }
    putenv("TYPEPHP_TEST_INI_SCAN_DIR=$scanDir");
    $child = proc_open(array_merge($args, $tests), [], $pipes);
    $exit = proc_close($child);

    // The harness can exit successfully with skipped or missing tests.
    $pending = array_fill_keys(array_map('realpath', $tests), true);
    foreach (file($report, FILE_IGNORE_NEW_LINES) as $line) {
        [$status, $path] = explode("\t", $line, 2);
        $path = realpath($path);
        if ($status !== 'PASSED' || !isset($pending[$path])) {
            throw new RuntimeException("Unexpected PHPT result: $line");
        }
        unset($pending[$path]);
    }
    if ($exit !== 0 || $pending) {
        throw new RuntimeException("PHPT exited with $exit. Missing results: " . implode(', ', array_keys($pending)));
    }
}

if (extension_loaded('swoole') || !PHP_ZTS || !extension_loaded('sockets')) {
    throw new RuntimeException('Expected ZTS PHP with sockets and without Swoole');
}
if (!preg_match('/^[1-9][0-9]*$/D', (string) getenv('BUILD_JOBS'))) {
    throw new RuntimeException('Missing runner job count');
}
if (PHP_OS_FAMILY === 'Windows') {
    putenv('PHPRC=' . getenv('PHP_HOME') . '\php.ini');
    $dllDir = dirname(getenv('SWOOLE_EXTENSION'));
    putenv('PATH=' . getenv('PHPX_HOME') . "\\build;$dllDir;" . getenv('PATH'));
}
$ini = realpath(getenv('SWOOLE_INI_DIR') . '/99-swoole.ini');
if (!$ini) {
    throw new RuntimeException('setup-swoole did not produce an ini file');
}
if (!is_dir('build/async/ini')) {
    mkdir('build/async/ini', 0755, true);
}
file_put_contents('build/async/ini/test.ini', "display_errors=1\ndisplay_startup_errors=1\nlog_errors=0\n");
$scan = getenv('PHP_INI_SCAN_DIR') . PATH_SEPARATOR . realpath('build/async/ini');
if (PHP_OS_FAMILY === 'Windows') {
    // The harness sets opcache.cache_id for PHP CLI tests. The embedded
    // compiler does not consume CLI -d flags, so isolate it through its ini.
    $compilerIni = 'build/async/compiler-ini';
    if (!is_dir($compilerIni)) {
        mkdir($compilerIni);
    }
    file_put_contents("$compilerIni/worker.ini", 'opcache.cache_id=tpc${TEST_PHP_WORKER}' . PHP_EOL);
    putenv('PHP_INI_SCAN_DIR=' . getenv('PHP_INI_SCAN_DIR') . PATH_SEPARATOR . realpath($compilerIni));
}
$missing = 'tests/compiler/async/missing-engine.phpt';
runSuite([$missing], 'missing-engine', $scan);
$tests = array_diff(glob('tests/compiler/async/*.phpt'), [$missing]);
runSuite($tests, 'with-swoole', $scan . PATH_SEPARATOR . dirname($ini));
