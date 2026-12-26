<?php

namespace TypePhp\Analysis\Reachability;

use TypePhp\Build\FileScanner;
use TypePhp\CompilerBase;

/** Follow source references only. Incremental invalidation also follows reverse inheritance edges. */
final class FileReachabilityAnalyzer
{
    public function __construct(private ReachabilityCache $cache, private ReachabilityOptions $options)
    {
    }

    /**
     * @param list<string> $files
     * @param list<string> $embeddedPhp
     */
    public function analyze(array $files, array $embeddedPhp = [], bool $externalCode = false): ReachabilityResult
    {
        $started = microtime(true);
        $php = [];
        $fallback = $externalCode ? 'external objects or libraries may call PHP' : '';
        foreach ($files as $file) {
            if (FileScanner::isPhpFile($file)) {
                $php[realpath($file) ?: $file] = $file;
            } elseif (FileScanner::isNativeSourceFile($file)) {
                $fallback = "native source may call PHP: {$file}";
            }
        }
        $roots = $this->options->roots(array_keys($php));
        foreach ($embeddedPhp as $file) {
            $path = realpath($file) ?: $file;
            if (!isset($php[$path])) {
                $fallback = "embedded PHP script: {$file}";
                break;
            }
            $roots[$path] = 'embedded PHP';
        }

        $providers = [];
        $summaries = [];
        foreach ($php as $path => $file) {
            if ($fallback !== '') {
                break;
            }
            try {
                $summary = $this->cache->summarize($path);
            } catch (\PhpParser\Error | \UnexpectedValueException $error) {
                // Leave source diagnostics to the normal preprocessor.
                $fallback = $file . ': ' . $error->getMessage();
                break;
            }
            $summaries[$path] = $summary;
            if ($summary['root'] !== '') {
                $roots[$path] = $summary['root'];
            }
            foreach ($summary['declares'] as $symbol) {
                if (isset($providers[$symbol])) {
                    $fallback = "duplicate {$symbol} in {$file} and {$providers[$symbol]}";
                    break 2;
                }
                $providers[$symbol] = $path;
            }
        }

        $entry = $providers['function:' . CompilerBase::ENTRY_FUNCTION] ?? null;
        if ($fallback === '') {
            if ($entry === null || str_ends_with($entry, '.stub.php')) {
                $fallback = 'no global main() definition';
            } else {
                $roots[$entry] = 'main';
            }
        }

        // A predecessor and the originating line suffice to reconstruct each shortest path.
        $retained = [];
        foreach ($roots as $file => $reason) {
            $retained[$file] = ['reason' => $reason];
        }
        $queue = array_keys($roots);
        for ($index = 0; $fallback === '' && isset($queue[$index]); ++$index) {
            $file = $queue[$index];
            $summary = $summaries[$file];
            if ($summary['dynamic'] !== '') {
                $fallback = $file . ':' . $summary['dynamic'];
                break;
            }
            foreach ($summary['uses'] as $symbol => $line) {
                $owner = $providers[$symbol] ?? null;
                if ($owner !== null && !isset($retained[$owner])) {
                    $retained[$owner] = ['from' => $file, 'symbol' => $symbol, 'line' => $line];
                    $queue[] = $owner;
                }
            }
        }

        if ($fallback !== '') {
            foreach ($php as $path => $_file) {
                $retained[$path] ??= ['reason' => 'fallback'];
            }
        }
        $pruned = array_diff_key($php, $retained);
        return new ReachabilityResult(
            array_values(array_diff($files, $pruned)), $providers, $roots, $retained,
            array_keys($pruned), $fallback, $started,
        );
    }
}
