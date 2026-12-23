<?php

use TypePhp\CompilerTest;

final class GuardedCallBoundaryTest extends BaseTest
{
    public function testDynamicCallsKeepTheZendExceptionBoundary(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/guarded-call-boundaries.php';
        $translator->addFiles([$source]);
        $translator->prepareFile($source);
        $code = file_get_contents($translator->convertFile($source));

        self::assertSame(1, substr_count($code, 'typephp_throw_to_catch('));
        self::assertStringContainsString('typephp_throw_to_catch(typephp_exception_failleaf())', $code);
        self::assertStringContainsString('php::throwException(typephp_exception_failleaf())', $code);
        self::assertMatchesRegularExpression(
            '/ZEND_FUNCTION\(failleaf\) \{\s+PHPX_TRY \{[^}]*php_failleaf\(\);[^}]*\} PHPX_CATCH\(zend_object \*/',
            $code,
        );
        self::assertSame(1, substr_count($code, 'typephp_call_packed<'));
        self::assertStringContainsString('typephp_call_packed<php_scalarleaf>', $code);
        self::assertSame(1, substr_count($code, 'zend_string_equals(fn.str(), '));
        self::assertStringContainsString('? php::Var(php_typedleaf(', $code);
        self::assertStringNotContainsString('? php::Var(php_failleaf(', $code);
    }
}
