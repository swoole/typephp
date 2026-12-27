<?php

use TypePhp\CompilerTest;

final class ReduceCallbackTest extends BaseTest
{
    public function testRowReductionsCheckOverflowAndKeepTheOrdinaryCallback(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/reduce-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_reducesafe\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_reducedynamic\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(4, substr_count($safe[1], 'reduceRow(item, total)'));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('php::detail::intMulOverflow(', $safe[1]);
        self::assertStringContainsString('php::detail::intAddOverflow(', $safe[1]);
        self::assertStringContainsString('php::detail::intSubOverflow(', $safe[1]);
        self::assertStringContainsString('if (match) { const auto *', $safe[1]);
        self::assertStringContainsString('std::max<php::Int>', $safe[1]);
        self::assertStringContainsString('Undefined array key', $safe[1]);
        self::assertStringNotContainsString('reduceRow(item, total)', $other[1]);
    }
}
