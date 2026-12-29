<?php

namespace TypePhp\Tests\Build;

use PhpParser\PhpVersion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhp\Analysis\Reachability\FileReachabilityAnalyzer;
use TypePhp\Analysis\Reachability\ReachabilityCache;
use TypePhp\Analysis\Reachability\ReachabilityOptions;
use TypePhp\Analysis\Reachability\ReachabilityResult;
use TypePhp\Build\AstCache;
use TypePhp\Build\FileScanner;
use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;
use TypePhp\Syntax\ParserFactory;

final class FileReachabilityTest extends TestCase
{
    private string $directory;
    private string $source;
    private array $argv;
    private mixed $previousTranslator;

    protected function setUp(): void
    {
        $this->argv = $GLOBALS['argv'];
        $this->previousTranslator = $GLOBALS['translator'] ?? null;
        $this->directory = sys_get_temp_dir() . '/typephp_reachability_' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/src/gui', 0777, true);
        $this->source = realpath($this->directory . '/src');
    }

    protected function tearDown(): void
    {
        $GLOBALS['argv'] = $this->argv;
        $GLOBALS['translator'] = $this->previousTranslator;
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    private function source(string $file, string $body): string
    {
        $path = $this->source . '/' . $file;
        file_put_contents($path, '<?php ' . $body);
        return realpath($path);
    }

    private function analyze(array $rules = [], array $embedded = []): ReachabilityResult
    {
        $parser = (new ParserFactory(true))->createForVersion(PhpVersion::fromString('8.4'));
        $cache = new ReachabilityCache(
            new AstCache($parser, $this->directory, '8.4'), $this->directory . '/index', 'test', false,
        );
        $analyzer = new FileReachabilityAnalyzer($cache, new ReachabilityOptions($rules, $this->directory));
        return $analyzer->analyze((new FileScanner($this->source))->scan(), $embedded);
    }

    public function testWholeFileClosureDoesNotFollowReverseInheritanceOrUnusedImports(): void
    {
        $this->source('main.php', 'use GUI\Button as B; use GUI\Chart; function main(): void { new B(); }');
        $this->source('gui/button.php', 'namespace GUI; class Button extends Widget implements Paint { use Click; }');
        $this->source('gui/widget.php', 'namespace GUI; class Widget {}');
        $this->source('gui/paint.php', 'namespace GUI; interface Paint {}');
        $this->source('gui/click.php', 'namespace GUI; trait Click { function unused(Event $event): void { helper(); } }');
        $this->source('gui/event.php', 'namespace GUI; class Event {}');
        $this->source('helper.php', 'function helper() { more(); }');
        $this->source('more.php', 'function more() { helper(); }');
        $this->source('gui/chart.php', 'namespace GUI; class Chart extends Widget { function draw() { new Axis(); } }');
        $this->source('gui/axis.php', 'namespace GUI; class Axis { public Chart $chart; }');
        self::assertSame(
            ['button.php', 'click.php', 'event.php', 'paint.php', 'widget.php', 'helper.php', 'main.php', 'more.php'],
            array_map('basename', $this->analyze()->files),
        );
    }

    public function testNamespacedConstantsAttributesEnumsAndCallbacks(): void
    {
        $this->source('main.php', 'function main() { App\go(); }');
        $this->source('app.php', <<<'PHP'
namespace App;
use GUI\{Icon, Color};
#[Icon(Color::RED)]
function go() {
    echo SIZE;
    call_user_func('notify');
    register_shutdown_function(['GUI\Listener', 'stop']);
    class_exists('GUI\OptionalWidget');
}
PHP);
        $this->source('size.php', 'const SIZE = 1;');
        $this->source('color.php', 'namespace GUI; enum Color { case RED; }');
        $this->source('icon.php', 'namespace GUI; class Icon {}');
        $this->source('notify.php', 'function notify() {}');
        $this->source('listener.php', 'namespace GUI; class Listener {}');
        $this->source('optional.php', 'namespace GUI; class OptionalWidget {}');
        $this->source('other.php', 'const size = 5;');
        $result = $this->analyze();
        self::assertCount(8, $result->files);
        self::assertNotContains('other.php', array_map('basename', $result->files));
    }

    public function testScopeKeepAndEmbeddedRootsPropagateAndOnlyReachableDynamicUsesCount(): void
    {
        $this->source('main.php', 'function main() {}');
        $this->source('app.php', 'function other() { new Button(); }');
        $this->source('gui/button.php', 'class Button {}');
        $this->source('gui/plugin.php', 'class Plugin extends Base {}');
        $this->source('gui/base.php', 'class Base {}');
        $embedded = $this->source('gui/script.php', 'function script() { new Base(); }');
        $this->source('gui/unused.php', 'function unused($class) { new $class(); }');
        $result = $this->analyze(['scope' => ['src/gui'], 'keep' => ['src/gui/plugin.php']], [$embedded]);
        self::assertSame(['app.php', 'base.php', 'button.php', 'plugin.php', 'script.php', 'main.php'],
            array_map('basename', $result->files));
        self::assertCount(7, $this->analyze(['scope' => []])->files);
        self::assertCount(7, $this->analyze([], ['outside.php'])->files);
        $this->expectException(\InvalidArgumentException::class);
        $this->analyze(['keep' => ['src/absent.php']]);
    }

    public function testBareCallableArgumentsAndImportAliasesKeepFunctionProviders(): void
    {
        $this->source('main.php', 'function main() { Demo\paint(); }');
        $this->source('paint.php', <<<'PHP'
namespace Demo;
use function Tools\{helper as render};
function paint() { array_map(local, [1]); array_map(render, [2]); }
PHP);
        $this->source('local.php', 'namespace Demo; function local(int $n) { return $n; }');
        $this->source('tools.php', 'namespace Tools; function helper(int $n) { return $n; }');
        $this->source('unused.php', 'class Other {}');
        self::assertSame(['local.php', 'main.php', 'paint.php', 'tools.php'],
            array_map('basename', $this->analyze()->files));
    }

    public function testStubsAndNativeDeclarationsAreRootsAndExternalSourcesFailClosed(): void
    {
        $this->source('main.php', 'function main() {}');
        $this->source('native.php', '#[Native] class NativeWidget {}');
        $this->source('api.stub.php', 'function callback(Widget $widget): void {}');
        $this->source('widget.php', 'class Widget {}');
        $this->source('unused.php', 'class Other {}');
        self::assertSame(['api.stub.php', 'main.php', 'native.php', 'widget.php'],
            array_map('basename', $this->analyze()->files));
        file_put_contents($this->source . '/bridge.cc', '');
        $fallback = $this->analyze();
        self::assertCount(6, $fallback->files);
        self::assertStringContainsString('native source', $fallback->summary());
    }

    public function testProvenCallbacksKeepTheirDependencies(): void
    {
        $this->source('main.php', <<<'PHP'
use Closure as Handler;
class Runner {
    public function __construct(private Handler $handler) {}
    public function run(): void { ($this->handler)(); }
    public function stop(): void { stopped(); }
    public function register(): void {
        $cb = [$this, 'stop'];
        register_shutdown_function($cb);
        call_user_func([$this, 'stop']);
    }
}
class Hook {
    private Handler $fn;
    public function __construct(Handler $fn) { $this->fn = $fn; }
    public function run(): void { $local = $this->fn; $local(); }
}
function invoke(Handler $cb): void { $cb(); }
function wrap(Handler $cb): Handler { return Handler::fromCallable($cb); }
function arrow() { $cb = fn() => arrow_helper(); return $cb(); }
function main(): void {
    $local = static function () { helper(); };
    $local();
    invoke(wrap(static fn() => helper()));
    (new Hook(static fn() => helper()))->run();
    arrow();
    $runner = new Runner(static fn() => helper());
    $runner->run();
    $runner->register();
}
PHP);
        $this->source('helper.php', 'function helper() {}');
        $this->source('arrow.php', 'function arrow_helper() {}');
        $this->source('stopped.php', 'function stopped() {}');
        $this->source('unused.php', 'function unused() {}');
        self::assertSame(
            ['arrow.php', 'helper.php', 'main.php', 'stopped.php'],
            array_map('basename', $this->analyze()->files),
        );
    }

    public function testSelfStringsKeepProvidersRegardlessOfDeclarationOrder(): void
    {
        $this->source('main.php', <<<'PHP'
class Decoder {
    public static function available(): bool { return function_exists(self::NAME); }
    private const string NAME = 'decode_image';
}
class Feature {
    private const string NAME = 'ENABLED';
    public static function available(): bool { return defined(self::NAME); }
}
function main() { return Decoder::available() && Feature::available(); }
PHP);
        $this->source('decode.php', 'function decode_image() {}');
        $this->source('feature.php', 'const ENABLED = true;');
        $this->source('unused.php', 'const OTHER = true;');
        self::assertSame(['decode.php', 'feature.php', 'main.php'], array_map('basename', $this->analyze()->files));
    }

    public static function uncertainCallbacks(): array
    {
        return [
            'callable string' => ['function run(callable $cb) { $cb(); }'],
            'coalescing assignment' => ['function run($cb) { $cb ??= static fn() => 1; $cb(); }'],
            'array slot' => ['function run($cb) { $table = [$cb]; $table[0](); }'],
            'method result' => ['class Table { function get($name) { return $name; } }
                function run($name) { (new Table())->get($name)(); }'],
            'foreach' => ['function run($cb) { foreach ([$cb] as $f) { $f(); } }'],
            'closure shadow' => ['function run($name) {
                $cb = static fn() => 1;
                (function ($cb) { $cb(); })($name);
            }'],
            'arrow shadow' => ['function run($name) {
                $cb = static fn() => 1;
                (fn($cb) => $cb())($name);
            }'],
            'conditional assignment' => ['function run($cb) { if (!$cb) { $cb = fn() => 1; } $cb(); }'],
            'overwritten parameter' => ['function useIt(Closure $cb, $name) { $cb = $name; $cb(); }
                function run($name) { useIt(fn() => 1, $name); }'],
            'overwritten local' => ['function run($name) { $cb = fn() => 1; $cb(); $cb = $name; $cb(); }'],
            'by-reference parameter' => ['function useIt(Closure &$cb) { $cb(); }
                function run($name) { $cb = fn() => 1; useIt($cb); }'],
            'by reference' => ['function run($name) { $cb = fn() => 1; $alias =& $cb; $alias = $name; $cb(); }'],
            'string property' => ['class Runner { public string $fn; function run() { ($this->fn)(); } }
                function run($name) { $r = new Runner(); $r->fn = $name; $r->run(); }'],
            'fromCallable' => ['function run($name) { Closure::fromCallable($name); }', 'dynamic Closure'],
            'array callback' => ['function run($name) { call_user_func([$name, "handle"]); }', 'dynamic callback'],
        ];
    }

    #[DataProvider('uncertainCallbacks')]
    public function testUnknownCallbackPreservesComputedTarget(string $body, string $reason = 'dynamic function'): void
    {
        $this->source('main.php', 'function main() { run(implode("", ["do", "work"])); }');
        $this->source('run.php', $body);
        $this->source('target.php', 'function dowork() {} class Dowork { static function handle() {} }');
        $result = $this->analyze();
        self::assertContains('target.php', array_map('basename', $result->files));
        self::assertStringContainsString($reason, $result->summary());
    }

    public function testOnlyResolvedGlobalClosureTypeQualifies(): void
    {
        $this->source('main.php', 'function main() { App\run(new App\Closure()); }');
        $this->source('app.php', 'namespace App; class Closure { function __invoke() {} }
            function run(Closure $cb) { $cb(); }');
        self::assertStringContainsString('dynamic function', $this->analyze()->summary());
    }

    public function testLateBoundConstantKeepsOverriddenLookup(): void
    {
        $this->source('main.php', <<<'PHP'
class Base {
    const KEY = 'OTHER';
    static function test() { return defined(static::KEY); }
}
class Child extends Base { const KEY = 'ENABLED'; }
function main() { return Child::test(); }
PHP);
        $this->source('target.php', 'const ENABLED = true;');
        $result = $this->analyze();
        self::assertCount(2, $result->files);
        self::assertStringContainsString('defined', $result->summary());
    }

    public static function uncertainInputs(): array
    {
        return [
            ['function main($name) { new $name(); }', 'dynamic class'],
            ['function main($callback) { $callback(); }', 'dynamic function'],
            ['function main($callback) { call_user_func($callback); }', 'dynamic callback'],
            ['function main() { get_declared_classes(); }', 'get_declared_classes'],
            ['function main($name) { new ReflectionClass($name); }', 'dynamic reflection'],
            ['function main($name) { Closure::fromCallable($name); }', 'dynamic Closure'],
            ['function main() {} echo "stray";', 'top-level statement'],
            ['function main() { include "module.php"; }', 'runtime PHP code'],
            ['namespace Local; function main() {}', 'no global main'],
            ['function main() {} class UNUSED {}', 'duplicate class:unused'],
            ['function main( {', 'main.php'],
        ];
    }

    #[DataProvider('uncertainInputs')]
    public function testFallbackPreservesAllInputs(string $body, string $reason): void
    {
        $this->source('main.php', $body);
        $this->source('unused.php', 'class Unused {}');
        $result = $this->analyze();
        self::assertCount(2, $result->files);
        self::assertStringContainsString($reason, $result->summary());
    }

    public function testCachedReferencesAreReboundWhenDeclarationsMove(): void
    {
        $this->source('main.php', 'function main() { new Button(); }');
        $this->source('a.php', 'class Button {}');
        $this->source('b.php', 'class Table {}');
        self::assertSame(['a.php', 'main.php'], array_map('basename', $this->analyze()->files));
        $this->source('a.php', 'class Table {}');
        $this->source('b.php', 'class Button {}');
        self::assertSame(['b.php', 'main.php'], array_map('basename', $this->analyze()->files));
        foreach (glob($this->directory . '/index/*.json') as $file) {
            file_put_contents($file, 'broken');
        }
        $result = $this->analyze();
        self::assertSame(['b.php', 'main.php'], array_map('basename', $result->files));
        $this->expectException(\RuntimeException::class);
        $result->verify(['main.php' => ['class:table']]);
    }

    /** Run the real CLI parser and PHP pipeline without a native SDK build or toolchain probe. */
    private function project(array $flags, string $rules): CompilerTest
    {
        $path = $this->directory . '/project.yml';
        file_put_contents($path, "name: reachability\nsources: [src]\ntree-shaking:\n" . $rules);
        $GLOBALS['argv'] = ['tpc', $path, '--job', '1', '--build-dir', $this->directory . '/build', ...$flags];
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $GLOBALS['translator'] = $compiler;
        $files = $compiler->getFiles($path);
        $selected = (new \ReflectionMethod($compiler, 'prepareProjectSources'))->invoke($compiler, $files);
        $compiler->convert($selected);
        return $compiler;
    }

    public function testSwitchingModesKeepsRegistrationsAndCachesSeparate(): void
    {
        $this->source('main.php', 'function main(): void { new Button(); }');
        $this->source('gui/button.php', 'class Button {}');
        $this->source('gui/chart.php', 'class Chart {}');
        $full = $this->project([], '  enabled: true');
        $fullDir = $full->getBuildDir();
        $fullExtension = file_get_contents($fullDir . '/extension-reachability.cc');
        self::assertStringContainsString('Chart', $fullExtension);
        self::assertDirectoryDoesNotExist($fullDir . '/.typephp-tree-shaking');

        $flags = ['--tree-shaking', '--dry'];
        $rules = '  report: true';
        $reduced = $this->project($flags, $rules);
        $dir = $reduced->getBuildDir();
        self::assertNotSame($fullDir, $dir);
        $report = json_decode(file_get_contents($dir . '/reports/reachability.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['chart.php'], array_map('basename', $report['pruned']));
        self::assertSame('class:button', $report['retained'][realpath($this->source . '/gui/button.php')]['symbol']);
        $extension = $dir . '/extension-reachability.cc';
        self::assertStringNotContainsString('Chart', file_get_contents($extension));
        self::assertStringContainsString('Button', file_get_contents($extension));
        $this->source('gui/chart.php', 'class Chart { public int $value = 42; }');
        $warm = $this->project($flags, $rules);
        self::assertFalse((new \ReflectionMethod($warm, 'shouldRegeneratePhpFile'))->invoke($warm, $this->source . '/main.php'));
        $this->project($flags, "  keep: [src/gui/chart.php]");
        self::assertStringContainsString('Chart', file_get_contents($extension));
        $this->project($flags, $rules);
        self::assertStringNotContainsString('Chart', file_get_contents($extension));
        self::assertSame($fullExtension, file_get_contents($fullDir . '/extension-reachability.cc'));
        $this->project(['--', '--tree-shaking'], '  report: invalid');
        self::assertStringContainsString('Chart', file_get_contents($fullDir . '/extension-reachability.cc'));
    }

    public function testUnsupportedModeIsRejectedOnlyWhenEnabled(): void
    {
        $this->source('main.php', 'function main() {}');
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('--tree-shaking requires bin mode');
        $this->project(['--tree-shaking', '--mode', 'ext'], '  report: true');
    }

    public function testSharedTargetOnlyReusesTheLastLinkCommand(): void
    {
        $this->source('main.php', 'function main(): void {}');
        $this->source('unused.php', 'class Unused {}');
        $full = $this->project([], '  report: false');
        $reduced = $this->project(['--tree-shaking'], '  report: false');
        $target = $this->directory . '/application';
        $fullObjects = [$full->getBuildDir() . '/main.o'];
        $reducedObjects = [$reduced->getBuildDir() . '/main.o'];
        foreach ([$fullObjects[0], $reducedObjects[0], $target] as $file) {
            file_put_contents($file, 'artifact');
        }
        $write = new \ReflectionMethod($full, 'writeLinkCache');
        $hit = new \ReflectionMethod($full, 'hasLinkCache');
        $write->invoke($full, $fullObjects, $target);
        self::assertFalse($hit->invoke($reduced, $reducedObjects, $target));
        $write->invoke($reduced, $reducedObjects, $target);
        self::assertTrue($hit->invoke($reduced, $reducedObjects, $target));
        self::assertFalse($hit->invoke($full, $fullObjects, $target));
        $write->invoke($full, $fullObjects, $target);
        self::assertFalse($hit->invoke($reduced, $reducedObjects, $target));
    }

    public function testRecursiveScanDoesNotImportGeneratedFilesOrHideUnmarkedDirectories(): void
    {
        $this->source('main.php', 'function main(): void {}');
        $this->project(['--tree-shaking'], '  report: false');
        mkdir($this->source . '/.typephp-tree-shaking');
        $this->source('.typephp-tree-shaking/user.php', 'function user() {}');
        $files = (new FileScanner($this->directory))->scan();
        self::assertSame(['user.php', 'main.php'], array_map('basename', $files));
    }
}
