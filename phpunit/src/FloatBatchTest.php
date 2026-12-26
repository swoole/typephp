<?php

use TypePhp\CompilerTest;

final class FloatBatchTest extends BaseTest
{
    public function testFloatLoopGuardsRequireLocalOperandsAndLiteralBounds(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/float-batches.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_floatloop\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_dynamicfloatloop\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['volatile php::Float product', 'Z_DVAL_P(v.unwrap_ptr()) / 2L',
                  'v.isFloat() ? sum + (Z_DVAL_P(v.unwrap_ptr()) > 1.0 ?',
                  'if (!row.isFloat()) return fallback()', 'return std::floor(n);', 'return php::fn::round(n, 2L);'] as $fragment) {
            self::assertStringContainsString($fragment, $fast[1]);
            self::assertStringNotContainsString($fragment, $slow[1]);
        }
        self::assertStringContainsString(PHP_VERSION_ID >= 80400 ? 'n = 20.0 < n ? 20.0 : n;' : 'std::isnan(n)', $fast[1]);
        self::assertStringContainsString('php::call(', $fast[1]);
        self::assertStringContainsString('php::call(', $slow[1]);
    }
}
