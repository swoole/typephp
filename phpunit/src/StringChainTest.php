<?php

use TypePhp\CompilerTest;

final class StringChainTest extends BaseTest
{
    public function testStringChainsRequirePureStepsAndCompatibleNeedles(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/string-chains.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_stringchains\([^\n]*\) \{(.*?)\n\}/s', $code, $mixed));
        self::assertSame(1, preg_match('/php_nativechains\([^\n]*\) \{(.*?)\n\}/s', $code, $native));
        self::assertSame(1, preg_match('/php_otherchains\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['php::detail::StringSpan span', 'span.length -=', 'php_memnistr(span.data,',
                  'zend_binary_strcasecmp(span.data,', 'rest.remove_prefix('] as $fragment) {
            self::assertStringContainsString($fragment, $mixed[1]);
            self::assertStringNotContainsString($fragment, $slow[1]);
        }
        self::assertStringContainsString('if (!row.isArray()) return fallback();', $mixed[1]);
        self::assertStringContainsString('const php::Array &row, auto fallback', $native[1]);
        self::assertStringContainsString('php_memnstr(span.data,', $native[1]);
        self::assertStringContainsString('php::detail::trimSpan(', $slow[1]);
    }
}
