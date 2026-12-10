<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Tests\Build;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use TypePhp\CompilerTest;
use TypePhp\Build\EmbeddedOpcodeBatch;
use TypePhp\Build\EmbeddedOpcodeGenerator;

/**
 * @internal
 * @coversNothing
 */
final class EmbeddedOpcodeGeneratorTest extends TestCase
{
    private string $directory;
    private string $buildDirectory;
    private string $vendorFile;
    private string $anonymousFile;
    private string $ordinaryFile;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/typephp-opcode-generator-' . bin2hex(random_bytes(6));
        $this->buildDirectory = $this->directory . '/build';
        $vendor = $this->directory . '/vendor';
        mkdir($vendor . '/package', 0777, true);
        file_put_contents($vendor . '/autoload.php', '<?php');
        $this->vendorFile = $vendor . '/package/library.php';
        $this->anonymousFile = $this->directory . '/anonymous.php';
        $this->ordinaryFile = $this->directory . '/ordinary.php';
        file_put_contents($this->vendorFile, '<?php return 1;');
        file_put_contents($this->anonymousFile, '<?php return new class {};');
        file_put_contents($this->ordinaryFile, '<?php return 2;');
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    public function testPrepareReusesOnlyVendorAndAnonymousCaches(): void
    {
        $files = [$this->vendorFile, $this->anonymousFile, $this->ordinaryFile];
        $generator = $this->generator();
        $first = $generator->prepare($files, [$this->anonymousFile => '@typephp:anon:test']);

        self::assertSame($files, $first->pendingFiles());
        self::assertTrue($first->isVendorFile($this->vendorFile));
        self::assertTrue($first->isAnonymousFile($this->anonymousFile));
        self::assertNotSame(
            $first->cacheDirectory($this->vendorFile),
            $first->cacheDirectory($this->anonymousFile),
        );

        $vendorBlob = $this->writeBlob($first->cacheDirectory($this->vendorFile), $this->vendorFile, 'vendor');
        $anonymousBlob = $this->writeBlob(
            $first->cacheDirectory($this->anonymousFile),
            $this->anonymousFile,
            'anonymous',
        );
        $ordinaryBlob = $this->writeBlob(
            $first->cacheDirectory($this->ordinaryFile),
            $this->ordinaryFile,
            'ordinary',
        );

        $second = $generator->prepare($files, [$this->anonymousFile => '@typephp:anon:test']);

        self::assertSame([
            $this->vendorFile => $vendorBlob,
            $this->anonymousFile => $anonymousBlob,
        ], $second->cachedBlobs());
        self::assertSame([$this->ordinaryFile], $second->pendingFiles());
        self::assertSame(1, $second->vendorHits());
        self::assertSame(1, $second->anonymousHits());
        self::assertFileDoesNotExist($ordinaryBlob);
        self::assertFileExists($this->buildDirectory . '/cache/opcache/compile-embedded-opcodes.php');
    }

    public function testForceClearsPersistentOpcodeCaches(): void
    {
        $files = [$this->vendorFile, $this->anonymousFile];
        $anonymousKeys = [$this->anonymousFile => '@typephp:anon:test'];
        $first = $this->generator()->prepare($files, $anonymousKeys);
        $this->writeBlob($first->cacheDirectory($this->vendorFile), $this->vendorFile, 'vendor');
        $this->writeBlob($first->cacheDirectory($this->anonymousFile), $this->anonymousFile, 'anonymous');

        $forced = $this->generator(true)->prepare($files, $anonymousKeys);

        self::assertSame([], $forced->cachedBlobs());
        self::assertSame($files, $forced->pendingFiles());
    }

    public function testVendorSkipMarkerAvoidsRepeatedCompilation(): void
    {
        $generator = $this->generator();
        $first = $generator->prepare([$this->vendorFile], []);
        $cacheDirectory = $first->cacheDirectory($this->vendorFile);
        mkdir($cacheDirectory, 0777, true);
        file_put_contents(
            $cacheDirectory . '/skipped-' . hash('sha256', $this->vendorFile) . '.txt',
            $this->vendorFile,
        );

        $second = $generator->prepare([$this->vendorFile], []);

        self::assertSame([], $second->pendingFiles());
        self::assertSame(1, $second->skippedVendorCount());
        self::assertSame(0, $second->vendorHits());
    }

