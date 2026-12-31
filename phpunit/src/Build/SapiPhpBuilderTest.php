<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Tests\Build;

use PHPUnit\Framework\TestCase;
use TypePhp\Build\CompilerToolchain;
use TypePhp\Build\SapiPhpBuilder;
use TypePhp\Build\SwooleThreadBackend;

/**
 * @internal
 * @coversNothing
 */
final class SapiPhpBuilderTest extends TestCase
{
    public function testExtractsUniqueMakeObjectTargetsForProgress(): void
    {
        $builder = new SapiPhpBuilder(__DIR__, static function (string $message): void {});
        $method = new \ReflectionMethod($builder, 'extractObjectTargets');

        self::assertSame([
            'ext/json/json.lo',
            'Zend/zend.lo',
            'main/main.lo',
        ], $method->invoke($builder, implode("\n", [
            'cc -c ext/json/json.c -o ext/json/json.lo -MMD',
            "cc -c Zend/zend.c -o 'Zend/zend.lo' -MMD",
            'cc -c main/main.c -o "main/main.lo" -MMD',
            'cc -c ext/json/json.c -o ext/json/json.lo -MMD',
            'cc objects.o -o sapi/cli/php',
        ])));
    }

    public function testAbbreviatesLongArchiverCommands(): void
    {
        $builder = new SapiPhpBuilder(__DIR__, static function (string $message): void {});
        $method = new \ReflectionMethod($builder, 'displayCommand');

        self::assertSame(
            "'ar' 'rcs' '/tmp/libphp.a' '@<6 object files>'",
            $method->invoke($builder, [
                'ar',
                'rcs',
                '/tmp/libphp.a',
                'one.o',
                'two.o',
                'three.o',
                'four.o',
                'five.o',
                'six.o',
            ]),
        );
    }

    public function testBuildsArchiveCommandForSelectedToolchain(): void
    {
        $gcc = new SapiPhpBuilder(
            __DIR__,
            static function (string $message): void {},
            toolchain: new CompilerToolchain(
                '/opt/gcc/bin/gcc',
                '/opt/gcc/bin/g++',
                '/opt/gcc/bin/gcc-ar',
                CompilerToolchain::ARCHIVER_UNIX,
            ),
        );
        $method = new \ReflectionMethod($gcc, 'archiveCommand');
        self::assertSame(
            ['/opt/gcc/bin/gcc-ar', 'rcs', '/tmp/libphp.a', '@/tmp/objects.rsp'],
            $method->invoke($gcc, '/tmp/libphp.a', '@/tmp/objects.rsp'),
        );

        $msvc = new SapiPhpBuilder(
            __DIR__,
            static function (string $message): void {},
            toolchain: new CompilerToolchain('cl', 'cl', 'lib.exe', CompilerToolchain::ARCHIVER_MSVC),
        );
        self::assertSame(
            ['lib.exe', '/NOLOGO', '/OUT:C:\\tmp\\php.lib', '@C:\\tmp\\objects.rsp'],
            $method->invoke($msvc, 'C:\\tmp\\php.lib', '@C:\\tmp\\objects.rsp'),
        );
    }

    public function testReservesOneProgressStepUntilMakeActuallyFinishes(): void
    {
        $builder = new SapiPhpBuilder(__DIR__, static function (string $message): void {});
        $method = new \ReflectionMethod($builder, 'liveProgressValue');

        self::assertSame(630, $method->invoke($builder, 634, 634));
        self::assertSame(512, $method->invoke($builder, 512, 634));
        self::assertSame(0, $method->invoke($builder, 1, 1));
    }

    public function testThreadBuildRejectsNtsBeforeDownloadingPhp(): void
    {
        $builder = new SapiPhpBuilder(__DIR__, static function (string $message): void {});
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('php-builder.zts: on');
        $builder->prepare('8.5', ['embed'], 1, ['swoole'], zts: false, requiresThreads: true);
    }

