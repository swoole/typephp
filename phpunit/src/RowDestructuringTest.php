<?php

use TypePhp\CompilerTest;

final class RowDestructuringTest extends BaseTest
{
    public function testCheckedLocalTermsRetainTheOrdinaryFallback(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-destructuring.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_weighteditems\([^\n]*\) \{(.*?)\n\}/s', $code, $fields));
        self::assertSame(1, preg_match('/php_changeditems\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertMatchesRegularExpression(
            '/typephp_read_dim_into\((tmp_var_\d+), tmp_var_\d+, get_str\(\d+\)\);'
            . '\s*typephp_read_dim_into\(qty, \1, 0L\);\s*typephp_read_dim_into\(name, \1, 1L\);/',
            $fields[1],
        );
        self::assertMatchesRegularExpression(
            '/intMulOverflow\(.*intAddOverflow\(.*IS_STRING.*intSubOverflow\(.*Z_STRLEN_P\(.*'
            . 'typephp_accumulate_integers\(.*typephp_mixed_strlen\(/s',
            $fields[1],
        );
        self::assertStringContainsString('typephp_try_int_sum(', $other[1]);
        self::assertStringNotContainsString('typephp_accumulate_integers(', $other[1]);
    }
}
