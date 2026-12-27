<?php

use TypePhp\CompilerTest;

final class ListFilterTest extends BaseTest
{
    public function testPureCountsKeepTheOrdinaryIteratorForUnsafeInputs(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/list-filters.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_mixedfilters\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_ordinaryfilters\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(3, substr_count($fast[1], 'intAddOverflow(sum, hits, &result)'));
        self::assertSame(3, substr_count($fast[1], 'nextPackedValue('));
        self::assertSame(1, substr_count($fast[1], 'zend_isnan(Z_DVAL_P(subject))'));
        self::assertStringContainsString('Z_TYPE_P(subject) == IS_OBJECT', $fast[1]);
        self::assertStringContainsString('Z_TYPE_P(subject) == IS_FALSE', $fast[1]);
        self::assertStringContainsString('i_zend_is_true(subject)', $fast[1]);
        self::assertStringNotContainsString('intAddOverflow(sum, hits, &result)', $ordinary[1]);
    }
}
