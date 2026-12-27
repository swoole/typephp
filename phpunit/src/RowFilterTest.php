<?php

use TypePhp\CompilerTest;

final class RowFilterTest extends BaseTest
{
    public function testFiltersBorrowOnlyStableOperandsAndLiteralLists(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-filters.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_filterrows\([^\n]*\) \{(.*?)\n\}/s', $code, $rows));
        self::assertSame(1, preg_match('/php_filterdynamic\([^\n]*\) \{(.*?)\n\}/s', $code, $dynamic));
        foreach (['typephp_detail::compareValues<true>', 'typephp_detail::compareValues<false>',
            'is_numeric_string(', 'zend_string_equals_literal(Z_STR_P(subject), "editor")'] as $fragment) {
            self::assertStringContainsString($fragment, $rows[1]);
            self::assertStringNotContainsString($fragment, $dynamic[1]);
        }
        self::assertStringContainsString('typephp_fetch_dim(', $rows[1]);
    }
}
