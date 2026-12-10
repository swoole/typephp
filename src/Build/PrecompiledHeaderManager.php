<?php

namespace TypePhp\Build;

use TypePhp\Backend\CompilerBackend;

final class PrecompiledHeaderManager
{
    private const int MAX_CACHE_ENTRIES = 8;
    private const int MAX_CACHE_AGE = 30 * 86400;

    public function __construct(
        private CompilerBackend $backend,
        private NativeBuilder $builder,
    ) {
    }

    /**
     * @param list<string> $headers
     * @param list<string> $dependencyDirectories
     * @return array{header: string, artifact: string, cached: bool, command: string, lease: CacheDirectoryLease}
     */
    public function prepare(
        array $headers,
        array $dependencyDirectories,
        string $cacheDirectory,
        CompileOptions $options,
    ): array {
        if (!$this->backend->supportsPrecompiledHeaders()) {
            throw new \LogicException($this->backend->getName() . ' does not support precompiled headers');
        }

        if (!is_dir($cacheDirectory) && !mkdir($cacheDirectory, 0777, true) && !is_dir($cacheDirectory)) {
            throw new \RuntimeException('Cannot create PCH cache: ' . $cacheDirectory);
        }
        $fingerprint = $this->buildFingerprint($headers, $dependencyDirectories, $options, $cacheDirectory);
        $directory = rtrim($cacheDirectory, '/\\') . DIRECTORY_SEPARATOR . $fingerprint;
        $maintenance = CacheDirectoryLease::acquire($cacheDirectory . '/cache.lock', LOCK_EX | LOCK_NB);
        if ($maintenance !== null) {
            $this->markUsedAndPrune($cacheDirectory, $directory);
            $this->pruneGenerations($directory);
            unset($maintenance);
        }
        $lease = CacheDirectoryLease::acquire($cacheDirectory . '/cache.lock', LOCK_SH);
        if ($lease === null) {
            throw new \RuntimeException('Cannot acquire PCH cache lease');
        }
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create precompiled header cache directory: ' . $directory);
        }
        $writer = CacheDirectoryLease::acquire($cacheDirectory . '/pch-' . $fingerprint . '.lock', LOCK_EX);
        if ($writer === null) {
            throw new \RuntimeException('Cannot lock precompiled header entry');
        }
        $headerFile = $this->currentHeader($directory);
        if ($headerFile !== null) {
            $artifact = $this->backend->getPrecompiledHeaderArtifact($headerFile);
            if (is_file($artifact) && $this->dependenciesValid($directory)
                && $this->validate($headerFile, $artifact, $options)) {
                @touch($directory);
                return ['header' => $headerFile, 'artifact' => $artifact, 'cached' => true,
                    'command' => '', 'lease' => $lease];
            }
        }

