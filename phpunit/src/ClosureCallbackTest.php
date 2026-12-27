<?php

use TypePhp\CompilerTest;

final class ClosureCallbackTest extends BaseTest
{
    public function testSingleReturnClosuresRequireExactExplicitCaptures(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/closure-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_closureprojections\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinaryclosures\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(1, substr_count($safe[1], 'struct Order '));
        self::assertStringContainsString('_capture = factor', $safe[1]);
        self::assertStringContainsString('_capture = prefix', $safe[1]);
        self::assertSame(5, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
        self::assertStringNotContainsString('auto reduceRow = ', $ordinary[1]);
        self::assertStringNotContainsString('struct Order ', $ordinary[1]);
    }
}
