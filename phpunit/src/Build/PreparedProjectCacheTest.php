<?php

namespace TypePhp\Tests\Build;

use PHPUnit\Framework\TestCase;
use TypePhp\Build\PhpBuilderConfiguration;
use TypePhp\CompilerBase;
use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;

final class PreparedProjectCacheTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/typephp_prepared_' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory . '/source.php', <<<'PHP'
<?php
namespace Prepared;
trait Helper { public function value(): int { return 42; } }
class ParentClass { public const ITEMS = ['ready']; }
class Child extends ParentClass { use Helper; public array $items = ['ready']; }
PHP);
    }

    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    private function compiler(): CompilerTest
    {
        global $translator;
        $compiler = CompilerTest::create(dirname(__DIR__, 3));
        $compiler->setTargetName('prepared');
        $compiler->setBuildMode(CompilerBase::BUILD_MODE_EXT);
        $this->invoke($compiler, 'setBuildDir', $this->directory . '/build');
        $translator = $compiler;
        return $compiler;
    }

    private function invoke(CompilerTest $compiler, string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($compiler, $method))->invoke($compiler, ...$arguments);
    }

    public function testPreparedSymbolsTraitsAndDefaultsRoundTrip(): void
    {
        $file = $this->directory . '/source.php';
        $first = $this->compiler();
        $key = $this->invoke($first, 'preparedProjectKey', [$file]);
        $first->prepareFile($file);
        $this->invoke($first, 'composeTraitDeclarations', [$file]);
        $this->invoke($first, 'discoverNativeGlobalObjects', [$file]);
        $this->invoke($first, 'storePreparedProject', $key);
        $first->convert([$file]);
        $extension = file_get_contents($this->directory . '/build/extension-prepared.cc');
        $second = $this->compiler();
        self::assertTrue($this->invoke($second, 'restorePreparedProject', $key));
        self::assertTrue($this->invoke($second, 'hasClass', 'Prepared\\Child'));
        $second->convert([$file]);
        self::assertSame($extension, file_get_contents($this->directory . '/build/extension-prepared.cc'));
        self::assertFalse($this->invoke($second, 'restorePreparedProject', $key));
    }

    public function testThreadRequirementPrecedesPrivateRuntimeSelectionEvenOnCacheHits(): void
    {
        $file = $this->directory . '/source.php';
        foreach (['std::thread(static fn() => 42);', 'new \\Std\\Thread\\Queue();'] as $body) {
            file_put_contents($file, '<?php function main(): void { ' . $body . ' }');
            foreach ([false, true] as $cached) {
                $compiler = $this->compiler();
                $compiler->setBuildMode(CompilerBase::BUILD_MODE_BIN);
                $this->invoke($compiler, 'configurePhpBuilder', new PhpBuilderConfiguration(false, ['swoole']));
                if ($cached) {
                    $key = $this->invoke($compiler, 'preparedProjectKey', [$file]);
                    $snapshot = $this->invoke($compiler, 'preparedProjectCacheFile');
                    self::assertStringStartsWith($key . "\n", file_get_contents($snapshot));
                }
                try {
                    $this->invoke($compiler, 'prepareProjectSources', [$file]);
                    self::fail('Thread program accepted an NTS private runtime');
                } catch (TestError $e) {
                    self::assertStringContainsString('php-builder.zts: on', $e->getMessage());
                    self::assertContains('swoole', $compiler->getExtensionDependencies());
                }
            }
        }
    }

    public function testSourceChangesInvalidateEvenWithTheSameMtime(): void
    {
        $file = $this->directory . '/source.php';
        $compiler = $this->compiler();
        $key = $this->invoke($compiler, 'preparedProjectKey', [$file]);
        $mtime = filemtime($file);
        file_put_contents($file, str_replace('42', '43', file_get_contents($file)));
        touch($file, $mtime);
        self::assertNotSame($key, $this->invoke($compiler, 'preparedProjectKey', [$file]));
    }

    public function testSnapshotPrunesComposedBodiesButRetainsTemplatesDefaultsAndLiveBodies(): void
    {
        $file = $this->directory . '/source.php';
        file_put_contents($file, <<<'PHP'
<?php
namespace Prepared;
trait Inner { public function value(int $number = 42): int { return $number; } }
trait Helper { use Inner; }
class Child { use Helper { value as aliasValue; } public function own(int $number = 7): int { return $number + 1; } }
PHP);
        $first = $this->compiler();
        $key = $this->invoke($first, 'preparedProjectKey', [$file]);
        $first->prepareFile($file);
        $first->composeTraitDeclarations([$file]);
        $class = $this->invoke($first, 'getClass', 'Prepared\\Child');
        $body = $class->getMethod('value')->node->stmts;
        $ownBody = $class->getMethod('own')->node->stmts;
        self::assertNotEmpty($body);
        $this->invoke($first, 'storePreparedProject', $key);
        // Snapshot serialization must restore shared objects in the live graph.
        self::assertSame($body, $class->getMethod('value')->node->stmts);
        self::assertSame($ownBody, $class->getMethod('own')->node->stmts);
        $first->convert([$file]);
        $cpp = $this->invoke($first, 'getCppFile', $file);
        $code = file_get_contents($cpp);
        $header = file_get_contents($first->getArgInfoHeaderFile($file));

        $second = $this->compiler();
        self::assertTrue($this->invoke($second, 'restorePreparedProject', $key));
        $restored = $this->invoke($second, 'getClass', 'Prepared\\Child');
        foreach (['value', 'aliasValue', 'own'] as $method) {
            self::assertSame([], $restored->getMethod($method)->node->stmts);
            self::assertSame($class->getMethod($method)->node->getStartLine(), $restored->getMethod($method)->node->getStartLine());
        }
        $trait = $this->invoke($second, 'getClass', 'Prepared\\Inner');
        self::assertNotEmpty($trait->getMethod('value')->node->stmts);
        self::assertNotEmpty($trait->trait->getMethods()[0]->stmts);
        // The second compiler must regenerate this missing output using the
        // cached nested Trait template, including its alias/default argument.
        unlink($cpp);
        $second->convert([$file]);
        self::assertSame($code, file_get_contents($cpp));
        self::assertSame($header, file_get_contents($second->getArgInfoHeaderFile($file)));
    }

    public function testSnapshotRetainsNativeBodiesForReceiverAnalysis(): void
    {
        $file = $this->directory . '/source.php';
        copy(TYPEPHP_ROOT_PATH . '/phpunit/code/native-stack-promotion.php', $file);
        file_put_contents($file, <<<'PHP'

#[Native]
class PreparedEscapingNative
{
    public function __construct() { acceptPreparedNative($this); }
    public function value(): int { return 17; }
}
function acceptPreparedNative(PreparedEscapingNative $value): void {}
function constructPreparedEscaper(): int
{
    $object = new PreparedEscapingNative();
    return $object->value();
}
PHP, FILE_APPEND);
        $first = $this->compiler();
        $key = $this->invoke($first, 'preparedProjectKey', [$file]);
        $first->prepareFile($file);
        $first->composeTraitDeclarations([$file]);
        $this->invoke($first, 'storePreparedProject', $key);
        $first->convert([$file]);
        $cpp = $this->invoke($first, 'getCppFile', $file);
        $cold = file_get_contents($cpp);
        self::assertStringContainsString('php::NativeStackSlot<', $cold);
        self::assertSame(1, preg_match('/php_constructpreparedescaper\(\) \{(?<body>.*?)\n\}/s', $cold, $escaping));
        self::assertStringContainsString('php::nativeConstructObject<', $escaping['body']);
        self::assertStringNotContainsString('php::NativeStackSlot<', $escaping['body']);

        $second = $this->compiler();
        self::assertTrue($this->invoke($second, 'restorePreparedProject', $key));
        $native = $this->invoke($second, 'getClass', 'NativeStackPromotionFixture');
        self::assertNotEmpty($native->getMethod('__construct')->node->stmts);
        self::assertNotEmpty($native->getMethod('read')->node->stmts);
        unlink($cpp);
        $second->convert([$file]);
        self::assertSame($cold, file_get_contents($cpp));
    }

    public function testSnapshotWriteFailureRestoresTheLiveMethodBodies(): void
    {
        $file = $this->directory . '/source.php';
        $compiler = $this->compiler();
        $key = $this->invoke($compiler, 'preparedProjectKey', [$file]);
        $compiler->prepareFile($file);
        $compiler->composeTraitDeclarations([$file]);
        $class = $this->invoke($compiler, 'getClass', 'Prepared\\Child');
        $body = $class->getMethod('value')->node->stmts;
        // Prevent creation of the snapshot directory without affecting AST or
        // generated-output storage. A failed optional cache must not strip the
        // active compiler's shared nodes or stop subsequent conversion.
        file_put_contents($this->directory . '/build/cache/prepared', 'blocked');
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        }, E_WARNING);
        try {
            $this->invoke($compiler, 'storePreparedProject', $key);
        } finally {
            restore_error_handler();
        }
        self::assertSame($body, $class->getMethod('value')->node->stmts);
        self::assertNotEmpty($body);
        $compiler->convert([$file]);
        self::assertFileExists($this->invoke($compiler, 'getCppFile', $file));
    }

    public function testDependencyRecordsRoundTripWithoutSerializingTheMembershipIndex(): void
    {
        $file = $this->directory . '/source.php';
        $first = $this->compiler();
        $key = $this->invoke($first, 'preparedProjectKey', [$file]);
        $first->prepareFile($file);
        $this->invoke($first, 'recordSymbolUse', $file, 'constant:Additional');
        $before = $this->invoke($first, 'getFileSymbolUses', $file);
        $this->invoke($first, 'storePreparedProject', $key);
        $cache = file_get_contents($this->invoke($first, 'preparedProjectCacheFile'));
        $state = unserialize(substr($cache, strlen($key) + 1));
        self::assertSame($before, $state['symbolCallInFile'][$file]);
        self::assertArrayHasKey('symbolDeclInFile', $state);
        self::assertArrayHasKey('globalVarDeclInFile', $state);
        self::assertArrayNotHasKey('symbolUseIndex', $state);
        $second = $this->compiler();
        self::assertTrue($this->invoke($second, 'restorePreparedProject', $key));
        $this->invoke($second, 'recordSymbolUse', $file, 'constant:Additional');
        self::assertSame($before, $this->invoke($second, 'getFileSymbolUses', $file));
        $this->invoke($second, 'recordSymbolUse', $file, 'constant:Later');
        self::assertSame([...$before, 'constant:Later'], $this->invoke($second, 'getFileSymbolUses', $file));
        self::assertSame($file, $this->invoke($second, 'getSymbolDeclarationFile', 'class:prepared\\child'));
    }

    public function testCorruptSnapshotFallsBackWithoutInstallingSymbols(): void
    {
        $compiler = $this->compiler();
        $file = $this->invoke($compiler, 'preparedProjectCacheFile');
        mkdir(dirname($file), 0777, true);
        $key = str_repeat('a', 64);
        file_put_contents($file, $key . "\ncorrupt");
        self::assertFalse($this->invoke($compiler, 'restorePreparedProject', $key));
        self::assertFalse($this->invoke($compiler, 'hasClass', 'Prepared\\Child'));
    }

    public function testCacheRestoreKeepsCurrentProcessResourceConstants(): void
    {
        $file = $this->directory . '/source.php';
        $property = new \ReflectionProperty(CompilerBase::class, 'internalConstants');
        $firstStream = fopen('php://memory', 'w+');
        $currentStream = fopen('php://memory', 'w+');
        try {
            $first = $this->compiler();
            $property->setValue($first, $property->getValue($first) + ['CACHE_STREAM' => $firstStream]);
            $key = $this->invoke($first, 'preparedProjectKey', [$file]);
            $first->prepareFile($file);
            $this->invoke($first, 'storePreparedProject', $key);

            $second = $this->compiler();
            $property->setValue($second, $property->getValue($second) + ['CACHE_STREAM' => $currentStream]);
            self::assertTrue($this->invoke($second, 'restorePreparedProject', $key));
            $restored = $property->getValue($second);
            self::assertSame($currentStream, $restored['CACHE_STREAM']);
            foreach (['STDIN', 'STDOUT', 'STDERR'] as $name) {
                self::assertIsResource($restored[$name]);
                self::assertSame(constant($name), $restored[$name]);
                self::assertFalse($this->invoke($second, 'isInternalScalarConstant', $name));
            }
        } finally {
            fclose($firstStream);
            fclose($currentStream);
        }
    }

    public function testResourceCacheKeysIgnoreHandleIdentityButKeepConstantType(): void
    {
        $compiler = $this->compiler();
        $property = new \ReflectionProperty(CompilerBase::class, 'internalConstants');
        $constants = $property->getValue($compiler);
        $first = fopen('php://memory', 'w+');
        $second = fopen('php://memory', 'w+');
        try {
            $property->setValue($compiler, $constants + ['CACHE_STREAM' => $first]);
            $streamKey = $this->invoke($compiler, 'preparedProjectKey', [$this->directory . '/source.php']);
            $property->setValue($compiler, $constants + ['CACHE_STREAM' => $second]);
            self::assertSame($streamKey, $this->invoke($compiler, 'preparedProjectKey', [$this->directory . '/source.php']));
            $property->setValue($compiler, $constants + ['CACHE_STREAM' => 0]);
            self::assertNotSame($streamKey, $this->invoke($compiler, 'preparedProjectKey', [$this->directory . '/source.php']));
        } finally {
            fclose($first);
            fclose($second);
        }
    }
}
