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
        $code = file_get_contents($translator->convertFile($file));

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
    }
}
