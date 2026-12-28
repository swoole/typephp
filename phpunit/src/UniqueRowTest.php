<?php

use TypePhp\CompilerTest;

final class UniqueRowTest extends BaseTest
{
    public function testUniqueRowsAndProjections(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/unique-rows.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_uniquerows\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otheruniquerows\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(7, substr_count($safe[1], 'struct SetKey'));
        self::assertSame(2, substr_count($safe[1], 'php::fn::detail::copyArrayEntry(original)'));
        self::assertStringContainsString('zend_hash_index_add_new(table, pos, item)', $safe[1]);
        self::assertStringContainsString('ZVAL_STR_COPY(&item, label)', $safe[1]);
        self::assertStringContainsString('zend_array_destroy(table)', $safe[1]);
        self::assertStringContainsString('size++ == 2', $safe[1]);
        self::assertStringContainsString('php::callArray(', $safe[1]);
        self::assertStringNotContainsString('struct SetKey', $ordinary[1]);
    }
}
