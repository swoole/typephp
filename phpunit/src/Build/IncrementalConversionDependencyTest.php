<?php

namespace TypePhp\Tests\Build;

use PHPUnit\Framework\TestCase;
use TypePhp\CompilerBase;
use TypePhp\CompilerTest;

final class IncrementalConversionDependencyTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/typephp_conversion_deps_' . bin2hex(random_bytes(8));
        mkdir($this->directory);
        file_put_contents($this->directory . '/base.php', '<?php class RootAnswer { public function value(): int { return 11; } }');
        file_put_contents($this->directory . '/factory.php', <<<'PHP'
<?php
class ChildAnswer extends RootAnswer {}
class AnswerFactory { public static function make(): ChildAnswer { return new ChildAnswer(); } }
PHP);
        file_put_contents($this->directory . '/consumer.php', <<<'PHP'
<?php
function computeAnswer(): int { $answer = AnswerFactory::make(); return $answer->value(); }
PHP);
        file_put_contents($this->directory . '/independent.php', '<?php function independentAnswer(): int { return 7; }');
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

    public function testBodyDependenciesSurviveRepeatedPreparedCacheHits(): void
    {
        $first = $this->convertProject();
        $consumer = $this->directory . '/consumer.php';
        $before = $this->metadata($consumer);
        self::assertContains(realpath($this->directory . '/base.php'), $before['dependencies']);
        self::assertNotEmpty($before['conversionSymbolsUsed']);
        $cpp = $this->invoke($first, 'getCppFile', $consumer);
        $code = file_get_contents($cpp);
        for ($round = 0; $round < 3; ++$round) {
            $warm = $this->convertProject();
            foreach (glob($this->directory . '/*.php') as $file) {
                self::assertFalse($this->invoke($warm, 'shouldRegeneratePhpFile', $file), $file);
            }
            self::assertSame($before['dependencies'], $this->metadata($consumer)['dependencies']);
            self::assertSame($before['conversionSymbolsUsed'], $this->metadata($consumer)['conversionSymbolsUsed']);
            self::assertSame($code, file_get_contents($cpp));
        }
    }

    public function testCommentOnlyChangeDoesNotInvalidateFileOrConsumers(): void
    {
        $this->convertProject();
        $base = $this->directory . '/base.php';
        file_put_contents(
            $base,
            '<?php // documentation only' . PHP_EOL
                . 'class RootAnswer { public function value(): int { return 11; } }',
        );
        $changed = $this->convertProject();
        foreach (['base.php', 'consumer.php', 'independent.php'] as $name) {
            self::assertFalse(
                $this->invoke($changed, 'shouldRegeneratePhpFile', $this->directory . '/' . $name),
                $name,
            );
        }
    }

    public function testWhitespaceOnlyChangeDoesNotInvalidateFileOrConsumers(): void
    {
        $this->convertProject();
        $base = $this->directory . '/base.php';
        file_put_contents($base, str_replace('{', ' { ', file_get_contents($base)));
        $changed = $this->convertProject();
        self::assertFalse($this->invoke($changed, 'shouldRegeneratePhpFile', $base));
        self::assertFalse(
            $this->invoke($changed, 'shouldRegeneratePhpFile', $this->directory . '/consumer.php'),
        );
    }

    public function testLineShiftInvalidatesSourceUsingLineMagicConstant(): void
    {
        $file = $this->directory . '/independent.php';
        file_put_contents($file, "<?php\nfunction independentAnswer(): int { return __LINE__; }\n");
        $this->convertProject();

        $contents = (string) file_get_contents($file);
        file_put_contents($file, "<?php\n// shifted\n" . substr($contents, 5));
        $changed = $this->convertProject();
        self::assertTrue($this->invoke($changed, 'shouldRegeneratePhpFile', $file));
    }

    public function testLineShiftInvalidatesDebugBuildsEvenWithoutLineMagicConstant(): void
    {
        $base = $this->directory . '/base.php';
        $this->convertProject(true);

        $contents = (string) file_get_contents($base);
        file_put_contents($base, "<?php\n// shifted\n" . substr($contents, 5));
        $changed = $this->convertProject(true);
        self::assertTrue($this->invoke($changed, 'shouldRegeneratePhpFile', $base));
    }

    public function testChangedBodyDependencyInvalidatesItsConsumersEvenWithTheSameMtime(): void
    {
        $this->convertProject();
        $base = $this->directory . '/base.php';
        $mtime = filemtime($base);
        file_put_contents($base, str_replace('11', '12', file_get_contents($base)));
        touch($base, $mtime);
        $changed = $this->convertProject();
        self::assertTrue($this->invoke($changed, 'shouldRegeneratePhpFile', $this->directory . '/consumer.php'));
        self::assertFalse($this->invoke($changed, 'shouldRegeneratePhpFile', $this->directory . '/independent.php'));
    }

    public function testDirtyCallerDropsThePreviousResolvedMethodDependency(): void
    {
        $this->convertProject();
        $consumer = $this->directory . '/consumer.php';
        $base = realpath($this->directory . '/base.php');
        self::assertContains($base, $this->metadata($consumer)['dependencies']);
        // The unchanged caller now resolves value() to ChildAnswer rather
        // than RootAnswer. Its old body edge is useful for invalidation, but
        // must be discarded before resolving that dirty caller again.
        file_put_contents($this->directory . '/factory.php', <<<'PHP'
<?php
class ChildAnswer { public function value(): int { return 23; } }
class AnswerFactory { public static function make(): ChildAnswer { return new ChildAnswer(); } }
PHP);
        $changed = $this->convertProject();
        self::assertTrue($this->invoke($changed, 'shouldRegeneratePhpFile', $consumer));
        self::assertNotContains($base, $this->metadata($consumer)['dependencies']);
        file_put_contents($base, str_replace('11', '12', file_get_contents($base)));
        $unrelated = $this->convertProject();
        self::assertFalse($this->invoke($unrelated, 'shouldRegeneratePhpFile', $consumer));
    }

    public function testMovedDeclarationInvalidatesAnUnchangedBody(): void
    {
        $this->convertProject();
        $oldBase = realpath($this->directory . '/base.php');
        rename($this->directory . '/base.php', $this->directory . '/moved-base.php');
        $moved = $this->convertProject();
        $consumer = $this->directory . '/consumer.php';
        self::assertTrue($this->invoke($moved, 'shouldRegeneratePhpFile', $consumer));
        self::assertContains(realpath($this->directory . '/moved-base.php'), $this->metadata($consumer)['dependencies']);
        self::assertNotContains($oldBase, $this->metadata($consumer)['dependencies']);
        $warm = $this->convertProject();
        self::assertFalse($this->invoke($warm, 'shouldRegeneratePhpFile', $consumer));
    }

    public function testRegeneratedBodyDropsPreviouslyResolvedDependencies(): void
    {
        $this->convertProject();
        file_put_contents($this->directory . '/factory.php', <<<'PHP'
<?php
class ChildAnswer { public function value(): int { return 22; } }
class AnswerFactory { public static function make(): ChildAnswer { return new ChildAnswer(); } }
PHP);
        $changed = $this->convertProject();
        $consumer = $this->directory . '/consumer.php';
        self::assertTrue($this->invoke($changed, 'shouldRegeneratePhpFile', $consumer));
        self::assertNotContains(realpath($this->directory . '/base.php'), $this->metadata($consumer)['dependencies']);
        file_put_contents($this->directory . '/base.php', '<?php class RootAnswer { public function value(): int { return 33; } }');
        $unrelated = $this->convertProject();
        self::assertFalse($this->invoke($unrelated, 'shouldRegeneratePhpFile', $consumer));
    }

    public function testChangedSourceDoesNotRestoreItsOldBodyDependencies(): void
    {
        $this->convertProject();
        $consumer = $this->directory . '/consumer.php';
        file_put_contents($consumer, '<?php function computeAnswer(): int { return 7; }');
        $changed = $this->convertProject();
        self::assertTrue($this->invoke($changed, 'shouldRegeneratePhpFile', $consumer));
        self::assertSame([], $this->metadata($consumer)['dependencies']);
        self::assertSame([], $this->metadata($consumer)['conversionSymbolsUsed']);
    }

    public function testReinitializationDropsHashesOfDeletedFiles(): void
    {
        $compiler = $this->convertProject();
        $deleted = $this->directory . '/independent.php';
        $deletedKey = realpath($deleted);
        self::assertArrayHasKey($deletedKey, $this->effectiveHashes($compiler));

        unlink($deleted);
        $remaining = glob($this->directory . '/*.php');
        $this->invoke($compiler, 'initializeIncrementalCompilation', $compiler->getSortedFiles($remaining));

        self::assertArrayNotHasKey($deletedKey, $this->effectiveHashes($compiler));
    }

    public function testClosureAndArrowFunctionLineShiftInvalidateReleaseBuild(): void
    {
        $file = $this->directory . '/closure.php';
        file_put_contents($file, <<<'PHP'
<?php
function closureLineNames(): array {
    $arrow = fn(): string => __METHOD__;
    $closure = function /* line-sensitive closure */ (): string { return __FUNCTION__; };
    return [$arrow(), $closure()];
}
PHP);
        $this->convertProject();
        $contents = (string) file_get_contents($file);
        $shifted = preg_replace('/    \$arrow = /', "\n    \$arrow = ", $contents, 1);
        self::assertIsString($shifted);
        file_put_contents($file, $shifted);
        $changed = $this->convertProject();
        self::assertTrue($this->invoke($changed, 'shouldRegeneratePhpFile', $file));
    }

    public function testThreadEntrypointsSurviveCacheHitsAndDisappearWhenRemoved(): void
    {
        $file = $this->directory . '/worker.php';
        file_put_contents($file, '<?php function main(): void { std::thread(static fn() => 1)->join(); }');
        $this->convertProject(bin: true);
        $entries = $this->metadata($file)['threadEntries'];
        self::assertCount(1, $entries);

        $warm = $this->convertProject(bin: true);
        self::assertFalse($this->invoke($warm, 'shouldRegeneratePhpFile', $file));
        $module = file_get_contents($warm->genExtension());
        self::assertSame(1, substr_count($module, 'ZEND_RAW_FENTRY("' . $entries[0] . '"'));
        self::assertStringContainsString('ZEND_MOD_REQUIRED("swoole")', $module);

        file_put_contents($file, '<?php function main(): void {}');
        $plain = $this->convertProject(bin: true);
        $module = file_get_contents($plain->genExtension());
        self::assertStringNotContainsString($entries[0], $module);
        self::assertStringNotContainsString('ZEND_MOD_REQUIRED("swoole")', $module);
    }

    public function testAsyncBlockLineShiftInvalidatesReleaseBuild(): void
    {
        $file = $this->directory . '/async.php';
        $source = <<<'PHP'
<?php function main(): void {
    $p = async /* task */ { return __METHOD__; };
    await $p;
    echo $p;
}
PHP;
        file_put_contents($file, $source);
        $first = $this->convertProject(bin: true);
        $cpp = $this->invoke($first, 'getCppFile', $file);
        self::assertStringContainsString('{closure:main():2}', file_get_contents($cpp));
        file_put_contents($file, str_replace('    $p =', "\n    " . '$p =', $source));
        $changed = $this->convertProject(bin: true);
        self::assertTrue($this->invoke($changed, 'shouldRegeneratePhpFile', $file));
        self::assertStringContainsString('{closure:main():3}', file_get_contents($cpp));
    }

    public function testConditionalDirectiveChangeRegeneratesArginfo(): void
    {
        $file = $this->directory . '/conditional.php';
        $source = <<<'PHP'
<?php
#if PHP_VERSION_ID >= 80400
function conditionalAnswer(): int { return 1; }
#endif
function otherAnswer(): int { return 2; }
PHP;
        file_put_contents($file, $source);
        $first = $this->convertProject();
        $header = $first->getArgInfoHeaderFile($file);
        self::assertStringContainsString('#if PHP_VERSION_ID >= 80400', file_get_contents($header));
        file_put_contents($file, str_replace('80400', '80600', $source));
        $changed = $this->convertProject();
        self::assertTrue($this->invoke($changed, 'shouldRegeneratePhpFile', $file));
        self::assertStringContainsString('#if PHP_VERSION_ID >= 80600', file_get_contents($header));
    }

    public function testCarriageReturnOnlyLineShiftInvalidatesLineMagicConstant(): void
    {
        $file = $this->directory . '/carriage-return.php';
        file_put_contents($file, "<?php\rfunction carriageLine(): int { return __LINE__; }\r");
        $this->convertProject();
        file_put_contents($file, "<?php\r\rfunction carriageLine(): int { return __LINE__; }\r");
        $changed = $this->convertProject();
        self::assertTrue($this->invoke($changed, 'shouldRegeneratePhpFile', $file));
    }

    public function testDocCommentBodyChangeInvalidatesSourceAndArginfo(): void
    {
        $file = $this->directory . '/doc-comment.php';
        file_put_contents($file, <<<'PHP'
<?php
/** @genstubs-expose-comment-block
 * Widget description
 */
class DocSubject { public function value(): int { return 1; } }
PHP);
        $first = $this->convertProject();
        $arginfo = $first->getArgInfoHeaderFile($file);
        self::assertStringContainsString('Widget description', (string) file_get_contents($arginfo));

        file_put_contents(
            $file,
            str_replace('Widget description', 'Changed description', (string) file_get_contents($file)),
        );
        $second = $this->convertProject();
        self::assertTrue($this->invoke($second, 'shouldRegeneratePhpFile', $file));
        self::assertStringContainsString('Changed description', (string) file_get_contents($arginfo));
    }

    public function testSemanticHashIsRecomputedAfterGeneratorFingerprintChange(): void
    {
        $file = $this->directory . '/fingerprint.php';
        file_put_contents($file, "<?php function fingerprint_answer(): int {\n    return 1;\n}");
        $this->convertProject();
        $releaseHash = $this->metadata($file)['hash'];

        $this->convertProject(true);
        $debugHash = $this->metadata($file)['hash'];
        self::assertNotSame($releaseHash, $debugHash);

        // Replace the line breaks inside the function body with spaces.
        file_put_contents($file, "<?php function fingerprint_answer(): int { return 1; }");
        $third = $this->convertProject(true);
        self::assertTrue($this->invoke($third, 'shouldRegeneratePhpFile', $file));
    }

    /** @return array<string, string> */
    private function effectiveHashes(CompilerTest $compiler): array
    {
        $reflection = new \ReflectionClass($compiler);
        while ($reflection && !$reflection->hasProperty('incrementalEffectiveHashes')) {
            $reflection = $reflection->getParentClass();
        }
        $property = $reflection->getProperty('incrementalEffectiveHashes');
        return $property->getValue($compiler);
    }

    private function convertProject(bool $debug = false, bool $bin = false): CompilerTest
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        if ($debug) {
            $property = new \ReflectionProperty($compiler, 'debug');
            $property->setValue($compiler, true);
        }
        $compiler->setTargetName('conversion_deps');
        $compiler->setBuildMode($bin ? CompilerBase::BUILD_MODE_BIN : CompilerBase::BUILD_MODE_EXT);
        if ($bin) {
            (new \ReflectionProperty($compiler, 'noLiteralStrings'))->setValue($compiler, true);
        }
        $this->invoke($compiler, 'setBuildDir', $this->directory . '/build');
        $translator = $compiler;
        $files = glob($this->directory . '/*.php');
        $compiler->addFiles($files);
        $key = $this->invoke($compiler, 'preparedProjectKey', $files);
        if (!$this->invoke($compiler, 'restorePreparedProject', $key)) {
            foreach ($files as $file) {
                $compiler->prepareFile($file);
            }
            if ($bin) {
                foreach ($this->invoke($compiler, 'materializeAsyncRuntime') as $runtime) {
                    $compiler->addFiles([$runtime]);
                    $files[] = $runtime;
                    $compiler->prepareFile($runtime);
                }
            }
            $compiler->composeTraitDeclarations($files);
            $this->invoke($compiler, 'storePreparedProject', $key);
        }
        $files = $compiler->getSortedFiles($files);
        $this->invoke($compiler, 'initializeIncrementalCompilation', $files);
        $compiler->convert($files);
        return $compiler;
    }

    private function metadata(string $file): array
    {
        $path = realpath($file) ?: $file;
        $state = json_decode(file_get_contents($this->directory . '/build/cache/incremental/conversion_deps/build-state.json'), true);
        return $state['files'][$path];
    }

    private function invoke(CompilerTest $compiler, string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($compiler, $method))->invoke($compiler, ...$arguments);
    }
}
