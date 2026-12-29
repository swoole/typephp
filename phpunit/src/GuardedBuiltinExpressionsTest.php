<?php

use TypePhp\CompilerTest;

final class GuardedBuiltinExpressionsTest extends BaseTest
{
    public function testCompiledExpressionsAndRuntimeGuards(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/guarded-builtin-expressions.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $generated = file_get_contents($translator->convertFile($file));
        [$code, $collections] = explode('void php_guardedcollectionqueries(', $generated, 2);

        self::assertStringContainsString('service.ce() == ', $code);
        self::assertStringContainsString('php::callStaticMethod(service, ', $code);
        self::assertSame(2, substr_count($code, 'typephp_enum_from<true>('));
        self::assertSame(1, substr_count($code, 'typephp_nullable_enum_field('));
        self::assertStringContainsString('typephp_array_merge(', $code);
        self::assertStringNotContainsString('appendUnpacked(', $code);
        self::assertSame(2, substr_count($code, 'typephp_mixed_strlen('));
        self::assertStringContainsString('typephp_sprintf(', $code);
        self::assertSame(1, substr_count($code, 'typephp_try_update_reference<'));
        self::assertStringContainsString('typephp_try_update_reference<php::detail::intMulOverflow>', $code);

        [$fast, $ordinary] = explode('void php_ordinarycollectionqueries(', $collections, 2);
        self::assertStringContainsString('php::callBuiltinMethod(stack, ', $fast);
        self::assertStringContainsString('php::linkedListSize<true>(stack, ', $fast);
        self::assertStringContainsString('php::newStdClass(', $fast);
        self::assertStringContainsString('map.offsetGet(key)', $fast);
        self::assertStringContainsString('php::fn::strlen(', $fast);
        self::assertStringNotContainsString('typephp_call_cached(', $fast);
        self::assertStringContainsString('typephp_call_cached(', $ordinary);
        self::assertSame(2, substr_count($fast, 'typephp_strtok('));
        self::assertMatchesRegularExpression('/php::detail::keysForIntegerValue\(rows, 1L+, false\)/', $fast);
        self::assertSame(2, substr_count($fast, 'php::detail::keysForIntegerValue('));
        foreach ([
            'php::detail::sumColumn(', 'php::detail::countFilteredIntegers(', 'typephp_strtok(',
            'php::detail::reduceIntegers(', 'php::detail::keysForIntegerValue(', 'typephp_substr_replace_length(',
        ] as $helper) {
            self::assertStringContainsString($helper, $fast);
            self::assertStringNotContainsString($helper, $ordinary);
        }
    }
}
