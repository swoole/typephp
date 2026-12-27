<?php

use TypePhp\CompilerTest;

final class RowSearchTest extends BaseTest
{
    public function testOnlyStableStringPairsUseDirectSearches(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-searches.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_searchpairs\([^\n]*\) \{(.*?)\n\}/s', $code, $pairs));
        self::assertSame(1, preg_match('/php_searcheffects\([^\n]*\) \{(.*?)\n\}/s', $code, $effects));
        foreach (['php_memnstr(', 'zend_string_starts_with(s, t)', 'zend_binary_strcasecmp(',
            'zend_binary_strcmp(', 'Z_TYPE_P(b) != IS_STRING'] as $fragment) {
            self::assertStringContainsString($fragment, $pairs[1]);
            self::assertStringNotContainsString($fragment, $effects[1]);
        }
        self::assertStringContainsString('typephp_test_string<', $pairs[1]);
    }
}
