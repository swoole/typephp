<?php

use TypePhp\CompilerTest;

final class MixedStringConsumersTest extends BaseTest
{
    public function testOnlyProvenFieldAndBuiltinShapesUseGuardedConsumers(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/mixed-string-consumers.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));

        foreach (['Trim', 'Lower', 'Upper'] as $op) {
            self::assertSame(1, substr_count($code, 'typephp_transform_string<TypePhpStringTransform::' . $op . '>'));
        }
        foreach (['PositionFalse', 'PositionZero', 'Contains', 'StartsWith'] as $test) {
            self::assertSame(1, substr_count($code, 'typephp_test_string<TypePhpStringTest::' . $test . '>'));
        }
        self::assertSame(1, substr_count($code, 'typephp_mixed_strlen('));
        self::assertSame(3, substr_count($code, 'typephp_dim_strlen('));
        self::assertMatchesRegularExpression(
            '/typephp_snapshot_field\((tmp_var_\d+), v, get_str\(.*?typephp_snapshot_field\((tmp_var_\d+), v, key\)'
            . '.*?typephp_numeric_field\(\1, \2, std::multiplies<>\{\}\)/s',
            $code,
        );
        self::assertSame(3, substr_count($code, 'typephp_array_key_exists('));
        self::assertStringContainsString('typephp_isset_dim(map, typephp_copy_property(', $code);
        self::assertStringContainsString('typephp_int_dim_or(0L, map, typephp_copy_property(', $code);
        self::assertSame(1, substr_count($code, 'typephp_field_is<(1U << IS_STRING)>('));
        self::assertSame(2, substr_count($code, 'typephp_count_field('));
        self::assertStringContainsString('typephp_append_field(text, ', $code);
        self::assertSame(1, substr_count($code, 'typephp_compare_property<true>'));
        self::assertSame(1, substr_count($code, 'typephp_compare_property<false>'));
        self::assertSame(3, substr_count($code, 'typephp_compare_value<false, false>('));
        self::assertStringNotContainsString('typephp_equals_literal(typephp_copy_dim(', $code);
        self::assertSame(2, substr_count($code, 'typephp_property_string('));
        self::assertSame(1, substr_count($code, 'typephp_dim_string('));
        self::assertStringContainsString('php::tryAppendParts(text,', $code);
        self::assertStringContainsString('out.appendValue(typephp_transform_string', $code);
    }
}
