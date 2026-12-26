<?php

use TypePhp\CompilerTest;

final class RowPredicateTest extends BaseTest
{
    public function testLiteralFieldConditionsKeepOrderedFallbacks(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-predicates.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_rowmatches\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertSame(3, substr_count($match[1], 'typephp_integer_dim('));
        self::assertSame(2, substr_count($match[1], 'typephp_snapshot_field('));
        self::assertSame(2, substr_count($match[1], 'zend_hash_get_current_key_ex('));
        foreach (['typephp_fetch_dim(', 'typephp_numeric_field(', 'typephp_detail::consumeValue(',
                  'typephp_isset_dim(allowed, typephp_copy_dim(', 'typephp_compare_value<true, false>'] as $op) {
            self::assertStringContainsString($op, $match[1]);
        }
        self::assertSame(1, preg_match('/php_dynamicmatches\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_integer_dim(', $match[1]);
        self::assertStringNotContainsString('typephp_detail::consumeValue(', $match[1]);
        self::assertStringContainsString('typephp_literal_contains<IS_STRING>', $match[1]);
    }
}