    public function testThreadProbeRejectsIncompleteRuntime(): void
    {
        $probe = $this->threadProbe();
        SwooleThreadBackend::validate($probe, '/private/php');
        foreach ([
            [['zts' => false], 'missing ZTS'],
            [['version' => '6.3.1'], '6.3.1'],
            [['version' => '6.4.0'], '6.4.0'],
            [['classes' => ['Swoole\\Thread']], 'Swoole\\Thread\\Lock'],
            [['methods' => ['join', 'getExitStatus']], 'getResult'],
        ] as [$overrides, $expected]) {
            try {
                SwooleThreadBackend::validate($overrides + $probe, '/private/php');
                self::fail('Accepted an incomplete thread backend');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString($expected, $e->getMessage());
            }
        }
    }

    private function threadProbe(): array
    {
        return [
            'extensions' => ['Core', 'swoole'],
            'zts' => true,
            'version' => '6.3.2',
            'classes' => array_map(static fn (string $type): string => 'Swoole\\' . $type, SwooleThreadBackend::TYPES),
            'methods' => ['join', 'getExitStatus', 'getResult', 'getArguments'],
        ];
    }

    public function testCacheRequiresTheSameRequestedExtensions(): void
    {
        $directory = sys_get_temp_dir() . '/typephp-runtime-cache-' . bin2hex(random_bytes(6));
        $root = $directory . '/php-8.4.25-test';
        $builder = new SapiPhpBuilder(__DIR__, static function (string $message): void {});
        $phpxBuild = (new \ReflectionMethod($builder, 'phpxBuildDirectoryName'))->invoke($builder);
        foreach (['build', 'install/bin', 'install/lib', $phpxBuild . '/lib', 'source'] as $child) {
            mkdir($root . '/' . $child, 0777, true);
        }
        foreach (['build/Makefile', 'install/lib/libphp.a', $phpxBuild . '/lib/libphpx.a'] as $file) {
            file_put_contents($root . '/' . $file, 'fixture');
        }
        file_put_contents($root . '/install/bin/php', '#!/bin/sh');
        chmod($root . '/install/bin/php', 0755);
        $metadata = [
            'source' => $root . '/source',
            'compatibility' => 'same-platform',
            'requested_extensions' => ['curl', 'mbstring'],
            'enabled_extensions' => ['Core', 'curl', 'mbstring'],
            'sapis' => ['embed'],
        ];
        $method = new \ReflectionMethod($builder, 'findCompatibleRuntime');
        try {
            file_put_contents($root . '/runtime.json', json_encode($metadata, JSON_THROW_ON_ERROR));
            self::assertNull($method->invoke($builder, $directory, '8.4.25', 'same-platform', ['curl']));
            self::assertNull($method->invoke($builder, $directory, '8.4.25', 'same-platform', []));
            self::assertNotNull($method->invoke($builder, $directory, '8.4.25', 'same-platform', ['curl', 'mbstring']));
            self::assertNull($method->invoke($builder, $directory, '8.4.25', 'old-policy', ['curl', 'mbstring']));

            $metadata['requested_extensions'] = ['curl'];
            $metadata['enabled_extensions'] = ['Core'];
            file_put_contents($root . '/runtime.json', json_encode($metadata, JSON_THROW_ON_ERROR));
            self::assertNull($method->invoke($builder, $directory, '8.4.25', 'same-platform', ['curl']));

            unset($metadata['requested_extensions']);
            file_put_contents($root . '/runtime.json', json_encode($metadata, JSON_THROW_ON_ERROR));
            self::assertNull($method->invoke($builder, $directory, '8.4.25', 'same-platform', []));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testPhpxSourceFingerprintTracksSourceChangesAndIgnoresUnrelatedFiles(): void
    {
        $directory = sys_get_temp_dir() . '/typephp-phpx-fingerprint-' . bin2hex(random_bytes(6));
        $copyA = $directory . '/copy-a';
        $copyB = $directory . '/copy-b';
        try {
            $this->createPhpxFixture($copyA, 'v1');
            $this->createPhpxFixture($copyB, 'v1');
            file_put_contents($copyA . '/README.md', 'docs a');
            file_put_contents($copyB . '/README.md', 'docs b');

            $nameFor = static function (string $phpxDir): string {
                $builder = new SapiPhpBuilder($phpxDir, static function (string $message): void {});
                return (string) (new \ReflectionMethod($builder, 'phpxBuildDirectoryName'))->invoke($builder);
            };

            $baseline = $nameFor($copyA);
            self::assertMatchesRegularExpression('/^phpx-build-[a-f0-9]{16}$/', $baseline);
            self::assertSame($baseline, $nameFor($copyA . '/'));
            self::assertSame($baseline, $nameFor($copyB));

            foreach ([
                'include/phpx.h',
                'src/core/base.cc',
                'sapi-static/CMakeLists.txt',
                'thirdparty/wren-gc/src/wren_gc.c',
            ] as $relative) {
                $file = $copyA . '/' . $relative;
                $original = (string) file_get_contents($file);
                file_put_contents($file, $original . "\n// updated\n");
                self::assertNotSame($baseline, $nameFor($copyA), "Expected {$relative} edit to change fingerprint");
                file_put_contents($file, $original);
                self::assertSame($baseline, $nameFor($copyA));
            }

            file_put_contents($copyA . '/src/core/extra.cc', '// extra');
            self::assertNotSame($baseline, $nameFor($copyA));
            unlink($copyA . '/src/core/extra.cc');
            self::assertSame($baseline, $nameFor($copyA));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testLegacyUnversionedPhpxBuildDirectoryIsNotReused(): void
    {
        $directory = sys_get_temp_dir() . '/typephp-legacy-phpx-' . bin2hex(random_bytes(6));
        $phpx = $directory . '/phpx';
        $root = $directory . '/cache/php-8.4.25-test';
        try {
            $this->createPhpxFixture($phpx, 'v1');
            foreach (['build', 'install/bin', 'install/lib', 'phpx-build/lib', 'source'] as $child) {
                mkdir($root . '/' . $child, 0777, true);
            }
            foreach (['build/Makefile', 'install/lib/libphp.a', 'phpx-build/lib/libphpx.a'] as $file) {
                file_put_contents($root . '/' . $file, 'legacy');
            }
            file_put_contents($root . '/install/bin/php', '#!/bin/sh');
            chmod($root . '/install/bin/php', 0755);
            file_put_contents($root . '/runtime.json', json_encode([
                'source' => $root . '/source',
                'compatibility' => 'same-platform',
                'requested_extensions' => [],
                'enabled_extensions' => ['Core'],
                'sapis' => ['embed'],
            ], JSON_THROW_ON_ERROR));

            $builder = new SapiPhpBuilder($phpx, static function (string $message): void {});
            $method = new \ReflectionMethod($builder, 'findCompatibleRuntime');
            self::assertNull($method->invoke($builder, $directory . '/cache', '8.4.25', 'same-platform', []));
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testChangingPhpxSourcesInvalidatesCachedLibphpxAndReusesPrivatePhp(): void
    {
        if (!in_array(PHP_OS_FAMILY, ['Linux', 'Darwin'], true)) {
            self::markTestSkipped('Private PHP builds require Linux or macOS');
        }
        $directory = sys_get_temp_dir() . '/typephp-phpx-cache-' . bin2hex(random_bytes(6));
        $source = $directory . '/.typephp/src/php-8.5.14';
        $phpxV1 = $directory . '/phpx-v1';
        $phpxV2 = $directory . '/phpx-v2';
        $fakeBin = $directory . '/bin';
        foreach (['main', 'Zend', 'ext/standard'] as $child) {
            mkdir($source . '/' . $child, 0777, true);
        }
        mkdir($fakeBin, 0777, true);
        $home = getenv('HOME');
        $path = getenv('PATH');
        try {
            $this->createPhpxFixture($phpxV1, 'phpx-2.10');
            $this->createPhpxFixture($phpxV2, 'phpx-2.11');

            putenv('HOME=' . $directory);
            putenv('PATH=' . $fakeBin . PATH_SEPARATOR . ($path === false ? '' : $path));

            foreach (['main/php.h', 'Zend/zend.h', 'ext/standard/fsock.h'] as $header) {
                touch($source . '/' . $header);
            }
            file_put_contents($source . '/main/php_version.h', '#define PHP_VERSION "8.5.14"');
            file_put_contents($source . '/configure', <<<'SH'
#!/bin/sh
set -eu
echo "configure" >> "$HOME/configure.log"
mkdir -p ../install/bin ../install/lib
touch Makefile ../install/lib/libphp.a
printf '%s\n' '#!/bin/sh' 'echo "{\"extensions\":[\"Core\"]}"' > ../install/bin/php
chmod +x ../install/bin/php
SH);
            chmod($source . '/configure', 0755);

            file_put_contents($fakeBin . '/cmake', <<<'SH'
#!/bin/sh
set -eu
if [ "${1:-}" = "--build" ]; then
    build_dir="$2"
    echo "build:$build_dir" >> "$HOME/cmake.log"
    mkdir -p "$build_dir/lib"
    cat "$build_dir/.phpx-root" > "$build_dir/lib/libphpx.a"
    exit 0
fi
build_dir=""
phpx_root=""
while [ "$#" -gt 0 ]; do
    case "$1" in
        -B)
            build_dir="$2"
            shift 2
            ;;
        -DPHPX_ROOT=*)
            phpx_root="${1#-DPHPX_ROOT=}"
            shift
            ;;
        *)
            shift
            ;;
    esac
done
mkdir -p "$build_dir"
printf '%s' "$phpx_root" > "$build_dir/.phpx-root"
echo "configure:$build_dir:$phpx_root" >> "$HOME/cmake.log"
SH);
            chmod($fakeBin . '/cmake', 0755);

            $builderV1 = new SapiPhpBuilder($phpxV1, static function (string $message): void {});
            $runtimeV1 = $builderV1->prepare('8.5', ['embed'], 1);
            self::assertFileExists($runtimeV1->phpxArchive);
            self::assertSame($phpxV1, file_get_contents($runtimeV1->phpxArchive));
            self::assertStringContainsString('/phpx-build-', $runtimeV1->phpxArchive);

            // Second build with the same PHPX sources reuses both PHP and libphpx.a.
            $runtimeV1Again = $builderV1->prepare('8.5', ['embed'], 1);
            self::assertSame($runtimeV1->phpxArchive, $runtimeV1Again->phpxArchive);
            self::assertCount(1, file($directory . '/configure.log', FILE_IGNORE_NEW_LINES));
            self::assertCount(2, file($directory . '/cmake.log', FILE_IGNORE_NEW_LINES));

            // Updating PHPX sources builds a new libphpx.a without reconfiguring PHP.
            $builderV2 = new SapiPhpBuilder($phpxV2, static function (string $message): void {});
            $runtimeV2 = $builderV2->prepare('8.5', ['embed'], 1);
            self::assertSame($runtimeV1->prefix, $runtimeV2->prefix);
            self::assertSame($runtimeV1->buildDirectory, $runtimeV2->buildDirectory);
            self::assertNotSame($runtimeV1->phpxArchive, $runtimeV2->phpxArchive);
            self::assertSame($phpxV2, file_get_contents($runtimeV2->phpxArchive));
            self::assertFileExists($runtimeV1->phpxArchive);
            self::assertCount(1, file($directory . '/configure.log', FILE_IGNORE_NEW_LINES));
            self::assertCount(4, file($directory . '/cmake.log', FILE_IGNORE_NEW_LINES));

            // Switching back to the older PHPX version reuses its side-by-side archive.
            $runtimeV1Resumed = $builderV1->prepare('8.5', ['embed'], 1);
            self::assertSame($runtimeV1->phpxArchive, $runtimeV1Resumed->phpxArchive);
            self::assertCount(4, file($directory . '/cmake.log', FILE_IGNORE_NEW_LINES));
        } finally {
            putenv($home === false ? 'HOME' : 'HOME=' . $home);
            putenv($path === false ? 'PATH' : 'PATH=' . $path);
            $this->removeDirectory($directory);
        }
    }

    public function testThreadCacheIsSeparateAndRechecksTheInstalledCli(): void
    {
        if (!in_array(PHP_OS_FAMILY, ['Linux', 'Darwin'], true)) {
            self::markTestSkipped('Private PHP builds require Linux or macOS');
        }
        $directory = sys_get_temp_dir() . '/typephp-thread-cache-' . bin2hex(random_bytes(6));
        $source = $directory . '/.typephp/src/php-8.5.14';
        foreach (['main', 'Zend', 'ext/standard', 'ext/swoole'] as $child) {
            mkdir($source . '/' . $child, 0777, true);
        }
        $home = getenv('HOME');
        try {
            putenv('HOME=' . $directory);
            $builder = new SapiPhpBuilder(__DIR__, static function (string $message): void {});
            $phpxBuild = (string) (new \ReflectionMethod($builder, 'phpxBuildDirectoryName'))->invoke($builder);
            // Exercise real option derivation and cache selection without downloading or building PHP.
            foreach (['main/php.h', 'Zend/zend.h', 'ext/standard/fsock.h'] as $header) {
                touch($source . '/' . $header);
            }
            file_put_contents($source . '/main/php_version.h', '#define PHP_VERSION "8.5.14"');
            file_put_contents($source . '/ext/swoole/config.m4', 'PHP_ARG_ENABLE(swoole) PHP_ARG_ENABLE(swoole-thread)');
            file_put_contents($source . '/configure', <<<SH
#!/bin/sh
set -eu
mkdir -p ../install/bin ../install/lib ../{$phpxBuild}/lib
touch Makefile ../install/lib/libphp.a ../{$phpxBuild}/lib/libphpx.a
printf '%s\n' '#!/bin/sh' 'cat "\$HOME/probe.json"' > ../install/bin/php
chmod +x ../install/bin/php
SH);
            chmod($source . '/configure', 0755);
            $probe = $this->threadProbe();
            file_put_contents($directory . '/probe.json', json_encode($probe, JSON_THROW_ON_ERROR));
            $ordinary = $builder->prepare('8.5', ['embed'], 1, ['swoole'], zts: true);
            $threaded = $builder->prepare('8.5', ['embed'], 1, zts: true, requiresThreads: true);
            self::assertNotSame($ordinary->prefix, $threaded->prefix);
            foreach ([$ordinary, $threaded] as $runtime) {
                $options = file_get_contents($runtime->buildDirectory . '/.typephp-configure.json');
                self::assertStringContainsString('--enable-zts', $options);
                self::assertSame($runtime === $threaded, str_contains($options, '--enable-swoole-thread'));
            }
            self::assertSame($ordinary->prefix, $builder->prepare('8.5', ['embed'], 1, ['swoole'], zts: true)->prefix);
            self::assertSame($threaded->prefix, $builder->prepare('8.5', ['embed'], 1, zts: true, requiresThreads: true)->prefix);

            // Keep the manifest intact but simulate a CLI without thread support.
            $probe['classes'] = [];
            file_put_contents($directory . '/probe.json', json_encode($probe, JSON_THROW_ON_ERROR));
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('--enable-swoole-thread');
            $builder->prepare('8.5', ['embed'], 1, zts: true, requiresThreads: true);
        } finally {
            putenv($home === false ? 'HOME' : 'HOME=' . $home);
            $this->removeDirectory($directory);
        }
    }

    private function createPhpxFixture(string $directory, string $marker): void
    {
        foreach (['include', 'src/core', 'sapi-static', 'thirdparty/wren-gc/src'] as $child) {
            mkdir($directory . '/' . $child, 0777, true);
        }
        file_put_contents($directory . '/include/phpx.h', "// {$marker}\n");
        file_put_contents($directory . '/src/core/base.cc', "// {$marker}\n");
        file_put_contents($directory . '/sapi-static/CMakeLists.txt', "# {$marker}\n");
        file_put_contents($directory . '/thirdparty/wren-gc/src/wren_gc.c', "// {$marker}\n");
    }

    private function removeDirectory(string $directory): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }

    public function testDetectsPostCompilationBuildStages(): void
    {
        $builder = new SapiPhpBuilder(__DIR__, static function (string $message): void {});
        $method = new \ReflectionMethod($builder, 'detectBuildStage');

        self::assertSame(
            'Linking OPcache',
            $method->invoke($builder, 'libtool --mode=link gcc -shared -o ext/opcache/opcache.la objects.o'),
        );
        self::assertSame(
            'Linking PHP CLI',
            $method->invoke($builder, 'libtool --mode=link gcc objects.o -o sapi/cli/php'),
        );
        self::assertSame(
            'Linking PHP FPM',
            $method->invoke($builder, 'libtool --mode=link gcc objects.o -o sapi/fpm/php-fpm'),
        );
        self::assertSame('Generating phar.php', $method->invoke($builder, 'Generating phar.php'));
        self::assertSame('Generating phar.phar', $method->invoke($builder, 'Generating phar.phar'));
    }
}
