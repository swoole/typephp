<?php

use TypePhp\CompilerTest;

final class CountCallbackTest extends BaseTest
{
    public function testSingleArgumentCountsRequireAnArrayAndKeepFallbacks(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/count-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_countfields\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_othercounts\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'zend_array_count(Z_ARRVAL_P('));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('zend_fetch_dimension_const(', $safe[1]);
        self::assertStringContainsString('php::detail::intMulOverflow(', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