    #[DataProvider('legacyCacheVersions')]
    public function testLegacyOpcodeCachesAreNotReused(string $vendorVersion, string $anonymousVersion): void
    {
        $vendor = dirname($this->vendorFile, 2);
        $vendorKey = hash('sha256', implode("\n", [
            $vendorVersion, $vendor, (string) filemtime($vendor), 'build-signature',
        ]));
        $anonymousKey = hash('sha256', implode("\n", [
            $anonymousVersion, $this->anonymousFile, hash_file('sha256', $this->anonymousFile), 'build-signature',
        ]));
        $this->writeBlob($this->buildDirectory . '/cache/opcache/vendor-' . substr($vendorKey, 0, 20), $this->vendorFile, 'unsafe');
        $this->writeBlob($this->buildDirectory . '/cache/opcache/anonymous-' . substr($anonymousKey, 0, 20), $this->anonymousFile, 'unsafe');

        $batch = $this->generator()->prepare(
            [$this->vendorFile, $this->anonymousFile],
            [$this->anonymousFile => '@typephp:anon:test'],
        );

        self::assertSame([], $batch->cachedBlobs());
        self::assertSame([$this->vendorFile, $this->anonymousFile], $batch->pendingFiles());
    }

    public function testBuildProcessUsesAnExplicitEmptyIniScanDirectory(): void
    {
        $generator = $this->generator();
        $generator->prepare([], []);
        $ini = $this->directory . '/build.ini';
        file_put_contents($ini, '');
        // Inspect the real child environment without compiling opcodes or
        // disabling the functions used by this diagnostic driver.
        (new \ReflectionProperty($generator, 'compileIniPath'))->setValue($generator, $ini);
        file_put_contents($this->buildDirectory . '/cache/opcache/compile-embedded-opcodes.php', <<<'PHP'
<?php
echo json_encode([
    'scan_directory' => getenv('PHP_INI_SCAN_DIR'),
    'scanned_files' => php_ini_scanned_files(),
]);
PHP);
        $inheritedScanDirectory = $this->directory . '/inherited-ini';
        mkdir($inheritedScanDirectory);
        file_put_contents($inheritedScanDirectory . '/unwanted.ini', 'precision=7');
        $previousScanDirectory = getenv('PHP_INI_SCAN_DIR');
        try {
            putenv('PHP_INI_SCAN_DIR=' . $inheritedScanDirectory);
            [$status, $stdout, $stderr] = (new \ReflectionMethod($generator, 'compileFile'))->invoke(
                $generator, $this->ordinaryFile, $this->buildDirectory . '/cache/opcache',
            );
        } finally {
            putenv($previousScanDirectory === false
                ? 'PHP_INI_SCAN_DIR'
                : 'PHP_INI_SCAN_DIR=' . $previousScanDirectory);
        }

        self::assertSame(0, $status, $stderr);
        $configuration = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsString($configuration['scan_directory']);
        self::assertNotSame('', $configuration['scan_directory']);
        self::assertNotSame($inheritedScanDirectory, $configuration['scan_directory']);
        self::assertDirectoryExists($configuration['scan_directory']);
        self::assertSame([], array_values(array_diff(scandir($configuration['scan_directory']), ['.', '..'])));
        self::assertFalse($configuration['scanned_files']);
        self::assertSame('', $stderr);
    }

    public function testEmbeddedBuiltinsResolveByNameWithoutFramelessIndices(): void
    {
        $this->verifyBuiltinCalls(false);
    }

    public static function legacyCacheVersions(): iterable
    {
        yield 'process-local frameless calls' => ['vendor-directory-mtime-opcodes-v2', 'anonymous-opcodes-v1'];
        yield 'disabled indirect-variable builtins' => [
            'vendor-directory-mtime-opcodes-v3-portable-calls', 'anonymous-opcodes-v2-portable-calls',
        ];
    }

    public function testBuildConfigurationKeepsTheCompleteFunctionTable(): void
    {
        $generator = $this->generator();
        $path = (new \ReflectionMethod($generator, 'compileConfiguration'))->invoke($generator);
        $ini = parse_ini_file($path);
        self::assertIsArray($ini);
        self::assertArrayNotHasKey('disable_functions', $ini);
        self::assertArrayNotHasKey('opcache.optimization_level', $ini);
    }

