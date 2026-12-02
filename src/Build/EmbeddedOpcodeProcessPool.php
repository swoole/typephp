<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Build;

/** Runs the native coordinator; each worker owns one PHP VM and cache. */
final class EmbeddedOpcodeProcessPool
{
    public function __construct(private string $buildDirectory)
    {
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     * @param list<string> $files
     * @param callable(string, int, string, string, string): void $completed
     */
    public function run(array $command, array $environment, array $files, int $jobs, callable $completed): void
    {
        if ($files === []) {
            return;
        }
        $jobs = min(count($files), max(1, $jobs));
        $directory = $this->buildDirectory . '/cache/opcache/jobs-' . bin2hex(random_bytes(12));
        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create OPcache worker directory: ' . $directory);
        }
        $manifest = "TPOPC001" . pack('V', count($files));
        foreach ($files as $file) {
            if ($file === '' || str_contains($file, "\0") || strlen($file) > 1048576) {
                throw new \RuntimeException('Invalid OPcache source path');
            }
            $manifest .= pack('V', strlen($file)) . $file;
        }
        AtomicFile::write($directory . '/manifest', $manifest);
        $log = $directory . '/coordinator.log';
        $process = proc_open([
            ...$command, '--job', (string) $jobs,
            '--manifest', $directory . '/manifest', '--results', $directory,
        ], [
            0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
            1 => ['file', $log, 'a'],
            2 => ['file', $log, 'a'],
        ], $pipes, null, $environment);
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start the OPcache worker coordinator; logs: ' . $directory);
        }
        $success = false;
        try {
            $next = range(0, $jobs - 1);
            $count = count($files);
            $done = 0;
            while (true) {
                $state = proc_get_status($process);
                // Only examine each worker's next result, avoiding a repeated
                // scan of thousands of files while a large source compiles.
                foreach ($next as $worker => $index) {
                    while ($index < $count && is_file($directory . '/' . $index . '.status')) {
                        $status = file_get_contents($directory . '/' . $index . '.status');
                        if ($status === false || preg_match('/^(?:0|[1-9][0-9]{0,2})\n$/D', $status) !== 1
                            || (int) $status > 255) {
                            throw new \RuntimeException('Invalid OPcache worker result; logs: ' . $directory);
                        }
                        $output = file_get_contents($directory . '/' . $index . '.out');
                        $error = file_get_contents($directory . '/' . $index . '.err');
                        if ($output === false || $error === false) {
                            throw new \RuntimeException('Missing OPcache worker output; logs: ' . $directory);
                        }
                        $completed($files[$index], (int) $status, $output, $error, $directory . '/cache-' . $worker);
                        ++$done;
                        $index += $jobs;
                    }
                    $next[$worker] = $index;
                }
                if (!$state['running']) {
                    $close = proc_close($process);
                    $process = null;
                    $exit = (int) $state['exitcode'];
                    if ($exit < 0) {
                        $exit = $close;
                    }
                    if ($exit !== 0 || $done !== $count) {
                        $output = (string) file_get_contents($log);
                        throw new \RuntimeException('OPcache worker coordinator failed (' . $done . '/' . $count
                            . ' completed); logs: ' . $directory . "\n" . $output);
                    }
                    $success = true;
                    break;
                }
                usleep(10_000);
            }
        } finally {
            if (is_resource($process)) {
                // POSIX coordinator handles TERM and reaps its children. On
                // Windows its kill-on-close Job Object owns all workers.
                if (proc_get_status($process)['running']) {
                    proc_terminate($process);
                }
                proc_close($process);
            }
            if ($success) {
                $this->cleanup($directory);
            }
        }
    }

    private function cleanup(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}
