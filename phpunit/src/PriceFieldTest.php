<?php

use TypePhp\CompilerTest;

final class PriceFieldTest extends BaseTest
{
    public function testPriceFieldsRequireStableNumericInputs(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/price-fields.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_fieldprices\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_otherprices\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['Z_TYPE_P(field0) == IS_DOUBLE', 'Z_TYPE_P(field1) == IS_LONG',
                  '<= IS_NULL ?', ' != 0.0', 'php::fn::round(n, 2L)'] as $fragment) {
            self::assertStringContainsString($fragment, $fast[1]);
            self::assertStringNotContainsString($fragment, $slow[1]);
        }
        // Three fields for each of the first two terms, two for round,
        // and a single probe for both occurrences of the squared price.
        self::assertSame(9, substr_count($fast[1], 'const auto *field'));
        self::assertStringNotContainsString('const auto *field', $slow[1]);
    }
}
