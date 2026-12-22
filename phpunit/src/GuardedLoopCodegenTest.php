<?php

use TypePhp\CompilerTest;

final class GuardedLoopCodegenTest extends BaseTest
{
    public function testOnlyProvenOperationsBypassDynamicExecution(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/guarded-loop-optimizations.php';
        $translator->addFiles([$source]);
        $translator->prepareFile($source);
        $code = file_get_contents($translator->convertFile($source));
        self::assertIsString($code);
        self::assertSame(1, substr_count($code, 'auto &recur,'));
        self::assertStringContainsString('php::detail::intMulOverflow(', $code);
        self::assertSame(1, substr_count($code, '.accumulatePackedIntegers('));
        self::assertSame(2, substr_count($code, '.nextPackedKeyValue('));
        self::assertStringContainsString('typephp_call_cached(name,', $code);
        self::assertStringContainsString('auto local = [](', $code);
        self::assertStringContainsString('typephp_call_cached(escaped,', $code);
        self::assertSame(1, substr_count($code, 'typephp_throw_to_catch('));
        self::assertStringContainsString('php::throwException(php::newObject(', $code);
    }
}
