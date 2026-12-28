<?php

use TypePhp\CompilerTest;

final class RowFormatTest extends BaseTest
{
    public function testProbeFieldsOnceAndSubstituteInFormatOrder(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-formats.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_rowformats\([^\n]*\) \{(.*?)\n\}/s', $code, $formats));
        self::assertSame(1, preg_match('/php_dynamicformats\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(2, substr_count($formats[1], 'typephp_try_format('));
        // The destination key has its own probe and must be captured before the RHS.
        self::assertSame(4, substr_count($formats[1], 'php::detail::probeDim('));
        self::assertSame(1, substr_count($formats[1], 'typephp_detail::copyOffsetOperand('));
        self::assertMatchesRegularExpression('/typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?php::copyValue\(.*?TypePhpFormatPart::decimal/s', $formats[1]);
        self::assertMatchesRegularExpression(
            '/TypePhpFormatPart::text\(php::Var\((tmp_var_\d+)\)\).*?'
            . 'TypePhpFormatPart::decimal\(php::Var\(tmp_var_\d+\), 4\).*?'
            . 'TypePhpFormatPart::text\(php::Var\(\1\)\)/s',
            $formats[1],
        );
        self::assertStringNotContainsString('typephp_try_format(', $other[1]);
    }
}