        // Never replace an artifact another compiler might still have open.
        // A new generation also changes object-cache compile command keys.
        $headerFile = $directory . '/typephp_pch-' . bin2hex(random_bytes(6)) . '.hpp';
        $artifact = $this->backend->getPrecompiledHeaderArtifact($headerFile);
        $source = "#pragma once\n";
        foreach ($headers as $header) {
            $source .= '#include <' . $header . ">\n";
        }
        AtomicFile::write($headerFile, $source, '.pch-header-');
        $dependencies = [];
        $buildOptions = $options;
        $dependencyFile = $headerFile . '.d';
        if ($this->backend instanceof \TypePhp\Backend\GccLikeBackend) {
            $scanOptions = $options->with('nativeflags', ($options['nativeflags'] ?? '')
                . ' -M -MF ' . escapeshellarg($dependencyFile) . ' -MT typephp-pch');
            $scan = $this->builder->compile($headerFile, $artifact, $scanOptions, 'c++-header', true);
            if ($scan['status'] !== 0) {
                throw new \RuntimeException('Cannot scan PCH dependencies: ' . implode("\n", $scan['output']));
            }
            $dependencies = $this->snapshot($this->readDependencyFile($dependencyFile));
            $buildOptions = $options->with('nativeflags', ($options['nativeflags'] ?? '')
                . ' -MD -MF ' . escapeshellarg($dependencyFile) . ' -MT typephp-pch');
        }
        $result = $this->builder->compile($headerFile, $artifact, $buildOptions, 'c++-header', true);
        if ($result['status'] !== 0 || !is_file($artifact)) {
            $message = implode(PHP_EOL, $result['output']);
            throw new \RuntimeException('Failed to build PHPX precompiled header' . ($message === '' ? '' : ': ' . $message));
        }
        if ($dependencies !== [] && $this->snapshot($this->readDependencyFile($dependencyFile)) !== $dependencies) {
            throw new \RuntimeException('PCH dependencies changed during compilation');
        }
        @unlink($dependencyFile);
        AtomicFile::write($directory . '/current.json',
            json_encode(['header' => basename($headerFile), 'dependencies' => $dependencies], JSON_THROW_ON_ERROR),
            '.pch-current-');
        @touch($directory);
        return ['header' => $headerFile, 'artifact' => $artifact, 'cached' => false,
            'command' => $result['command'], 'lease' => $lease];
    }

    private function currentHeader(string $directory): ?string
    {
        $file = $directory . '/current.json';
        $metadata = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $name = is_array($metadata) ? ($metadata['header'] ?? null) : null;
        if (!is_string($name) || preg_match('/^typephp_pch-[a-f0-9]{12}\.hpp$/D', $name) !== 1) {
            return null;
        }
        return is_file($directory . '/' . $name) ? $directory . '/' . $name : null;
    }

    private function dependenciesValid(string $directory): bool
    {
        if (!$this->backend instanceof \TypePhp\Backend\GccLikeBackend) {
            return true;
        }
        $metadata = json_decode((string) @file_get_contents($directory . '/current.json'), true);
        $saved = is_array($metadata) ? ($metadata['dependencies'] ?? null) : null;
        if (!is_array($saved) || $saved === []) {
            return false;
        }
        try {
            return $this->snapshot(array_keys($saved)) === $saved;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @param list<string> $files @return array<string, array> */
    private function snapshot(array $files): array
    {
        sort($files, SORT_STRING);
        $result = [];
        foreach ($files as $file) {
            clearstatcache(true, $file);
            $stat = @stat($file);
            $digest = @hash_file('sha256', $file);
            if ($stat === false || $digest === false) {
                throw new \RuntimeException('Cannot fingerprint PCH dependency: ' . $file);
            }
            $result[$file] = ['signature' => [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']],
                'digest' => $digest];
        }
        return $result;
    }

    /** @return list<string> */
    private function readDependencyFile(string $file): array
    {
        $text = @file_get_contents($file);
        if (!is_string($text) || !str_starts_with($text, 'typephp-pch:')) {
            throw new \RuntimeException('Missing PCH dependency data: ' . $file);
        }
        $text = substr($text, strlen('typephp-pch:'));
        $text = str_replace(["\\\r\n", "\\\n"], ' ', $text);
        $paths = [];
        $word = '';
        $length = strlen($text);
        for ($index = 0; $index < $length; ++$index) {
            $char = $text[$index];
            if ($char === '\\' && $index + 1 < $length
                && str_contains(" \t\\#:$", $text[$index + 1])) {
                $word .= $text[++$index];
            } elseif ($char === '$' && ($text[$index + 1] ?? '') === '$') {
                $word .= '$';
                ++$index;
            } elseif (str_contains(" \t\r\n\v\f", $char)) {
                if ($word !== '') {
                    $paths[] = $word;
                    $word = '';
                }
            } else {
                $word .= $char;
            }
        }
        if ($word !== '') {
            $paths[] = $word;
        }
        if ($paths === []) {
            throw new \RuntimeException('Empty PCH dependency data: ' . $file);
        }
        return array_values(array_unique($paths));
    }

    private function validate(string $header, string $artifact, CompileOptions $options): bool
    {
        $source = dirname($header) . '/.validate-' . bin2hex(random_bytes(6)) . '.cc';
        $object = $source . '.o';
        try {
            AtomicFile::write($source, "// Validate all transitive PCH inputs with the compiler.\n");
            $probe = $options->with('precompiled_header', ['header' => $header, 'artifact' => $artifact]);
            if ($this->backend instanceof \TypePhp\Backend\GccLikeBackend) {
                // GCC otherwise silently ignores an invalid PCH. Clang rejects
                // stale artifacts directly, including untracked system headers.
                $probe = $probe->with('cxxflags', ($options['cxxflags'] ?? '') . ' -Werror=invalid-pch');
            }
            $result = $this->builder->compile($source, $object, $probe, null, true);
            return $result['status'] === 0 && is_file($object);
        } finally {
            @unlink($source);
            @unlink($object);
        }
    }

    private function pruneGenerations(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        $current = $this->currentHeader($directory);
        $artifact = $current === null ? null : $this->backend->getPrecompiledHeaderArtifact($current);
        foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $file) {
            if (!$file->isFile() || $file->isLink()
                || in_array($file->getPathname(), [$current, $artifact], true)
                || preg_match('/^typephp_pch-[a-f0-9]{12}(?:\.hpp(?:\.gch|\.d)?|\.pch)$/D', $file->getFilename()) !== 1) {
                continue;
            }
            @unlink($file->getPathname());
        }
    }

    private function markUsedAndPrune(string $cacheDirectory, string $currentDirectory): void
    {
        // Cache cleanup is best-effort and must never disable an otherwise
        // usable PCH merely because an old entry cannot be removed.
        if (is_dir($currentDirectory)) {
            @touch($currentDirectory);
        }

        try {
            $entries = $this->getCacheEntries($cacheDirectory, $currentDirectory);
            $cutoff = time() - self::MAX_CACHE_AGE;
            foreach ($entries as $index => $entry) {
                if ($entry['mtime'] < $cutoff || $index >= self::MAX_CACHE_ENTRIES - 1) {
                    $this->removeCacheDirectory($entry['path']);
                    @unlink($cacheDirectory . '/pch-' . basename($entry['path']) . '.lock');
                }
            }
        } catch (\Throwable) {
            // Ignore cleanup errors; the active artifact is already valid.
        }
    }

    /** @return list<array{path: string, mtime: int}> */
    private function getCacheEntries(string $cacheDirectory, string $currentDirectory): array
    {
        $entries = [];
        $iterator = new \FilesystemIterator($cacheDirectory, \FilesystemIterator::SKIP_DOTS);
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            if (!$entry->isDir() || $entry->isLink() || $path === $currentDirectory
                || preg_match('/^[a-f0-9]{24}$/D', $entry->getFilename()) !== 1) {
                continue;
            }
            $entries[] = ['path' => $path, 'mtime' => $entry->getMTime()];
        }
        usort($entries, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        return $entries;
    }

    private function removeCacheDirectory(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }
        @rmdir($directory);
    }

    /** @param list<string> $headers @param list<string> $dependencyDirectories */
    private function buildFingerprint(array $headers, array $dependencyDirectories, CompileOptions $options, string $cacheDirectory): string
    {
        $compilerVersion = [];
        exec(escapeshellcmd($this->backend->getCompilerCommand()) . ' --version 2>&1', $compilerVersion);
        $context = hash_init('sha256');
        hash_update($context, "validated-pch-generations-v2\0");
        hash_update($context, $this->backend::class . "\0" . implode("\n", $compilerVersion) . "\0");
        $optionValues = $options->toArray();
        // prof_output only affects code when profiling is enabled. Keeping a
        // target-specific inactive filename here would defeat PCH reuse across
        // projects with otherwise identical native build configurations.
        if (empty($optionValues['enable_profiler'])) {
            unset($optionValues['prof_output']);
        }
        unset($optionValues['precompiled_header']);
        hash_update($context, serialize($optionValues) . "\0" . implode("\0", $headers));

        $files = [];
        foreach ($dependencyDirectories as $directory) {
            if (!is_dir($directory)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile() || preg_match('/\.(?:h|hh|hpp|hxx|inc)$/i', $file->getFilename()) !== 1) {
                    continue;
                }
                $files[] = $file->getPathname();
            }
        }
        sort($files, SORT_STRING);
        $digestFile = rtrim($cacheDirectory, '/\\') . '/dependency-digests.json';
        $saved = is_file($digestFile) ? json_decode((string) file_get_contents($digestFile), true) : [];
        $digests = [];
        // Windows ctime can mean creation time rather than metadata-change
        // time, so it cannot safely detect in-place mtime-preserving rewrites.
        $strict = PHP_OS_FAMILY === 'Windows' || getenv('TYPEPHP_STRICT_CACHE') === '1';
        foreach ($files as $file) {
            clearstatcache(true, $file);
            $metadata = stat($file);
            if ($metadata === false) {
                throw new \RuntimeException('Cannot stat precompiled-header dependency: ' . $file);
            }
            // Clang records dependency mtimes in a PCH and rejects the PCH even
            // when a rewritten header still has identical contents. Include
            // the metadata as well as the content so such SDK refreshes select
            // a new cache entry before native compilation begins.
            hash_update($context, $file . "\0" . $metadata['size'] . "\0" . $metadata['mtime'] . "\0");
            $signature = [$metadata['dev'], $metadata['ino'], $metadata['size'], $metadata['mtime'], $metadata['ctime']];
            $entry = is_array($saved) ? ($saved[$file] ?? null) : null;
            // Like mature timestamp-based build tools, reuse digests for stable
            // SDK files. ctime detects rewrites preserving mtime; always read
            // recent files to close PHP stat()'s same-second timestamp window.
            $digest = !$strict && max($metadata['mtime'], $metadata['ctime']) < time() - 2
                && is_array($entry) && ($entry['signature'] ?? null) === $signature
                && is_string($entry['digest'] ?? null)
                && preg_match('/^[a-f0-9]{64}$/D', $entry['digest']) === 1
                ? $entry['digest'] : hash_file('sha256', $file);
            if (!is_string($digest)) {
                throw new \RuntimeException('Cannot fingerprint precompiled-header dependency: ' . $file);
            }
            $digests[$file] = ['signature' => $signature, 'digest' => $digest];
            hash_update($context, $digest . "\0");
        }

        if ($digests !== $saved && is_dir($cacheDirectory)) {
            try {
                AtomicFile::write(
                    $digestFile,
                    json_encode($digests, JSON_THROW_ON_ERROR),
                    '.pch-digests-',
                );
            } catch (\Throwable) {
                // Digest reuse is optional; hashing every dependency remains correct.
            }
        }

        return substr(hash_final($context), 0, 24);
    }
}
