<?php

use TypePhp\CompilerTest;

final class ColumnFieldTest extends BaseTest
{
    public function testIntegerColumnsAndMixedPathsRequireStableKeys(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/column-fields.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_columnfields\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_othercolumns\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['typephp_integer_dim(php::detail::probeDim(row.unwrap_ptr(), 0L)',
                  'php::String::normalizeOffset(', 'bytes.remove_prefix(', 'intAddOverflow(total, n, &total)',
                  'probeDim(row.unwrap_ptr(), 3L, (get_str('] as $fragment) {
            self::assertStringContainsString($fragment, $fast[1]);
            self::assertStringNotContainsString($fragment, $slow[1]);
        }
        self::assertStringContainsString('php::copyValue(typephp_read_dim(row, 1L))', $fast[1]);
        self::assertStringContainsString('return fallback()', $fast[1]);
    }
}
