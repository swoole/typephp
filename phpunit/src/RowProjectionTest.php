<?php

use TypePhp\CompilerTest;

final class RowProjectionTest extends BaseTest
{
    public function testPackedTransferRequiresOwnedFields(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-projections.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_rowprojections\([^\n]*\) \{(.*?)\n\}/s', $code, $fields));
        self::assertSame(1, preg_match('/php_dynamicprojection\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(2, substr_count($fields[1], 'ZEND_HASH_FILL_PACKED('));
        self::assertSame(2, substr_count($fields[1], 'ZEND_HASH_FILL_ADD(value); ZVAL_UNDEF(value);'));
        self::assertStringContainsString('typephp_copy_nested_dim(', $fields[1]);
        self::assertStringContainsString('typephp_field_or(', $fields[1]);
        self::assertStringContainsString('arrayFromUniqueStringEntries(', $fields[1]);
        self::assertStringContainsString('typephp_transform_string<TypePhpStringTransform::Trim>', $fields[1]);
        self::assertStringContainsString('typephp_transform_string<TypePhpStringTransform::Lower>', $fields[1]);
        self::assertStringContainsString('php::copyValue(', $fields[1]);
        self::assertStringNotContainsString('ZEND_HASH_FILL_PACKED(', $other[1]);
    }
}
