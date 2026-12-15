<?php

use TypePhp\CompilerTest;

final class MixedSequenceConsumersTest extends BaseTest
{
    public function testGuardedCallsAndOwnedResults(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/mixed-sequence-consumers.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));
        self::assertSame(1, preg_match('/php_sequenceconsumers\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        foreach (['explode', 'array_keys', 'array_values'] as $name) {
            self::assertStringContainsString('typephp_append_owned_array(out, typephp_mixed_' . $name . '(', $match[1]);
        }
        foreach (['substr', 'explode_item', 'replace', 'implode', 'array_is_list', 'get_class', 'abs'] as $name) {
            self::assertStringContainsString('out.appendValue(typephp_mixed_' . $name . '(', $match[1]);
        }
        foreach (['UpperFirst', 'LowerFirst'] as $op) {
            self::assertStringContainsString('out.appendValue(typephp_transform_string<TypePhpStringTransform::' . $op, $match[1]);
        }
        self::assertStringContainsString('typephp_test_string<TypePhpStringTest::EndsWith>', $match[1]);
        self::assertStringContainsString('typephp_dim_is_string(', $match[1]);
        self::assertSame(2, substr_count($match[1], 'out.appendValue(typephp_field_or('));
        self::assertSame(1, preg_match('/php_sequencefallbacks\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        // A postincrement must stay after explode validation, even if the
        // split itself uses the guarded builtin.
        foreach (['substr', 'explode_item', 'replace', 'implode', 'array_keys', 'array_values', 'abs', 'get_class'] as $name) {
            self::assertStringNotContainsString('typephp_mixed_' . $name . '(', $match[1]);
        }
        self::assertStringNotContainsString('typephp_field_or(', $match[1]);
        self::assertStringNotContainsString('TypePhpStringTest::EndsWith', $match[1]);
    }
}
