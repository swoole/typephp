<?php

use TypePhp\CompilerTest;

final class ColumnProjectionTest extends BaseTest
{
    public function testLiteralIntegerColumnsOwnTheirValuesBeforeTheNextRead(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/column-projections.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_columnprojections\([^\n]*\) \{(.*?)\n\}/s', $code, $fields));
        self::assertSame(1, preg_match('/php_indexedprojection\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(2, substr_count($fields[1], 'php::copyValue(*field); }, row, 0L)'));
        self::assertStringContainsString('php::copyValue(*field); }, row, 1L)', $fields[1]);
        self::assertStringContainsString('typephp_copy_nested_dim(0L, row, 3L)', $fields[1]);
        self::assertStringContainsString('typephp_field_or(', $fields[1]);
        self::assertStringContainsString('ZEND_HASH_FILL_PACKED(', $fields[1]);
        self::assertStringNotContainsString('ZEND_HASH_FILL_PACKED(', $other[1]);
    }
}
