<?php

use TypePhp\CompilerTest;

final class OptionalStringTest extends BaseTest
{
    public function testOptionalStringsRequireSafeDefaultsAndLiteralArguments(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/optional-strings.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_optionaltext\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_dynamictext\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['php::detail::trimSpan(', 'php::fn::TrimMask', 'typephp_case_equals(',
                  'typephp_test_string<', 'php::fn::explodeCount(', 'typephp_replace_length(',
                  'php::detail::substringSpan('] as $fragment) {
            self::assertStringContainsString($fragment, $fast[1]);
            self::assertStringNotContainsString($fragment, $slow[1]);
        }
        self::assertStringContainsString('typephp_field_or(php::empty_string, row,', $fast[1]);
        self::assertStringContainsString('php::detail::probeDim(', $fast[1]);
        self::assertStringContainsString('return fallback()', $fast[1]);
    }
}
