<?php

final class GuardedLookupPathsTest extends BaseTest
{
    public function testOnlyPureLookupsAndCurrentKeyDeletionCanBypassOrdinaryExecution(): void
    {
        global $translator;
        $this->compile('guarded-lookup-paths.php');
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/guarded-lookup-paths.php';
        $code = file_get_contents($translator->getCppFile($file));
        self::assertStringContainsString('typephp_integer_binary<php::detail::intMulOverflow>', $code);
        self::assertSame(1, substr_count($code, '__initialized ? php::detail::probeDim('));
        self::assertStringContainsString('php_changestatictable(', $code);
        self::assertSame(1, substr_count($code, 'typephp_integer_property_callback<false>'));
        self::assertSame(1, substr_count($code, 'typephp_try_erase_current('));
    }
}
