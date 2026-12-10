<?php

namespace TypePhp\Tests\Build;

use PHPUnit\Framework\TestCase;
use TypePhp\Backend\CompilerBackend;
use TypePhp\Build\CompileOptions;
use TypePhp\Build\NativeBuilder;
use TypePhp\Build\PrecompiledHeaderManager;

final class PrecompiledHeaderManagerTest extends TestCase
{
    private string $cacheDirectory;

    protected function setUp(): void
    {
        $this->cacheDirectory = sys_get_temp_dir() . '/typephp_pch_' . bin2hex(random_bytes(8));
        mkdir($this->cacheDirectory, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->cacheDirectory);
    }

    public function testPreparePrunesExpiredAndExcessCacheEntries(): void
    {
        $oldDirectory = $this->createCacheEntry(1, time() - 31 * 86400);
        for ($i = 2; $i <= 10; $i++) {
            $this->createCacheEntry($i, time() - (10 - $i));
        }
        $unmanagedDirectory = $this->cacheDirectory . '/keep-me';
        mkdir($unmanagedDirectory);

        $backend = $this->createMock(CompilerBackend::class);
        $backend->method('supportsPrecompiledHeaders')->willReturn(true);
        $backend->method('getName')->willReturn('test');
        $backend->method('getCompilerCommand')->willReturn('true');
        $backend->method('getPrecompiledHeaderArtifact')
            ->willReturnCallback(static fn(string $header): string => $header . '.gch');
        $backend->method('buildCompileCommand')->willReturnCallback(
            static fn(string $source, string $object): string => 'touch ' . escapeshellarg($object),
        );
        $backend->method('buildNativeCompileCommand')
            ->willReturnCallback(
                static fn(string $source, string $object): string => 'touch ' . escapeshellarg($object),
            );

        $result = (new PrecompiledHeaderManager($backend, new NativeBuilder($backend)))->prepare(
            ['cstring', 'phpx.h'],
            [],
            $this->cacheDirectory,
            new CompileOptions([]),
        );

        $this->assertFileExists($result['artifact']);
        $this->assertStringContainsString("#include <cstring>\n#include <phpx.h>\n", file_get_contents($result['header']));
        $this->assertDirectoryDoesNotExist($oldDirectory);
        $this->assertDirectoryExists($unmanagedDirectory);

        $managedEntries = array_filter(
            scandir($this->cacheDirectory),
            static fn(string $entry): bool => preg_match('/^[a-f0-9]{24}$/D', $entry) === 1,
        );
        $this->assertCount(8, $managedEntries);
    }

    public function testDependencyMtimeChangeInvalidatesCachedArtifact(): void
    {
        $dependencyDirectory = $this->cacheDirectory . '/dependencies';
        mkdir($dependencyDirectory);
        $dependency = $dependencyDirectory . '/runtime.h';
        file_put_contents($dependency, "#pragma once\n");

        $backend = $this->createMock(CompilerBackend::class);
        $backend->method('supportsPrecompiledHeaders')->willReturn(true);
        $backend->method('getName')->willReturn('test');
        $backend->method('getCompilerCommand')->willReturn('true');
        $backend->method('getPrecompiledHeaderArtifact')
            ->willReturnCallback(static fn(string $header): string => $header . '.gch');
        $backend->method('buildCompileCommand')->willReturnCallback(
            static fn(string $source, string $object): string => 'touch ' . escapeshellarg($object),
        );
        $backend->method('buildNativeCompileCommand')
            ->willReturnCallback(
                static fn(string $source, string $object): string => 'touch ' . escapeshellarg($object),
            );

        $manager = new PrecompiledHeaderManager($backend, new NativeBuilder($backend));
        $options = new CompileOptions([]);
        $first = $manager->prepare(['runtime.h'], [$dependencyDirectory], $this->cacheDirectory, $options);
        $cached = $manager->prepare(['runtime.h'], [$dependencyDirectory], $this->cacheDirectory, $options);

        touch($dependency, filemtime($dependency) + 10);
        clearstatcache(true, $dependency);
        $refreshed = $manager->prepare(['runtime.h'], [$dependencyDirectory], $this->cacheDirectory, $options);

        $this->assertFalse($first['cached']);
        $this->assertTrue($cached['cached']);
        $this->assertFalse($refreshed['cached']);
        $this->assertNotSame($first['artifact'], $refreshed['artifact']);
    }

    public function testSameSizeRewritePreservingMtimeInvalidatesDigest(): void
    {
        $dependencyDirectory = $this->cacheDirectory . '/dependencies';
        mkdir($dependencyDirectory);
        $dependency = $dependencyDirectory . '/runtime.h';
        file_put_contents($dependency, '#define VALUE 1');
        $mtime = time() - 60;
        touch($dependency, $mtime);
        $backend = $this->createMock(CompilerBackend::class);
        $backend->method('supportsPrecompiledHeaders')->willReturn(true);
        $backend->method('getCompilerCommand')->willReturn('true');
        $backend->method('getPrecompiledHeaderArtifact')
            ->willReturnCallback(static fn(string $header): string => $header . '.gch');
        $backend->method('buildCompileCommand')->willReturnCallback(
            static fn(string $source, string $object): string => 'touch ' . escapeshellarg($object),
        );
        $backend->method('buildNativeCompileCommand')
            ->willReturnCallback(static fn(string $source, string $object): string => 'touch ' . escapeshellarg($object));
        $manager = new PrecompiledHeaderManager($backend, new NativeBuilder($backend));
        $first = $manager->prepare(['runtime.h'], [$dependencyDirectory], $this->cacheDirectory, new CompileOptions([]));
        file_put_contents($dependency, '#define VALUE 2');
        touch($dependency, $mtime);
        $second = $manager->prepare(['runtime.h'], [$dependencyDirectory], $this->cacheDirectory, new CompileOptions([]));
        self::assertNotSame($first['artifact'], $second['artifact']);
        self::assertFalse($second['cached']);
    }

