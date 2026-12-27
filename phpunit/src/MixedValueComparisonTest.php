<?php

use TypePhp\CompilerTest;

final class MixedValueComparisonTest extends BaseTest
{
    public function testFieldComparisonsPreserveOperandOrder(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/mixed-value-comparisons.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));

        self::assertSame(1, preg_match('/php_compareread\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringContainsString('typephp_compare_value<false, false>(get_str(', $match[1]);
        self::assertMatchesRegularExpression('/typephp_compare_value<false, true>\(7L+, v\)/', $match[1]);
        self::assertStringContainsString('typephp_compare_value<true, false>(id, v, get_str(', $match[1]);
        self::assertStringContainsString('typephp_compare_value<false, true>(needle, v, get_str(', $match[1]);
        self::assertStringContainsString('typephp_compare_value<false, false>(id, v, get_str(', $match[1]);
        self::assertStringContainsString('slot == php::undef()', $match[1]);
        self::assertStringContainsString('zend_error(E_WARNING, "Undefined array key', $match[1]);
        self::assertStringContainsString('return Z_TYPE_P(slot) == IS_NULL;', $match[1]);
        foreach (['IS_FALSE', 'IS_TRUE'] as $tag) {
            self::assertStringContainsString('typephp_field_is<(1U << ' . $tag . ')>(', $match[1]);
        }

        self::assertSame(1, preg_match('/php_comparewitheffects\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_compare_value<', $match[1]);
        self::assertStringNotContainsString('typephp_field_is<', $match[1]);

        self::assertSame(1, preg_match('/php_comparenestedread\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringContainsString('typephp_compare_value<false, false>(expected, typephp_copy_nested_property(', $match[1]);
        self::assertSame(1, substr_count($match[1], 'typephp_equals_literal(typephp_copy_nested_property('));
        self::assertStringContainsString('typephp_compare_value<false, false>(get_str(', $match[1]);
        self::assertStringContainsString('typephp_copy_nested_dim(', $match[1]);
        self::assertStringContainsString('typephp_field_is<(1U << IS_ARRAY)>(typephp_copy_nested_dim(', $match[1]);
        self::assertStringContainsString('typephp_field_is<(1U << IS_STRING)>(row, key)', $match[1]);
        self::assertStringContainsString('typephp_cast_field<php::Int>(row, key)', $match[1]);

        self::assertSame(1, preg_match('/php_comparenestedeffects\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_copy_nested_', $match[1]);

        self::assertSame(1, preg_match('/php_pairedfields\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertMatchesRegularExpression(
            '/typephp_snapshot_field\((tmp_var_\d+), row, .*?typephp_snapshot_field\((tmp_var_\d+), other, '
            . '.*?typephp_compare_value<true, true>\(\1, \2\)/s',
            $match[1],
        );
        self::assertSame(10, substr_count($match[1], 'typephp_snapshot_field('));
        self::assertSame(10, substr_count($match[1], 'typephp_release_field('));
        self::assertStringContainsString('std::minus<>{}', $match[1]);
        self::assertStringContainsString('std::greater_equal<>{}', $match[1]);
        self::assertStringContainsString('typephp_test_string<TypePhpStringTest::StartsWith>', $match[1]);
        self::assertStringContainsString('typephp_transform_string<TypePhpStringTransform::Lower>', $match[1]);
        self::assertStringContainsString('typephp_count_field(php::fn::count, typephp_copy_nested_dim(', $match[1]);
    }
}
