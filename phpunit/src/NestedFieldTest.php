<?php

use TypePhp\CompilerTest;

final class NestedFieldTest extends BaseTest
{
    public function testRowProbesRequireStablePathsOnOneLocal(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/nested-fields.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_nestedfields\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_otherfields\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['probeDim(row.unwrap_ptr(),', 'typephp_integer_dim(', 'zend_hash_num_elements(table)',
                  'intAddOverflow(total, n, &total)', 'php::fn::explodeCount(', 'typephp_fetch_dim(result, row,',
                  'TypePhpStringTest::Contains', 'Z_DVAL_P(', 'return fallback()'] as $fragment) {
            self::assertStringContainsString($fragment, $fast[1]);
            self::assertStringNotContainsString($fragment, $slow[1]);
        }
        self::assertMatchesRegularExpression('/probeDim\(row\.unwrap_ptr\(\)(, \(get_str\(\d+\)\)\.str\(\)){3}\)/', $fast[1]);
    }
}
