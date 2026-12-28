<?php

use TypePhp\CompilerTest;

final class RowColumnTest extends BaseTest
{
    public function testLiteralColumnsAndAggregates(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-columns.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_projectcolumns\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_othercolumns\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(7, substr_count($safe[1], 'ZEND_HASH_FOREACH_VAL(rows, record)'));
        self::assertSame(4, substr_count($safe[1], 'zend_symtable_update('));
        self::assertStringContainsString('if (field == php::undef()) continue;', $safe[1]);
        self::assertStringContainsString('php::detail::intAddOverflow(total,', $safe[1]);
        self::assertSame(2, substr_count($safe[1], 'typephp_fetch_dim('));
        self::assertStringContainsString('typephp_isset_dim(', $safe[1]);
        self::assertStringContainsString('php::callArray(', $safe[1]);
        self::assertStringNotContainsString('ZEND_HASH_FOREACH_VAL(rows, record)', $ordinary[1]);
    }
}
