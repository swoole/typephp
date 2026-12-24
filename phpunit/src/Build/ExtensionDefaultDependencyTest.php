<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Tests\Build;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use TypePhp\CompilerTest;

/**
 * Default-value helpers all live in extension-<target>.cc. Their bodies may
 * reference symbols declared in other source files (promoted constructors,
 * global constants, inherited array class constants). The extension TU must
 * include exactly the declaration headers of the symbols the helpers emit,
 * and must not pull in headers only used by ordinary function bodies.
 *
 * @internal
 * @coversNothing
 */
final class ExtensionDefaultDependencyTest extends TestCase
{
    private string $directory;
    private string $buildDirectory;

    protected function setUp(): void
    {
        $this->directory = dirname(rtrim(TYPEPHP_ROOT_PATH, '/')) . '/tmp/typephp_ext_default_' . bin2hex(random_bytes(8));
        $this->buildDirectory = $this->directory . '/build';
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->directory);
    }

    public function testExtensionIncludesDeclOfPromotedCtorUsedInCrossFileDefault(): void
    {
        $metrics = $this->writeSource('metrics.php', <<<'PHP'
<?php
final class ExtDefaultMetrics
{
    public function __construct(public float $a, public float $b) {}
}
PHP);
        $main = $this->writeSource('main.php', <<<'PHP'
<?php
function readExtDefault(ExtDefaultMetrics $m = new ExtDefaultMetrics(0.875, 0.125)): float
{
    return $m->a + $m->b;
}
function main(): void { var_dump(readExtDefault()); }
PHP);

        $compiler = $this->convertProject([$metrics, $main]);
        $extension = $this->extensionCode();
        $metricsHeader = basename($compiler->getDeclarationHeaderFile($metrics));
        self::assertStringContainsString('php_readextdefault_arg_0_default_value', $extension);
        self::assertStringContainsString('php_extdefaultmetrics____construct', $extension);
        self::assertStringContainsString(
            '#include <' . $metricsHeader . '>',
            $extension,
            'extension TU must include the decl header of a promoted ctor named in a cross-file default',
        );
    }

    public function testExtensionIncludesDeclOfGlobalConstantUsedInCrossFileDefault(): void
    {
        $metrics = $this->writeSource('metrics.php', <<<'PHP'
<?php
const RATIO = 0.875;
PHP);
        $main = $this->writeSource('main.php', <<<'PHP'
<?php
function readRatio(float $x = RATIO): float { return $x; }
function main(): void { var_dump(readRatio()); }
PHP);

        $compiler = $this->convertProject([$metrics, $main]);
        $extension = $this->extensionCode();
        $metricsHeader = basename($compiler->getDeclarationHeaderFile($metrics));
        self::assertStringContainsString('_const_var_RATIO', $extension);
        self::assertStringContainsString(
            '#include <' . $metricsHeader . '>',
            $extension,
            'extension TU must include the decl header of a global constant named in a cross-file default',
        );
    }

    public function testExtensionIncludesDeclOfInheritedArrayConstantUsedInDefault(): void
    {
        $parent = $this->writeSource('parent.php', <<<'PHP'
<?php
class ParentDefaults { public const VALUES = [1, 2, 3]; }
PHP);
        $child = $this->writeSource('child.php', <<<'PHP'
<?php
class ChildDefaults extends ParentDefaults {}
PHP);
        $main = $this->writeSource('main.php', <<<'PHP'
<?php
function values(array $v = ChildDefaults::VALUES): array { return $v; }
function main(): void { var_dump(values()); }
PHP);

        $compiler = $this->convertProject([$parent, $child, $main]);
        $extension = $this->extensionCode();
        $parentHeader = basename($compiler->getDeclarationHeaderFile($parent));
        self::assertStringContainsString('class_const__parentdefaults__VALUES', $extension);
        self::assertStringContainsString(
            '#include <' . $parentHeader . '>',
            $extension,
            'extension TU must include the declaring class header for an inherited array constant',
        );
    }

    public function testExtensionSkipsHeadersOnlyUsedByOrdinaryFunctionBodies(): void
    {
        $provider = $this->writeSource('provider.php', <<<'PHP'
<?php
function provider_helper(): int { return 1; }
PHP);
        $main = $this->writeSource('main.php', <<<'PHP'
<?php
function withDefault(int $x = 1): int { return $x; }
function body(): int { return provider_helper(); }
function main(): void { var_dump(withDefault(), body()); }
PHP);

        $compiler = $this->convertProject([$provider, $main]);
        $extension = $this->extensionCode();
        self::assertStringContainsString("\nphp::Int php_withdefault_arg_0_default_value() {", $extension);
        $providerHeader = basename($compiler->getDeclarationHeaderFile($provider));
        $mainHeader = basename($compiler->getDeclarationHeaderFile($main));
        self::assertStringNotContainsString(
            '#include <' . $providerHeader . '>',
            $extension,
            'a declaration header used only by an ordinary function body must not enter the extension TU',
        );
        self::assertStringNotContainsString(
            '#include <' . $mainHeader . '>',
            $extension,
            'a scalar default without symbol references needs no declaration header',
        );
    }

    public function testLibraryExportsDefaultHelpersWithoutIncludingTheFunctionHeader(): void
    {
        $library = $this->writeSource('library.php', <<<'PHP'
<?php
function scale(int $x, int $factor = 2): int { return $x * $factor; }
function collect(int ...$values): array { return $values; }
#[NoExport]
function internalScale(int $factor = 3): int { return $factor; }
PHP);

        $compiler = $this->convertProject([$library], CompilerTest::BUILD_MODE_LIB);
        $extension = $this->extensionCode();
        $header = basename($compiler->getDeclarationHeaderFile($library));
        self::assertStringNotContainsString('#include <' . $header . '>', $extension);
        self::assertStringContainsString('TYPEPHP_SYMBOL_EXPORT php::Int php_scale_arg_1_default_value() {', $extension);
        self::assertStringContainsString('TYPEPHP_SYMBOL_EXPORT php::Array php_collect_arg_0_default_value() {', $extension);
        self::assertStringContainsString("\nphp::Int php_internalscale_arg_0_default_value() {", $extension);
    }

    public function testExtensionIncludesConstantHeaderForInlinedClassConstantDefault(): void
    {
        $main = $this->writeSource('main.php', <<<'PHP'
<?php
const RATIO = 0.875;
final class Ratios
{
    public const DEFAULT_RATE = RATIO;
}
function readRatio(float $val = Ratios::DEFAULT_RATE): float { return $val; }
function main(): void { var_dump(readRatio()); }
PHP);

        $compiler = $this->convertProject([$main]);
        $extension = $this->extensionCode();
        $mainHeader = basename($compiler->getDeclarationHeaderFile($main));
        self::assertStringContainsString('php_readratio_arg_0_default_value', $extension);
        self::assertStringContainsString('_const_var_RATIO', $extension);
        self::assertStringContainsString(
            '#include <' . $mainHeader . '>',
            $extension,
            'inlining a class constant must propagate the dependency of its initializer',
        );
    }

    public function testExtensionIncludesConstantHeaderForInlinedInterfaceConstantDefault(): void
    {
        $main = $this->writeSource('main.php', <<<'PHP'
<?php
const RATIO = 0.875;
interface Ratios
{
    public const DEFAULT_RATE = RATIO;
}
function readRatio(float $val = Ratios::DEFAULT_RATE): float { return $val; }
function main(): void { var_dump(readRatio()); }
PHP);

        $compiler = $this->convertProject([$main]);
        $extension = $this->extensionCode();
        $mainHeader = basename($compiler->getDeclarationHeaderFile($main));
        self::assertStringContainsString('_const_var_RATIO', $extension);
        self::assertStringContainsString(
            '#include <' . $mainHeader . '>',
            $extension,
            'inlining an interface constant must propagate the dependency of its initializer',
        );
    }

    public function testExtensionIncludesConstantHeaderForInlinedConstantInsideArrayDefault(): void
    {
        $main = $this->writeSource('main.php', <<<'PHP'
<?php
const RATIO = 0.875;
final class Ratios
{
    public const DEFAULT_RATE = RATIO;
}
function readRatios(array $val = [Ratios::DEFAULT_RATE]): array { return $val; }
function main(): void { var_dump(readRatios()); }
PHP);

        $compiler = $this->convertProject([$main]);
        $extension = $this->extensionCode();
        $mainHeader = basename($compiler->getDeclarationHeaderFile($main));
        self::assertStringContainsString('_const_var_RATIO', $extension);
        self::assertStringContainsString(
            '#include <' . $mainHeader . '>',
            $extension,
            'array defaults must propagate dependencies of inlined constants inside elements',
        );
    }

    public function testExtensionIncludesDeclaringFileHeaderForInlinedConstantFromAnotherFile(): void
    {
        $rates = $this->writeSource('rates.php', <<<'PHP'
<?php
const RATIO = 0.875;
final class Ratios
{
    public const DEFAULT_RATE = RATIO;
}
PHP);
        $main = $this->writeSource('main.php', <<<'PHP'
<?php
function readRatio(float $val = Ratios::DEFAULT_RATE): float { return $val; }
function main(): void { var_dump(readRatio()); }
PHP);

        $compiler = $this->convertProject([$rates, $main]);
        $extension = $this->extensionCode();
        $ratesHeader = basename($compiler->getDeclarationHeaderFile($rates));
        self::assertStringContainsString('_const_var_RATIO', $extension);
        self::assertStringContainsString(
            '#include <' . $ratesHeader . '>',
            $extension,
            'the header declaring the inlined constant storage must be included, not the caller file header',
        );
    }

    private function writeSource(string $name, string $contents): string
    {
        $file = $this->directory . '/' . $name;
        file_put_contents($file, $contents);
        return $file;
    }

    private function convertProject(array $files, string $mode = CompilerTest::BUILD_MODE_BIN): CompilerTest
    {
        global $translator;

        $compiler = CompilerTest::create($this->directory);
        // Exercise the same on-disk stable-ID registry used by real builds.
        $reflection = new ReflectionClass($compiler);
        $reflection->getProperty('forTest')->setValue($compiler, false);
        $compiler->setBuildMode($mode);
        $compiler->setTargetName($this->directory . '/extdefault');
        $this->invoke($compiler, 'setBuildDir', $this->buildDirectory);
        $translator = $compiler;
        $compiler->addFiles([$this->directory]);
        foreach ($files as $file) {
            $compiler->prepareFile($file);
        }
        $files = $compiler->getSortedFiles($files);
        $this->invoke($compiler, 'initializeIncrementalCompilation', $files);
        $compiler->convert($files);
        return $compiler;
    }

    private function extensionCode(): string
    {
        $extension = $this->buildDirectory . '/extension-extdefault.cc';
        self::assertFileExists($extension);
        return (string) file_get_contents($extension);
    }

    private function invoke(CompilerTest $compiler, string $method, mixed ...$arguments): mixed
    {
        $reflection = new ReflectionClass($compiler);
        return $reflection->getMethod($method)->invoke($compiler, ...$arguments);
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