    public function testBuildConfigurationPreservesWindowsExtensionPaths(): void
    {
        $extension = 'C:\\PHP SDK\\ext\\php_opcache.dll';
        $generator = $this->generator(false, ['-d', 'zend_extension=' . $extension]);
        $path = (new \ReflectionMethod($generator, 'compileConfiguration'))->invoke($generator);
        $ini = parse_ini_file($path);
        self::assertIsArray($ini);
        self::assertSame($extension, $ini['zend_extension']);
    }

    public function testEmbeddedIndirectVariablesAndArgumentIntrospectionSurviveOptimization(): void
    {
        $this->buildDirectory .= '/with spaces';
        $arguments = $this->opcacheArguments();
        copy(dirname(__DIR__, 2) . '/code/embedded-opcode-indirect-variables.php', $this->ordinaryFile);
        touch($this->ordinaryFile, time() - 10);
        $generator = $this->generator(false, [...$arguments, '-d', 'opcache.opt_debug_level=131072']);
        $batch = $generator->prepare([$this->vendorFile, $this->ordinaryFile], []);
        mkdir($batch->cacheDirectory($this->ordinaryFile), 0777, true);
        [$status, $version, $dump] = (new \ReflectionMethod($generator, 'compileFile'))->invoke(
            $generator, $this->ordinaryFile, $batch->cacheDirectory($this->ordinaryFile),
        );
        self::assertSame(0, $status, $dump);
        self::assertSame(PHP_VERSION, strtok($version, "\r\n"));
        self::assertStringContainsString('after optimizer', $dump);
        self::assertStringNotContainsString('FRAMELESS_ICALL', $dump);
        self::assertStringNotContainsString('JMP_FRAMELESS', $dump);
        $generator->compile($batch);
        [$status, $stdout, $stderr] = $this->runCachedFile(
            $this->ordinaryFile, $batch->cacheDirectory($this->ordinaryFile), $arguments,
            'require $argv[1]; echo json_encode(['
            . '\\EmbeddedOpcodeIndirectVariables\\compactValue("Basic"),'
            . '\\EmbeddedOpcodeIndirectVariables\\extractValue("Basic"),'
            . '\\EmbeddedOpcodeIndirectVariables\\definedValue("Basic"),'
            . '\\EmbeddedOpcodeIndirectVariables\\argumentValues("Basic", "extra"),'
            . '\\EmbeddedOpcodeIndirectVariables\\builtinValues("Basic"),'
            . '\\EmbeddedOpcodeIndirectVariables\\anonymousValue(["A", "B"])]);',
        );
        self::assertSame(0, $status, $stderr);
        self::assertSame('[{"type":"Basic"},"Basic","Basic",[2,"Changed",["Changed","extra"]],["basic",true],"A\\\\B"]', $stdout);
        self::assertSame('', $stderr);
    }

