<?php

use TypePhp\CompilerTest;

final class SplitPredicateTest extends BaseTest
{
    public function testOnlyStableTokenTestsSkipTheArray(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/split-tests.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_tokenchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $checks));
        self::assertSame(1, preg_match('/php_tokeneffects\([^\n]*\) \{(.*?)\n\}/s', $code, $effects));
        self::assertSame(4, substr_count($checks[1], 'std::string_view bytes, const php::Str &sep'));
        foreach (['rest.remove_prefix(', 'bytes.remove_prefix(', 'bytes == "0"'] as $fragment) {
            self::assertStringContainsString($fragment, $checks[1]);
            self::assertStringNotContainsString($fragment, $effects[1]);
        }
        self::assertStringContainsString('typephp_mixed_explode_item(', $checks[1]);
        self::assertStringNotContainsString('std::string_view bytes, const php::Str &sep', $effects[1]);
    }
}
