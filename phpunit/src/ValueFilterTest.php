<?php

use TypePhp\CompilerTest;

final class ValueFilterTest extends BaseTest
{
    public function testGuardedValueFilters(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/value-filters.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_filteredvalues\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_othervaluefilters\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(6, substr_count($safe[1], 'bool present = (seen & bit)'));
        self::assertSame(6, substr_count($safe[1], 'string_compare_function(entry, other)'));
        self::assertSame(6, substr_count($safe[1], 'zend_hash_find(values, field)'));
        self::assertSame(6, substr_count($safe[1], 'zend_hash_index_find(values, index)'));
        self::assertStringContainsString('zend_array_dup(first)', $safe[1]);
        self::assertStringContainsString('zend_hash_index_del(out, index)', $safe[1]);
        self::assertStringContainsString('zend_hash_next_index_insert_new(out,', $safe[1]);
        self::assertStringContainsString('zend_string_equals(field,', $safe[1]);
        self::assertStringContainsString('kept++ == 1', $safe[1]);
        self::assertStringContainsString('php::callArray(', $safe[1]);
        self::assertStringNotContainsString('bool present = (seen & bit)', $ordinary[1]);
        self::assertStringNotContainsString('string_compare_function(entry, other)', $ordinary[1]);
    }
}