    public function testOldPortableCachesAreRebuiltWithoutForce(): void
    {
        $arguments = $this->opcacheArguments();
        $files = [$this->vendorFile, $this->anonymousFile];
        foreach ($files as $file) {
            file_put_contents($file, '<?php function cachedCompact(string $value): array { $type = $value; return compact("type"); }');
            touch($file, time() - 10);
        }
        $vendor = dirname($this->vendorFile, 2);
        $keys = [
            $this->vendorFile => ['vendor', hash('sha256', implode("\n", [
                'vendor-directory-mtime-opcodes-v3-portable-calls', $vendor, (string) filemtime($vendor), 'build-signature',
            ]))],
            $this->anonymousFile => ['anonymous', hash('sha256', implode("\n", [
                'anonymous-opcodes-v2-portable-calls', $this->anonymousFile, hash_file('sha256', $this->anonymousFile), 'build-signature',
            ]))],
        ];
        $directories = [];
        foreach ($keys as $file => [$kind, $key]) {
            $directories[$file] = $this->buildDirectory . '/cache/opcache/' . $kind . '-' . substr($key, 0, 20);
        }
        $legacy = $this->generator(false, $arguments);
        $legacy->prepare([], []);
        $ini = (new \ReflectionMethod($legacy, 'compileConfiguration'))->invoke($legacy);
        [$status, $functions, $stderr] = $this->runPhp([
            PHP_BINARY, '-n', ...$arguments, '-r', 'echo json_encode(get_defined_functions()["internal"]);',
        ]);
        self::assertSame(0, $status, $stderr);
        $disabled = array_filter(json_decode($functions, true, 512, JSON_THROW_ON_ERROR),
            static fn (string $name): bool => !in_array($name, ['opcache_compile_file', 'exit', 'die', 'clone'], true));
        // Recreate the previous release's actual compile policy, not dummy
        // cache bytes. Whatever the PHP version's legacy result, these keys
        // must be invalidated by the new policy.
        file_put_contents($ini, 'disable_functions=' . implode(',', $disabled) . PHP_EOL, FILE_APPEND);
        $legacyBatch = new EmbeddedOpcodeBatch([], $files, $directories,
            [$this->vendorFile => true], [$this->anonymousFile => true], []);
        $legacyBlobs = $legacy->compile($legacyBatch);
        foreach ($files as $file) {
            [$status, $stdout, $stderr] = $this->runCachedFile($file, $directories[$file], $arguments,
                'require $argv[1]; echo json_encode(cachedCompact("Basic"));');
            self::assertSame(0, $status, $stderr);
            if (str_ends_with($stdout, '[]')) {
                self::assertStringContainsString('Undefined variable $type', $stdout . $stderr);
            } else {
                self::assertSame('{"type":"Basic"}', $stdout);
                self::assertSame('', $stderr);
            }
        }

        $generator = $this->generator(false, $arguments);
        $anonymousKeys = [$this->anonymousFile => '@typephp:anon:test'];
        $batch = $generator->prepare($files, $anonymousKeys);
        self::assertSame([], $batch->cachedBlobs());
        self::assertSame($files, $batch->pendingFiles());
        $blobs = $generator->compile($batch);
        foreach ($files as $file) {
            self::assertNotSame($legacyBlobs[$file], $blobs[$file]);
            [$status, $stdout, $stderr] = $this->runCachedFile($file, $batch->cacheDirectory($file), $arguments,
                'require $argv[1]; echo json_encode(cachedCompact("Basic"));');
            self::assertSame(0, $status, $stderr);
            self::assertSame('{"type":"Basic"}', $stdout);
            self::assertSame('', $stderr);
        }
        $warm = $generator->prepare($files, $anonymousKeys);
        self::assertSame([], $warm->pendingFiles());
        self::assertSame(1, $warm->vendorHits());
        self::assertSame(1, $warm->anonymousHits());
    }

    /** @param list<string> $arguments @return array{int, string, string} */
    private function runCachedFile(string $file, string $cache, array $arguments, string $program): array
    {
        // Mirror TypePHP's system-ID-independent loader in an isolated reader
        // cache. The CLI and embed library can register different startup hooks.
        $reader = $this->directory . '/reader-' . bin2hex(random_bytes(6));
        mkdir($reader, 0777, true);
        $command = [
            PHP_BINARY, '-n', ...$arguments,
            '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_cache_only=1',
            '-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit_buffer_size=0',
            '-d', 'opcache.file_cache=' . $reader,
        ];
        [$status, $stdout, $stderr] = $this->runPhp([
            ...$command, '-r', 'if (!opcache_compile_file($argv[1])) exit(1);', $file,
        ]);
        self::assertSame(0, $status, $stdout . $stderr);
        $findBlob = new \ReflectionMethod(EmbeddedOpcodeGenerator::class, 'findBlob');
        $generator = $this->generator();
        $original = $findBlob->invoke($generator, $cache, $file);
        $destination = $findBlob->invoke($generator, $reader, $file);
        self::assertIsString($original);
        self::assertIsString($destination);
        $bytes = file_get_contents($original);
        $header = file_get_contents($destination, false, null, 0, 40);
        self::assertSame("OPCACHE\0", substr($bytes, 0, 8));
        self::assertSame("OPCACHE\0", substr($header, 0, 8));
        file_put_contents($destination, substr_replace($bytes, substr($header, 8, 32), 8, 32));

        // A cache miss must fail instead of silently recompiling the fixture.
        $source = file_get_contents($file);
        $mtime = filemtime($file);
        $fallback = '<?php throw new \\RuntimeException("OPcache did not replay the generated cache");';
        self::assertLessThanOrEqual(strlen($source), strlen($fallback));
        file_put_contents($file, str_pad($fallback, strlen($source)));
        touch($file, $mtime);
        try {
            return $this->runPhp([...$command, '-r', $program, $file]);
        } finally {
            file_put_contents($file, $source);
            touch($file, $mtime);
        }
    }

    public function testEmbeddedBuiltinsSurviveADifferentFramelessTable(): void
    {
        $this->verifyBuiltinCalls(true);
    }

