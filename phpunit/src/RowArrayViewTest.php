<?php

use TypePhp\CompilerTest;

final class RowArrayViewTest extends BaseTest
{
    public function testRowArrayViewsUseStableInputsAndGuardSilentReads(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-array-views.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_rowviewchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherrowviews\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertStringContainsString('zend_hash_next_index_insert_new(out.array()', $safe[1]);
        self::assertStringContainsString('php::fn::array_keys(php::Array(', $safe[1]);
        self::assertStringContainsString('php::fn::array_values(php::Array(', $safe[1]);
        self::assertStringContainsString('zend_hash_index_add_new(out.array()', $safe[1]);
        self::assertStringContainsString('ZVAL_EMPTY_ARRAY(result)', $safe[1]);
        self::assertStringContainsString('Z_TYPE_P(subject) == IS_NULL', $safe[1]);
        self::assertStringContainsString('HT_IS_WITHOUT_HOLES(', $safe[1]);
        self::assertStringContainsString('zend_string_equals(name,', $safe[1]);
        self::assertStringContainsString('typephp_fetch_dim(', $safe[1]);
        self::assertStringContainsString('typephp_isset_dim(', $safe[1]);
        self::assertStringContainsString('BP_VAR_IS', $safe[1]);
        self::assertStringContainsString('BP_VAR_R', $safe[1]);
        self::assertStringNotContainsString('HT_IS_WITHOUT_HOLES(', $ordinary[1]);
        self::assertSame(1, substr_count($ordinary[1], 'offset++'));
        self::assertStringNotContainsString('return typephp_fetch_dim(', $ordinary[1]);
        self::assertStringNotContainsString('typephp_isset_dim(', $ordinary[1]);
    }
}
