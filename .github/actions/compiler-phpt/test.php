<?php

declare(strict_types=1);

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

// Run the negative case and the driver-dependent cases in the same worker
// pool. The rest of the compiler suite must not see the Swoole extension.
$tests = [];
$iniByTest = [];
foreach (['async', 'thread'] as $suite) {
    $missing = "tests/compiler/$suite/missing-engine.phpt";
    $fixtures = glob("tests/compiler/$suite/*.phpt");
    if (count($fixtures) < 2 || !in_array($missing, $fixtures, true)) {
        throw new RuntimeException("Missing $suite PHPT fixtures");
    }
    foreach ($fixtures as $test) {
        $tests[] = $test;
        $iniByTest[realpath($test)] = $test === $missing ? $scan : $scan . PATH_SEPARATOR . dirname($ini);
    }
}
putenv('TYPEPHP_TEST_INI_MAP=' . json_encode($iniByTest, JSON_THROW_ON_ERROR));

$full = getenv('TYPEPHP_PHPT_FULL_SUITE') === 'true';
$report = $full ? 'build/test-results.txt' : 'build/async/test-results.txt';
$compiler = PHP_OS_FAMILY === 'Windows' ? '.\\tpc.exe' : './tpc';
$args = $full ? ['.github/scripts/observe-command.sh', 'build/phpt-metrics', '--'] : [];
array_push($args, PHP_BINARY, 'run-tests.php', '-q', '-j' . getenv('BUILD_JOBS'),
    '--compiler', $full ? '.github/scripts/observe-tpc.sh' : $compiler, '-W', $report);
if ($sanitize = getenv('TYPEPHP_PHPT_SANITIZE')) {
    array_push($args, '--sanitize', $sanitize);
}
if ($full) {
    array_push($args, '-w', 'build/failed-tests.txt', 'tests/compiler');
} else {
    array_push($args, ...$tests);
}
$child = proc_open($args, [], $pipes);
$exit = proc_close($child);
if ($exit !== 0) {
    exit($exit);
}

// The harness permits skips elsewhere, but both Swoole suites must pass.
foreach (file($report, FILE_IGNORE_NEW_LINES) as $line) {
    [$status, $path] = explode("\t", $line, 2);
    $path = realpath($path);
    if (isset($iniByTest[$path])) {
        if ($status !== 'PASSED') {
            throw new RuntimeException("Unexpected Swoole PHPT result: $line");
        }
        unset($iniByTest[$path]);
    }
}
if ($iniByTest) {
    throw new RuntimeException('Missing Swoole results: ' . implode(', ', array_keys($iniByTest)));
}
