<?php

use TypePhp\CompilerTest;

final class LoopClassArrayOperationsTest extends BaseTest
{
    public function testGuardedOperationsAndFallbacks(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/loop-class-array-operations.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(2, substr_count($code, 'typephp_reflect_declared_class('));
        self::assertStringContainsString('php::callBuiltinMethod(reflection, ', $code);
        self::assertStringContainsString('typephp_class_relation<false>', $code);
        self::assertSame(1, substr_count($code, 'typephp_class_relation<true>'));
        self::assertStringContainsString('typephp_method_count(', $code);
        self::assertSame(1, substr_count($code, 'typephp_class_list_count<false>'));
        self::assertSame(1, substr_count($code, 'typephp_class_list_count<true>'));
        self::assertSame(1, substr_count($code, 'typephp_object_vars_count('));
        self::assertSame(1, substr_count($code, 'typephp_strpbrk_length('));
        self::assertStringContainsString('typephp_store_nested_index(', $code);
        self::assertSame(1, substr_count($code, 'typephp_recursive_arrays<false>'));
        self::assertSame(1, substr_count($code, 'typephp_recursive_arrays<true>'));
        self::assertStringContainsString('typephp_array_combine(', $code);
        self::assertStringContainsString('typephp_probe_integer_dim(merged, ', $code);
        self::assertStringContainsString('typephp_probe_integer_dim(replaced, ', $code);
        self::assertStringContainsString('TypePhpTraitCountCache ', $code);
        self::assertSame(1, substr_count($code, 'typephp_class_method_exists('));
        self::assertSame(1, substr_count($code, 'typephp_callable_method('));
        self::assertStringContainsString('php::fn::is_callable(', $code);
        self::assertStringContainsString('php::concatAffixes("ababab", ', $code);
        self::assertStringContainsString('php::concatAffixes("a:2:{', $code);
        self::assertSame(1, substr_count($code, 'php::fn::serialize('));
    }
}
