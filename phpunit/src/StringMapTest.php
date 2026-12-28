<?php

use TypePhp\CompilerTest;

final class StringMapTest extends BaseTest
{
    public function testOnlyDefaultTrimAndConstantBoundsUseTheBorrowedField(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/string-maps.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_stringmaps\([^\n]*\) \{(.*?)\n\}/s', $code, $maps));
        self::assertSame(1, preg_match('/php_dynamicmaps\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertStringContainsString('php_trim(s, nullptr, 0, 1)', $maps[1]);
        self::assertStringContainsString('php_trim(s, nullptr, 0, 2)', $maps[1]);
        self::assertSame(2, substr_count($maps[1], 'php::Str(span.data, span.length)'));
        self::assertStringContainsString('Z_TYPE_P(field) != IS_STRING) return fallback()', $maps[1]);
        self::assertMatchesRegularExpression(
            '/typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?php::copyValue\(.*?php_trim\(s, nullptr, 0, 2\).*?typephp_store_dim/s',
            $maps[1],
        );
        self::assertStringNotContainsString('php_trim(s, nullptr', $other[1]);
        self::assertStringNotContainsString('php::Str(span.data, span.length)', $other[1]);
    }
}