    public function testFramelessLayoutProbeRejectsACacheMiss(): void
    {
        $this->verifyBuiltinCalls(true, true);
    }

    public function testFramelessLayoutProbeReplaysADifferentSystemId(): void
    {
        $this->verifyBuiltinCalls(true, false, true);
    }

    private function verifyBuiltinCalls(bool $differentLayout, bool $cacheMiss = false, bool $differentSystemId = false): void
    {
        $extensionArguments = $this->opcacheArguments();
        $ffiArguments = [];
        if ($differentLayout) {
            $ffiArguments = $this->ffiArguments();
        }
        file_put_contents($this->anonymousFile, <<<'PHP'
<?php
function embeddedBuiltinCalls(string $value): array {
    return [strtolower($value), ltrim($value, 'A'), str_ends_with($value, 'Z'),
        array_diff_key(['keep' => 1, 'drop' => 2], ['drop' => 0]), str_contains($value, 'b'),
        implode('-', [$value, 'tail'])];
}
return 'cached';
PHP);
        touch($this->anonymousFile, time() - 10);
        $generator = $this->generator(false, [...$extensionArguments, '-d', 'opcache.opt_debug_level=131072']);
        $batch = $generator->prepare([$this->vendorFile, $this->anonymousFile], [$this->anonymousFile => '@typephp:anon:test']);
        mkdir($batch->cacheDirectory($this->anonymousFile), 0777, true);
        [$status, $version, $dump] = (new \ReflectionMethod($generator, 'compileFile'))->invoke(
            $generator, $this->anonymousFile, $batch->cacheDirectory($this->anonymousFile),
        );

        self::assertSame(0, $status, $dump);
        self::assertSame(PHP_VERSION, strtok($version, "\r\n"));
        self::assertStringContainsString('strtolower', $dump);
        self::assertStringNotContainsString('FRAMELESS_ICALL', $dump);
        self::assertStringNotContainsString('JMP_FRAMELESS', $dump);
        $blobs = $generator->compile($batch);
        self::assertArrayHasKey($this->anonymousFile, $blobs);
        if ($differentSystemId) {
            $original = $blobs[$this->anonymousFile];
            $bytes = file_get_contents($original);
            $systemId = substr($bytes, 8, 32);
            $otherId = str_repeat('0', 32);
            $other = str_replace(
                '/' . $systemId . '/', '/' . $otherId . '/', str_replace('\\', '/', $original), $replacements,
            );
            self::assertSame(1, $replacements);
            mkdir(dirname($other), 0777, true);
            file_put_contents($other, substr_replace($bytes, $otherId, 8, 32));
            self::assertTrue(unlink($original));
            $blobs[$this->anonymousFile] = $other;
        }
        if ($differentLayout) {
            $mtime = filemtime($this->anonymousFile);
            $length = filesize($this->anonymousFile);
            // Preserve the size and timestamp but change the return marker.
            // A cache miss is now distinguishable from a cached execution.
            file_put_contents($this->anonymousFile, str_pad("<?php return 'source';", $length));
            touch($this->anonymousFile, $mtime + ($cacheMiss ? 1 : 0));
        }

        // Load the produced cache in a fresh process with all normal builtins
        // enabled. The build-only disabled-functions policy must not leak into
        // the cached program's execution.
        $execute = $differentLayout
            ? [dirname(__DIR__, 2) . '/code/embedded-opcode-frameless-layout.php', $this->anonymousFile, $blobs[$this->anonymousFile]]
            : ['-r', 'require $argv[1]; echo json_encode(embeddedBuiltinCalls("AbZ"));', $this->anonymousFile];
        [$status, $stdout, $stderr] = $this->runPhp([
            PHP_BINARY, '-n', ...$extensionArguments, ...$ffiArguments,
            '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_cache_only=1',
            '-d', 'opcache.file_update_protection=0',
            '-d', 'opcache.validate_timestamps=1',
            '-d', 'opcache.jit_buffer_size=0',
            '-d', 'opcache.file_cache=' . $batch->cacheDirectory($this->anonymousFile),
            ...$execute,
        ]);
        if ($cacheMiss) {
            self::assertNotSame(0, $status);
            self::assertStringContainsString('OPcache did not replay the generated cache', $stdout . $stderr);
            return;
        }
        self::assertSame(0, $status, $stdout . $stderr);
        self::assertSame('["abz","bZ",true,{"keep":1},true,"AbZ-tail"]', $stdout);
    }

