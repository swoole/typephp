<?php

use TypePhp\CompilerTest;

final class TypeCallbackTest extends BaseTest
{
    public function testOnlyBuiltinPredicatesOnReplayableValuesUseBorrowedSlots(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Array queries require PHP 8.4');
        }
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/type-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_typedcallbacks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinarytypechecks\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(4, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(6, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('php::fn::is_numeric_value(', $safe[1]);
        self::assertStringContainsString('Z_TYPE_P(offset)', $safe[1]);
        self::assertStringContainsString('Z_TYPE_P(row) >= IS_REFERENCE', $safe[1]);
        self::assertStringContainsString('Z_TYPE_P(row) != IS_ARRAY', $safe[1]);
        self::assertStringContainsString('== php::undef())) return -1;', $safe[1]);
        self::assertStringContainsString('zend_fetch_dimension_const(', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
