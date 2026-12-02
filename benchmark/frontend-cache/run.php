<?php

// Run once with a fresh build directory, then repeat with the same directory
// in separate PHP processes. No native compilation or linking is performed.
require dirname(__DIR__, 2) . '/bin/bootstrap.php';
require TYPEPHP_ROOT_PATH . '/src/polyfills.php';
require TYPEPHP_ROOT_PATH . '/src/gen_stub.php';

class FrontendCacheBenchmark extends \TypePhp\Translator
{
    public int $convertedFiles = 0;

    public function convertFile(string $file, bool $forceWrite = false): ?string
    {
        ++$this->convertedFiles;
        return parent::convertFile($file, $forceWrite);
    }
}

ini_set('memory_limit', '-1');
$started = hrtime(true);
$compiler = new FrontendCacheBenchmark(TYPEPHP_ROOT_PATH, \TypePhp\Build\CompilerRuntime::source(
    TYPEPHP_ROOT_PATH,
    TYPEPHP_ROOT_PATH . '/bin/tpc.php',
));
$initialized = hrtime(true);
$project = $compiler->parseArgv($argv);
$parsed = hrtime(true);
$files = $compiler->prepare($project);
$prepared = hrtime(true);
$sources = $compiler->convert($files);
$finished = hrtime(true);

$state = (new ReflectionMethod($compiler, 'preparedProjectCacheFile'))->invoke($compiler);
echo 'BENCHMARK_RESULT=', json_encode([
    'php' => PHP_VERSION,
    'debug' => PHP_DEBUG,
    'zts' => PHP_ZTS,
    'files' => count($files),
    'cpp_sources' => count($sources),
    'converted_files' => $compiler->convertedFiles,
    'constructor_ms' => ($initialized - $started) / 1e6,
    'arguments_ms' => ($parsed - $initialized) / 1e6,
    'prepare_ms' => ($prepared - $parsed) / 1e6,
    'convert_ms' => ($finished - $prepared) / 1e6,
    'total_ms' => ($finished - $started) / 1e6,
    'snapshot_bytes' => is_file($state) ? filesize($state) : null,
    'peak_php_bytes' => memory_get_peak_usage(true),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
