<?php

use TypePhp\CompilerTest;

final class StringJoinTest extends BaseTest
{
    public function testOnlyReplayableFieldsShareTheOutputAllocation(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/string-joins.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_rowjoins\([^\n]*\) \{(.*?)\n\}/s', $code, $joins));
        self::assertSame(1, preg_match('/php_dynamicjoins\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(3, substr_count($joins[1], 'typephp_try_format('));
        self::assertStringContainsString('TypePhpFormatPart(Z_LVAL_P(', $joins[1]);
        self::assertStringContainsString('zend_string_tolower(Z_STR_P(', $joins[1]);
        self::assertMatchesRegularExpression(
            '/typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?php::copyValue\(.*?php::detail::trimSpan.*?typephp_store_dim/s',
            $joins[1],
        );
        self::assertStringNotContainsString('typephp_try_format(', $other[1]);
    }
}
