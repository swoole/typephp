<?php

use TypePhp\CompilerTest;

final class BuiltinDispatchTest extends BaseTest
{
    public function testDirectHandlersRequireResolvedPositionalValueArguments(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/builtin-dispatch.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));

        $direct = $this->body($code, 'directbuiltins');
        self::assertSame(6, substr_count($direct, 'php::BuiltinArgs{'));
        self::assertStringContainsString('php::VarList{}', $direct);
        self::assertStringContainsString('php::callString(', $direct);
        self::assertStringContainsString('php::callArray(', $direct);
        self::assertStringContainsString('php::call(', $direct);
        self::assertStringContainsString('php::BuiltinArgs{', $this->body($code, 'lastquickslot'));
        self::assertStringContainsString('php::BuiltinArgs{', $this->body($code, 'dispatch__imported'));
        self::assertStringNotContainsString('php::BuiltinArgs{', $this->body($code, 'dispatch__fallback'));
        $other = $this->body($code, 'othercalls');
        self::assertStringNotContainsString('php::BuiltinArgs{', $other);
        self::assertStringContainsString('appendUnpacked(', $other);
        self::assertStringContainsString('typephp_call_cached(', $other);
        self::assertStringContainsString('php::RefWrap<', $other);

        $lookups = $this->body($code, 'directclasslookups');
        self::assertSame(2, substr_count($lookups, 'typephp_class_exists('));
        self::assertStringContainsString('TypePhpClassNameCache ', $lookups);
        $ordinary = $this->body($code, 'ordinaryclasslookups');
        foreach (['typephp_reflect_class(', 'php::callBuiltinMethod(', 'typephp_array_replace(', '.length()'] as $op) {
            self::assertStringContainsString($op, $lookups);
            self::assertStringNotContainsString($op, $ordinary);
        }
        self::assertStringNotContainsString('.length()', $this->body($code, 'dispatch__shadowable'));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . $name . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }
}
