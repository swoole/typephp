<?php

use TypePhp\CompilerTest;

final class EndpointCallbackTest extends BaseTest
{
    public function testFirstAndLastReuseCallbackGuards(): void
    {
        if (PHP_VERSION_ID < 80500) {
            self::markTestSkipped('array_first and array_last require PHP 8.5');
        }
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/endpoint-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_endpointchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherendpoints\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(3, substr_count($safe[1], 'auto project = '));
        self::assertSame(2, substr_count($safe[1], 'auto accept = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(6, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('ZEND_HASH_FOREACH_VAL(', $safe[1]);
        self::assertStringContainsString('ZEND_HASH_REVERSE_FOREACH_VAL(', $safe[1]);
        self::assertStringContainsString('ZEND_HASH_REVERSE_FOREACH_KEY_VAL(', $safe[1]);
        self::assertStringContainsString('HT_IS_WITHOUT_HOLES(', $safe[1]);
        self::assertStringContainsString('Z_LVAL_P(subject) == 2', $safe[1]);
        self::assertStringContainsString('ZVAL_NULL(&', $safe[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto reduceRow = ', $ordinary[1]);
    }
}
