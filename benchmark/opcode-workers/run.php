<?php
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/inputs.php';
use TypePhp\Build\EmbeddedOpcodeGenerator;
$helper = $argv[1] ?? '';
if (!is_file($helper)) {
    fwrite(STDERR, "Usage: php run.php <matching-opcode-compiler> <fresh-work-directory> [jobs=1] [manifest.json]\n");
    exit(2);
}
$work = $argv[2] ?? (sys_get_temp_dir() . '/typephp-opcode-benchmark-' . bin2hex(random_bytes(6)));
$jobs = max(1, (int) ($argv[3] ?? 1));
$files = opcodeBenchmarkFiles(dirname(__DIR__, 2), $argv[4] ?? null);
if (!is_dir($work) && !mkdir($work, 0777, true) && !is_dir($work)) {
    throw new RuntimeException('Cannot create benchmark output directory: ' . $work);
}
file_put_contents($work . '/sample-files.json', json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
function generator(string $directory, string $helper, int $jobs): EmbeddedOpcodeGenerator {
    return new EmbeddedOpcodeGenerator($directory, 'probe', PHP_BINARY, [], PHP_VERSION, 'pool-benchmark', false,
        static fn (): string => $helper, $jobs);
}
$results = [];
$expected = null;
$cases = ['legacy', 'jobs-1'];
if ($jobs > 1) { $cases[] = 'jobs-' . $jobs; }
foreach ($cases as $case) {
    $dir = $work . '/perf-' . $case . '-' . bin2hex(random_bytes(4));
    $g = generator($dir, $helper, $case === 'jobs-' . $jobs ? $jobs : 1);
    $batch = $g->prepare($files, []);
    $start = hrtime(true);
    $skips = [];
    if ($case === 'legacy') {
        $method = new ReflectionMethod($g, 'compileFile');
        $success = [];
        foreach ($batch->pendingFiles() as $file) {
            $cache = $batch->cacheDirectory($file);
            if (!is_dir($cache)) mkdir($cache, 0777, true);
            [$status, $stdout, $stderr] = $method->invoke($g, $file, $cache);
            if ($status !== 0) $skips[] = $file;
            else $success[] = $file;
        }
    } else {
        $blobs = $g->compile($batch, static function (string $file) use (&$skips): void { $skips[] = $file; });
        $success = array_keys($blobs);
    }
    $wall = (hrtime(true) - $start) / 1e6;
    sort($success);sort($skips);
    if ($expected === null) $expected = [$success, $skips];
    else if ($expected !== [$success, $skips]) throw new RuntimeException('Different success/skip results: ' . $case);
    $results[$case] = ['wall_ms' => $wall, 'compiled' => count($success), 'skipped' => count($skips)];
    if ($case !== 'legacy') {
        $warm = generator($dir, $helper, 3);
        (new ReflectionProperty($warm, 'nativeCompiler'))->setValue($warm, static fn (): string => throw new RuntimeException('Warm cache started a compiler'));
        $start = hrtime(true);
        $warmBatch = $warm->prepare($files, []);
        if ($warmBatch->pendingCount() !== 0) throw new RuntimeException('Warm misses');
        if (count($warm->compile($warmBatch)) !== count($success)) throw new RuntimeException('Warm result changed');
        $results[$case]['warm_ms'] = (hrtime(true) - $start) / 1e6;
    }
    echo $case, ': ', json_encode($results[$case]), "\n";
}
file_put_contents($work . '/benchmark-results.json', json_encode(['samples' => count($files), 'php' => PHP_VERSION,
    'note' => 'End-to-end cache-miss stage including publication and cleanup; verify CPU quota and resource limits externally.', 'cases' => $results], JSON_PRETTY_PRINT) . "\n");