    /** @return list<string> */
    private function ffiArguments(): array
    {
        $extension = ini_get('extension_dir') . DIRECTORY_SEPARATOR
            . (PHP_OS_FAMILY === 'Windows' ? 'php_ffi.dll' : 'ffi.' . PHP_SHLIB_SUFFIX);
        foreach ([['-d', 'ffi.enable=1'], ['-d', 'ffi.enable=1', '-d', 'extension=' . $extension]] as $arguments) {
            [$status] = $this->runPhp([
                PHP_BINARY, '-n', ...$arguments, '-r', 'exit(class_exists("FFI") ? 0 : 1);',
            ]);
            if ($status === 0) {
                return $arguments;
            }
        }
        self::markTestSkipped('FFI is needed only to simulate a different frameless table in this test');
    }

    /** @return list<string> */
    private function opcacheArguments(): array
    {
        $extension = ini_get('extension_dir') . DIRECTORY_SEPARATOR
            . (PHP_OS_FAMILY === 'Windows' ? 'php_opcache.dll' : 'opcache.' . PHP_SHLIB_SUFFIX);
        foreach ([[], ['-d', 'zend_extension=' . $extension]] as $arguments) {
            [$status] = $this->runPhp([
                PHP_BINARY, '-n', ...$arguments, '-r', 'exit(function_exists("opcache_compile_file") ? 0 : 1);',
            ]);
            if ($status === 0) {
                return $arguments;
            }
        }
        self::markTestSkipped('The build PHP CLI needs OPcache for the file-cache integration test');
    }

