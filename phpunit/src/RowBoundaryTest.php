<?php

use TypePhp\CompilerTest;

final class RowBoundaryTest extends BaseTest
{
    public function testBoundaryReadsOnlyFuseStableSources(): void
    {
        if (PHP_VERSION_ID < 80500) {
            self::markTestSkipped('array_first and array_last require PHP 8.5');
        }
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-boundaries.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_rowboundarychecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherrowboundaries\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(2, substr_count($safe[1], 'return typephp_integer_dim(subject,'));
        self::assertSame(2, substr_count($safe[1], 'typephp_accumulate_integers('));
        self::assertStringContainsString('out.appendValue([&](auto ', $safe[1]);
        self::assertStringContainsString('ZEND_HASH_FOREACH_VAL(', $safe[1]);
        self::assertStringContainsString('ZEND_HASH_REVERSE_FOREACH_VAL(', $safe[1]);
        self::assertStringContainsString('ZEND_HASH_FOREACH_KEY_VAL(', $safe[1]);
        self::assertStringContainsString('ZEND_HASH_REVERSE_FOREACH_KEY_VAL(', $safe[1]);
        self::assertStringContainsString('HT_IS_WITHOUT_HOLES(', $safe[1]);
        self::assertStringContainsString('Z_LVAL_P(subject) == 1', $safe[1]);
        self::assertStringContainsString('php::copyValue(*subject)', $safe[1]);
        self::assertStringContainsString('BP_VAR_IS', $safe[1]);
        self::assertStringContainsString('BP_VAR_R', $safe[1]);
        self::assertStringContainsString('if (table.isObject())', $safe[1]);
        self::assertSame(1, substr_count($ordinary[1], 'offset++'));
        self::assertStringNotContainsString('ZEND_HASH_FOREACH_VAL(', $ordinary[1]);
        self::assertStringNotContainsString('ZEND_HASH_REVERSE_FOREACH_VAL(', $ordinary[1]);
        self::assertStringNotContainsString('ZEND_HASH_REVERSE_FOREACH_KEY_VAL(', $ordinary[1]);
    }
}
