<?php

use TypePhp\CompilerTest;

final class SortCallbackTest extends BaseTest
{
    public function testGuardedFieldComparatorsUseStableZendSort(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/sort-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_sortedrows\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_othercomparisons\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(3, substr_count($safe[1], 'zend_array_dup(table)'));
        self::assertSame(3, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(1, substr_count($safe[1], 'zend_array_sort(sorted.array(), Order::compare, true)'));
        self::assertSame(2, substr_count($safe[1], 'zend_array_sort(sorted.array(), Order::compare, false)'));
        self::assertStringContainsString('Z_EXTRA(a->val) > Z_EXTRA(b->val)', $safe[1]);
        self::assertStringContainsString('Order::field1(row)', $safe[1]);
        self::assertStringContainsString('zend_binary_strcasecmp(', $safe[1]);
        self::assertStringNotContainsString('zend_array_sort(', $other[1]);
    }
}