    /** @param list<string> $command
     * @return array{int, string, string}
     */
    private function runPhp(array $command): array
    {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), (string) $stdout, (string) $stderr];
    }

    public function testWorkerCountAndRequestIsolation(): void
    {
        $generator = $this->generator(false, $this->opcacheArguments(), 3);
        $files = [];
        for ($index = 0; $index < 9; ++$index) {
            $file = dirname($this->vendorFile) . '/'
                . ($index === 0 ? "worker 雪 ' 0.php" : 'worker-' . $index . '.php');
            file_put_contents($file, '<?php function repeatedWorkerFunction(): int { return 1; } class RepeatedWorkerClass {}');
            $files[] = $file;
        }
        $batch = $generator->prepare($files, []);
        $trace = $this->directory . '/worker-pids.txt';
        $driver = $this->buildDirectory . '/cache/opcache/compile-embedded-opcodes.php';
        file_put_contents($driver, '<?php echo PHP_VERSION, "\\n"; '
            . 'file_put_contents(' . var_export($trace, true) . ', getmypid() . "\\n", FILE_APPEND | LOCK_EX); '
            . 'if (!opcache_compile_file($argv[1])) throw new RuntimeException("OPcache could not compile: " . $argv[1]);');
        $progress = [];
        $blobs = $generator->compile($batch, null,
            static function (int $completed, int $total, string $file) use (&$progress): void {
                $progress[] = [$completed, $total, $file];
            });
        self::assertCount(9, $blobs);
        self::assertSame(range(1, 9), array_column($progress, 0));
        self::assertSame([9], array_values(array_unique(array_column($progress, 1))));
        $pids = array_count_values(file($trace, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        self::assertCount(3, $pids);
        self::assertSame([3, 3, 3], array_values($pids));
        foreach ($blobs as $blob) {
            self::assertFileExists($blob);
            self::assertStringNotContainsString('/jobs-', $blob);
        }
        self::assertSame([], glob($this->buildDirectory . '/cache/opcache/jobs-*'));
    }

    public function testBadVendorFileDoesNotPoisonTheNextRequest(): void
    {
        $generator = $this->generator(false, $this->opcacheArguments());
        $bad = dirname($this->vendorFile) . '/bad.php';
        $last = dirname($this->vendorFile) . '/last.php';
        file_put_contents($this->vendorFile, '<?php function isolatedDeclaration(): int { return 1; }');
        file_put_contents($bad, '<?php invalid PHP syntax !!!');
        file_put_contents($last, '<?php function isolatedDeclaration(): int { return 2; }');
        $files = [$this->vendorFile, $bad, $last];
        $skipped = [];
        $blobs = $generator->compile($generator->prepare($files, []),
            static function (string $file) use (&$skipped): void { $skipped[] = $file; });
        self::assertCount(2, $blobs);
        self::assertSame([$bad], $skipped);
        $warm = $generator->prepare($files, []);
        self::assertSame([], $warm->pendingFiles());
        self::assertSame(2, $warm->vendorHits());
        self::assertSame(1, $warm->skippedVendorCount());
    }

    public function testWarmBatchDoesNotPrepareAWorker(): void
    {
        $generator = $this->generator();
        $batch = $generator->prepare([$this->vendorFile], []);
        $blob = $this->writeBlob($batch->cacheDirectory($this->vendorFile), $this->vendorFile, 'cached');
        (new \ReflectionProperty($generator, 'nativeCompiler'))->setValue($generator,
            static fn (): string => throw new \RuntimeException('Warm cache must not start a worker'));
        self::assertSame([$this->vendorFile => $blob], $generator->compile($generator->prepare([$this->vendorFile], [])));
    }

    public function testAnonymousCompileFailureRetainsWorkerDiagnostics(): void
    {
        $generator = $this->generator(false, $this->opcacheArguments(), 2);
        file_put_contents($this->anonymousFile, '<?php invalid syntax !!!');
        $batch = $generator->prepare([$this->anonymousFile, $this->vendorFile], [$this->anonymousFile => 'anonymous']);
        try {
            $generator->compile($batch);
            self::fail('Invalid anonymous source must fail the build');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString($this->anonymousFile, $error->getMessage());
            self::assertStringContainsString('OPcache could not compile:', $error->getMessage());
        }
        self::assertNotEmpty(glob($this->buildDirectory . '/cache/opcache/jobs-*/*.log'));
        self::assertSame([], glob($batch->cacheDirectory($this->anonymousFile) . '/skipped-*'));
    }

    public function testVendorFileContentChangesInvalidateOnlyThatFile(): void
    {
        $other = dirname($this->vendorFile) . '/other.php';
        file_put_contents($other, '<?php return 9;');
        $generator = $this->generator();
        $first = $generator->prepare([$this->vendorFile, $other], []);
        $this->writeBlob($first->cacheDirectory($this->vendorFile), $this->vendorFile, 'old');
        $otherBlob = $this->writeBlob($first->cacheDirectory($other), $other, 'unchanged');
        $vendor = dirname($this->vendorFile, 2);
        $mtime = filemtime($vendor);
        $sourceMtime = filemtime($this->vendorFile);
        file_put_contents($this->vendorFile, '<?php return 2;');
        touch($this->vendorFile, $sourceMtime);
        touch($vendor, $mtime);
        $changed = $generator->prepare([$this->vendorFile, $other], []);
        self::assertSame([$this->vendorFile], $changed->pendingFiles());
        self::assertSame([$other => $otherBlob], $changed->cachedBlobs());
        self::assertNotSame($first->cacheDirectory($this->vendorFile), $changed->cacheDirectory($this->vendorFile));
        touch($vendor, $mtime + 20);
        $touched = $generator->prepare([$this->vendorFile, $other], []);
        self::assertSame($changed->cacheDirectory($this->vendorFile), $touched->cacheDirectory($this->vendorFile));
        self::assertSame([$other => $otherBlob], $touched->cachedBlobs());
    }

    public function testChangedSkippedVendorSourceIsRetried(): void
    {
        $generator = $this->generator();
        $first = $generator->prepare([$this->vendorFile], []);
        $directory = $first->cacheDirectory($this->vendorFile);
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/skipped-' . hash('sha256', $this->vendorFile) . '.txt', 'skipped');
        file_put_contents($this->vendorFile, '<?php return 22;');
        $next = $generator->prepare([$this->vendorFile], []);
        self::assertSame([$this->vendorFile], $next->pendingFiles());
        self::assertSame(0, $next->skippedVendorCount());
    }

    public function testSourceChangeBetweenPrepareAndCompileIsRejected(): void
    {
        $generator = $this->generator();
        $first = $generator->prepare([$this->vendorFile], []);
        $this->writeBlob($first->cacheDirectory($this->vendorFile), $this->vendorFile, 'cached');
        $warm = $generator->prepare([$this->vendorFile], []);
        file_put_contents($this->vendorFile, '<?php return 33;');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Embedded source changed during compilation:');
        $generator->compile($warm);
    }

    public function testPruningKeepsActiveReadersAndBoundsInactiveVersions(): void
    {
        $generator = $this->generator();
        $first = $generator->prepare([$this->vendorFile], []);
        $oldBlob = $this->writeBlob($first->cacheDirectory($this->vendorFile), $this->vendorFile, 'active');
        touch($first->cacheDirectory($this->vendorFile), time() - 40 * 86400);
        file_put_contents($this->vendorFile, '<?php return 2;');
        $next = $generator->prepare([$this->vendorFile], []);
        self::assertFileExists($oldBlob);
        unset($first, $next);
        for ($i = 3; $i < 7; ++$i) {
            file_put_contents($this->vendorFile, '<?php return ' . $i . ';');
            $batch = $generator->prepare([$this->vendorFile], []);
            $this->writeBlob($batch->cacheDirectory($this->vendorFile), $this->vendorFile, 'current');
            $fileDirectory = dirname($batch->cacheDirectory($this->vendorFile));
            unset($batch);
        }
        self::assertFileDoesNotExist($oldBlob);
        self::assertLessThanOrEqual(2, count(glob($fileDirectory . '/*', GLOB_ONLYDIR)));
        $unmanaged = $this->buildDirectory . '/cache/opcache/unmanaged';
        mkdir($unmanaged);
        for ($i = 1; $i <= 10; ++$i) {
            $old = $this->buildDirectory . '/cache/opcache/vendor-' . sprintf('%020x', $i);
            mkdir($old);
            touch($old, time() - $i);
        }
        $batch = $generator->prepare([$this->vendorFile], []);
        self::assertCount(8, glob($this->buildDirectory . '/cache/opcache/vendor-*', GLOB_ONLYDIR));
        self::assertDirectoryExists($unmanaged);
    }

    public function testVendorContentRefreshLoadsNewOpcodes(): void
    {
        $arguments = $this->opcacheArguments();
        $generator = $this->generator(false, $arguments);
        file_put_contents($this->vendorFile, '<?php function cacheValue(): int { return 1; }' . str_repeat(' ', 100));
        $first = $generator->prepare([$this->vendorFile], []);
        $generator->compile($first);
        file_put_contents($this->vendorFile, '<?php function cacheValue(): int { return 2; }' . str_repeat(' ', 100));
        $second = $generator->prepare([$this->vendorFile], []);
        self::assertSame([$this->vendorFile], $second->pendingFiles());
        $generator->compile($second);
        [$status, $stdout, $stderr] = $this->runCachedFile($this->vendorFile,
            $second->cacheDirectory($this->vendorFile), $arguments, 'require $argv[1]; echo cacheValue();');
        self::assertSame(0, $status, $stderr);
        self::assertSame('2', $stdout);
        self::assertSame('', $stderr);
        self::assertSame([], $generator->prepare([$this->vendorFile], [])->pendingFiles());
    }

    /** @param list<string> $extensionArguments */
    private function generator(bool $force = false, array $extensionArguments = [], int $jobs = 1): EmbeddedOpcodeGenerator
    {
        return new EmbeddedOpcodeGenerator(
            $this->buildDirectory,
            'app',
            PHP_BINARY,
            $extensionArguments,
            PHP_VERSION,
            'build-signature',
            $force,
            function (): string {
                $previous = getenv('PHP_HOME');
                putenv('PHP_HOME=' . (PHP_OS_FAMILY === 'Windows' ? dirname(PHP_BINARY) : dirname(PHP_BINARY, 2)));
                try {
                    $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
                    (new \ReflectionMethod($compiler, 'setBuildDir'))->invoke(
                        $compiler, TYPEPHP_ROOT_PATH . '/build/phpunit opcode compiler',
                    );
                    (new \ReflectionMethod($compiler, 'probeOpcodeBuildExtensionArgs'))->invoke($compiler);
                    return (new \ReflectionMethod($compiler, 'prepareEmbeddedOpcodeCompiler'))->invoke($compiler);
                } finally {
                    putenv($previous === false ? 'PHP_HOME' : 'PHP_HOME=' . $previous);
                }
            },
            $jobs,
        );
    }

    private function writeBlob(string $cacheDirectory, string $source, string $contents): string
    {
        $blob = $cacheDirectory . '/system' . $source . '.bin';
        mkdir(dirname($blob), 0777, true);
        file_put_contents($blob, $contents);
        return $blob;
    }
}
