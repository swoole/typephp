<?php

use TypePhp\CompilerTest;

final class ArrayReductionTest extends BaseTest
{
    public function testOnlyPureExactOperandsUseComposedBuiltins(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/guarded-reductions.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));
        [$fast, $ordinary] = explode('php::Array php_preservecalls(', $code, 2);

        foreach (['typephp_sum_slice(', 'typephp_sum_pad(', 'typephp_sum_fill_keys(',
            'typephp_array_reduce_int<true>', 'typephp_replace_length(', 'typephp_implode_length(',
            'typephp_array_key_length<true>', 'typephp_preg_match(', 'typephp_array_key_exists(',
            'typephp_unset_index('] as $helper) {
            self::assertStringContainsString($helper, $fast);
            self::assertStringNotContainsString($helper, $ordinary);
        }
    }
}
