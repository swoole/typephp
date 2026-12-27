<?php

use TypePhp\CompilerTest;

final class RowLookupTest extends BaseTest
{
    public function testLookupsRequireStableTablesAndKeys(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-lookups.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_lookuprows\([^\n]*\) \{(.*?)\n\}/s', $code, $rows));
        self::assertSame(1, preg_match('/php_lookupdynamic\([^\n]*\) \{(.*?)\n\}/s', $code, $dynamic));
        self::assertSame(5, substr_count($rows[1], 'ZEND_HANDLE_NUMERIC('));
        self::assertStringContainsString('intMulOverflow(', $rows[1]);
        self::assertStringContainsString('return slot->unwrap_ptr();', $rows[1]);
        self::assertStringContainsString('typephp_array_key_exists(', $rows[1]);
        self::assertStringNotContainsString('ZEND_HANDLE_NUMERIC(', $dynamic[1]);
    }
}
