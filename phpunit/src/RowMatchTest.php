<?php

use TypePhp\CompilerTest;

final class RowMatchTest extends BaseTest
{
    public function testOnlyLiteralConditionsUseBorrowedSubjects(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-matches.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_matchrows\([^\n]*\) \{(.*?)\n\}/s', $code, $rows));
        self::assertSame(1, preg_match('/php_matchvalues\([^\n]*\) \{(.*?)\n\}/s', $code, $values));
        self::assertSame(1, preg_match('/php_matchother\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        foreach (['php::detail::probeDim(', 'switch (', 'typephp_accumulate_integers(', 'intMulOverflow(',
                  'zend_string_equals_literal(Z_STR_P(subject), "sale")'] as $fragment) {
            self::assertStringContainsString($fragment, $rows[1]);
        }
        foreach (['IS_LONG', 'IS_STRING', 'IS_FALSE', 'IS_NULL'] as $tag) {
            self::assertStringContainsString('Z_TYPE_P(subject) == ' . $tag, $values[1]);
        }
        self::assertStringNotContainsString('php::same(', $values[1]);
        self::assertStringNotContainsString('Z_TYPE_P(subject)', $other[1]);
        self::assertStringContainsString('php::same(', $other[1]);
    }
}