    public function testDependencyPathsDecodeMakeEscapesAndWindowsPaths(): void
    {
        $backend = $this->createMock(CompilerBackend::class);
        $manager = new PrecompiledHeaderManager($backend, new NativeBuilder($backend));
        $file = $this->cacheDirectory . '/inputs.d';
        file_put_contents($file, <<<'DEP'
typephp-pch: /project\ dir/a.h \
 /tmp/a\#b.h /tmp/x$$y.h C:\SDK\foo.h C:/SDK/with\ space.h
DEP);
        $method = new \ReflectionMethod($manager, 'readDependencyFile');
        self::assertSame(['/project dir/a.h', '/tmp/a#b.h', '/tmp/x$y.h', 'C:\\SDK\\foo.h', 'C:/SDK/with space.h'],
            $method->invoke($manager, $file));
        file_put_contents($file, str_replace("\n", "\r\n", file_get_contents($file)));
        self::assertSame(['/project dir/a.h', '/tmp/a#b.h', '/tmp/x$y.h', 'C:\\SDK\\foo.h', 'C:/SDK/with space.h'],
            $method->invoke($manager, $file));
    }

    public static function nativeBackends(): iterable
    {
        yield 'Clang' => ['clang++', \TypePhp\Backend\Clang::class];
        yield 'GCC' => ['g++', \TypePhp\Backend\Gcc::class];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nativeBackends')]
    public function testUntrackedTransitiveHeadersAndCorruptArtifactsAreRebuilt(string $compiler, string $backendClass): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Unix compiler integration probe');
        }
        exec($compiler . ' --version 2>&1', $output, $status);
        if ($status !== 0) {
            self::markTestSkipped($compiler . ' is unavailable');
        }
        $project = $this->cacheDirectory . '/project headers';
        $external = $this->cacheDirectory . '/external headers';
        mkdir($project);
        mkdir($external);
        $dependency = $external . '/system.h';
        file_put_contents($dependency, "#define CACHE_VALUE 1\n");
        file_put_contents($project . '/runtime.h', "#pragma once\n#include <system.h>\n");
        $backend = new $backendClass(new \TypePhp\Platform\Linux(), $compiler);
        $builder = new NativeBuilder($backend);
        $manager = new PrecompiledHeaderManager($backend, $builder);
        $options = new CompileOptions(['optimize' => 0, 'cpp_std' => 'c++17',
            'include_paths' => [$project], 'cxxflags' => '-isystem ' . escapeshellarg($external)]);
        $first = $manager->prepare(['runtime.h'], [$project], $this->cacheDirectory, $options);
        $cached = $manager->prepare(['runtime.h'], [$project], $this->cacheDirectory, $options);
        self::assertTrue($cached['cached']);
        self::assertSame($first['artifact'], $cached['artifact']);
        $mtime = filemtime($dependency);
        file_put_contents($dependency, "#define CACHE_VALUE 2\n");
        touch($dependency, $mtime + 10);
        $next = $manager->prepare(['runtime.h'], [$project], $this->cacheDirectory, $options);
        self::assertFalse($next['cached']);
        self::assertNotSame($first['artifact'], $next['artifact']);
        self::assertFileExists($first['artifact']); // Still protected by the earlier reader lease.
        $source = $project . '/check.cc';
        file_put_contents($source, 'static_assert(CACHE_VALUE == 2);');
        $compile = $options->with('precompiled_header', ['header' => $next['header'], 'artifact' => $next['artifact']]);
        $result = $builder->compile($source, $project . '/check.o', $compile, null, true);
        self::assertSame(0, $result['status'], implode("\n", $result['output']));
        $key = $result['command'];
        file_put_contents($next['artifact'], 'truncated');
        $repaired = $manager->prepare(['runtime.h'], [$project], $this->cacheDirectory, $options);
        self::assertFalse($repaired['cached']);
        self::assertNotSame($next['artifact'], $repaired['artifact']);
        $compile = $options->with('precompiled_header', ['header' => $repaired['header'], 'artifact' => $repaired['artifact']]);
        $result = $builder->compile($source, $project . '/check.o', $compile, null, true);
        self::assertSame(0, $result['status'], implode("\n", $result['output']));
        self::assertNotSame($key, $result['command']);
        file_put_contents($source, 'this is not valid C++;');
        $result = $builder->compile($source, $project . '/bad.o', $compile, null, true);
        self::assertNotSame(0, $result['status']);
        $warm = $manager->prepare(['runtime.h'], [$project], $this->cacheDirectory, $options);
        self::assertTrue($warm['cached']);
        $old = $first['artifact'];
        unset($first, $cached, $next, $repaired, $warm);
        $pruned = $manager->prepare(['runtime.h'], [$project], $this->cacheDirectory, $options);
        self::assertFileDoesNotExist($old);
        self::assertTrue($pruned['cached']);
    }

    private function createCacheEntry(int $number, int $mtime): string
    {
        $directory = $this->cacheDirectory . '/' . sprintf('%024x', $number);
        mkdir($directory);
        file_put_contents($directory . '/typephp_pch.hpp.gch', 'cached');
        touch($directory, $mtime);
        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}
