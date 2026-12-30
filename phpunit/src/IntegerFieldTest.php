<?php

use TypePhp\CompilerTest;

final class IntegerFieldTest extends BaseTest
{
    public function testIntegerFieldsRequireStableNumericInputs(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/integer-fields.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_fieldintegers\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_otherintegers\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['typephp_integer_dim(', 'static_cast<zend_ulong>', 'intAddOverflow(',
                  'intSubOverflow(', 'intMulOverflow(', 'ZEND_LONG_MIN', 'return n / ',
                  'std::optional<bool>', 'return std::nullopt;'] as $fragment) {
            self::assertStringContainsString($fragment, $fast[1]);
            self::assertStringNotContainsString($fragment, $slow[1]);
        }
        self::assertStringContainsString('typephp_accumulate_integers(total,', $fast[1]);
        self::assertMatchesRegularExpression(
            '/switch \(n\.value\) \{.*?return \{20L, true\};\s*}\s*default: \{\s*return \{30L, true\};/s',
            $code,
        );
        self::assertStringContainsString('return fallback()', $fast[1]);
        self::assertStringContainsString('php::call(', $slow[1]);
    }
}
