<?php

use TypePhp\CompilerTest;

final class CompiledLocalExpressionsTest extends BaseTest
{
    public function testLocalValuesAndEffectfulFallbacks(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/compiled-local-expressions.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertMatchesRegularExpression('/limit = [^;]*103L/', $code);
        self::assertStringContainsString('typephp_clone_with_hook(item, ', $code);
        self::assertSame(1, substr_count($code, 'php::detail::arrayFromIntegers('));
        self::assertStringContainsString('php::BuiltinArrayRef(values).arg(), php::BuiltinArrayRef(labels).arg()', $code);
        self::assertMatchesRegularExpression('/php::newObject\([^;]*php::BuiltinArgs\{\{\}, php::VarList\{labels\}/', $code);
        self::assertStringContainsString('typephp_array_op<TypePhpArrayOp::Reset>', $code);
        self::assertSame(1, substr_count($code, 'typephp_substr_replace_length('));
        self::assertStringContainsString('php_replacetext(', $code);
    }
}
