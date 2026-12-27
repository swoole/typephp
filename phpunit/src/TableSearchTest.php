<?php

use TypePhp\CompilerTest;

final class TableSearchTest extends BaseTest
{
    public function testTableScanRequiresReplayableReadsAndConstantMode(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/table-searches.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_countmembers\([^\n]*\) \{(.*?)\n\}/s', $code, $counts));
        self::assertSame(1, preg_match('/php_searchrows\([^\n]*\) \{(.*?)\n\}/s', $code, $fields));
        self::assertSame(1, preg_match('/php_computedsearch\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(2, substr_count($counts[1], 'found < 0'));
        self::assertStringContainsString('zend_string_equals(', $counts[1]);
        self::assertStringContainsString('zend_fast_equal_strings(', $counts[1]);
        self::assertStringContainsString('slot ? slot != php::undef() : fallback()', $fields[1]);
        self::assertStringContainsString('const zval *needle, const zval *values', $fields[1]);
        self::assertStringContainsString('php::fn::in_array', $fields[1]);
        self::assertStringNotContainsString('const zval *needle, const zval *values', $other[1]);
    }
}
