<?php

use TypePhp\CompilerTest;

final class NumericBatchTest extends BaseTest
{
    public function testMixedIntegerGuardsKeepFallbacksAndRequireLiteralBounds(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/numeric-batches.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_numericloop\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_dynamicloop\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['static_cast<zend_ulong>', 'intAddOverflow(', 'ZEND_LONG_MIN', 'typephp_compare_integers(',
                  'typephp_order_field(', 'if (!row.isInt()) return fallback()', 'return n / '] as $guard) {
            self::assertStringContainsString($guard, $fast[1]);
            self::assertStringNotContainsString($guard, $slow[1]);
        }
        self::assertStringContainsString('php::call(', $fast[1]);
        self::assertStringContainsString('typephp_numeric_field(', $fast[1]);
        self::assertStringContainsString('php::call(', $slow[1]);
    }
}
