<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhpTest\Build;

use PHPUnit\Framework\TestCase;

/**
 * Default-value helpers all live in extension-<target>.cc. When a parameter
 * default contains `new Foo(...)` and Foo has a promoted constructor declared
 * in another source file, the helper emits a direct call to Foo's C++ ctor.
 * That TU must therefore include Foo's declaration header, just like the
 * per-source TU does.
 *
 * @internal
 * @coversNothing
 */
final class ExtensionDefaultDependencyTest extends TestCase
{
    public function testExtensionIncludesDeclOfPromotedCtorUsedInCrossFileDefault(): void
    {
        if (PHP_OS_FAMILY !== 'Windows' || !$this->hasClExecutable()) {
            self::markTestSkipped('MSVC cl.exe on PATH is required for the --dry toolchain check');
        }

        $root = realpath(sys_get_temp_dir()) . '/typephp-ext-default-' . bin2hex(random_bytes(6));
        mkdir($root, 0777, true);

        try {
            file_put_contents(
                $root . '/metrics.php',
                "<?php\nfinal class ExtDefaultMetrics {\n"
                . "    public function __construct(public float \$a, public float \$b) {}\n}\n",
            );
            file_put_contents(
                $root . '/main.php',
                "<?php\nfunction readExtDefault(ExtDefaultMetrics \$m = new ExtDefaultMetrics(0.875, 0.125)): float {\n"
                . "    return \$m->a + \$m->b;\n}\n"
                . "function main(): void { var_dump(readExtDefault()); }\n",
            );
            file_put_contents(
                $root . '/project.yml',
                "name: ext-default-test\nbuild-dir: build\nsources:\n  - metrics.php\n  - main.php\n",
            );

            $process = proc_open(
                [PHP_BINARY, TYPEPHP_ROOT_PATH . '/bin/tpc.php', 'project.yml', '--dry', '--no-color'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $root,
                null,
                ['suppress_errors' => true],
            );
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);
            self::assertSame(0, $status, $stdout . $stderr);

            $extensionFiles = glob($root . '/build/extension-*.cc');
            self::assertNotEmpty($extensionFiles, 'Dry run did not emit extension-<target>.cc');
            $extension = (string) file_get_contents($extensionFiles[0]);

            $declHeaders = glob($root . '/build/include/*metrics*_decl.h');
            self::assertNotEmpty($declHeaders, 'metrics.php did not produce a declaration header');
            $decl = basename($declHeaders[0]);
            self::assertStringContainsString(
                '#include <' . $decl . '>',
                $extension,
                'extension TU must include the decl header of a promoted ctor named in a cross-file default',
            );
        } finally {
            $this->removeDirectory($root);
        }
    }

    private function hasClExecutable(): bool
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_file($dir . DIRECTORY_SEPARATOR . 'cl.exe')) {
                return true;
            }
        }
        return false;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
