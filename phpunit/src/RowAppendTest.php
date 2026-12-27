<?php

use TypePhp\CompilerTest;

final class RowAppendTest extends BaseTest
{
    public function testAppendProbesBeforeGrowingTheTarget(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-appends.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_rowappends\([^\n]*\) \{(.*?)\n\}/s', $code, $appends));
        self::assertSame(1, preg_match('/php_dynamicappends\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(6, substr_count($appends[1], 'php::tryAppendParts(out,'));
        self::assertStringContainsString('php::detail::LocalConcatPart(Z_LVAL_P(', $appends[1]);
        self::assertStringContainsString('php::tryAppendParts(out, {php::Str(php_trim(Z_STR_P(', $appends[1]);
        self::assertStringContainsString('php::Str(zend_string_tolower(Z_STR_P(', $appends[1]);
        self::assertStringNotContainsString('typephp_try_format(', $appends[1]);
        self::assertStringNotContainsString('php::tryAppendParts(', $other[1]);
    }
}
