<?php

use TypePhp\CompilerTest;

final class TransformCallbackTest extends BaseTest
{
    public function testTransformCallbacksPreserveKeysAndGuardComparisons(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/transform-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_transformchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_othertransforms\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(4, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(6, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('php::fn::array_keys(php::Array(', $safe[1]);
        self::assertStringContainsString('php::fn::array_values(php::Array(', $safe[1]);
        self::assertStringContainsString('typephp_detail::copyPackedRange<true>(', $safe[1]);
        self::assertStringContainsString('ZEND_HASH_REVERSE_FOREACH_KEY_VAL(', $safe[1]);
        self::assertStringContainsString('Z_TYPE_P(subject) == IS_NULL', $safe[1]);
        self::assertStringContainsString('Z_TYPE_P(subject) == IS_LONG', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
