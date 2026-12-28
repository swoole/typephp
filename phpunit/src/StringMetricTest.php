<?php

use TypePhp\CompilerTest;

final class StringMetricTest extends BaseTest
{
    public function testStringMetricsCheckBothArgumentsAndKeepRangedCalls(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/string-metrics.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_stringmetricchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherstringmetrics\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(3, substr_count($safe[1], 'php::detail::countSubstring('));
        self::assertStringContainsString('ZSTR_LEN(t) == 0', $safe[1]);
        self::assertStringContainsString('zend_binary_strcmp(ZSTR_VAL(s)', $safe[1]);
        self::assertStringContainsString('zend_binary_strcasecmp(ZSTR_VAL(s)', $safe[1]);
        self::assertStringContainsString('auto *t = Z_STR_P(', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
