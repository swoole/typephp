<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

use PhpParser\ParserFactory;
use TypePhp\Analysis\LocalClosureAnalyzer;
use TypePhp\CompilerTest;

/**
 * @internal
 * @coversNothing
 */
final class LocalClosureParamCollisionTest extends BaseTest
{
    public function testLocalClosureLoweringSkipsParametersAndCompactEscapes(): void
    {
        $code = $this->compileFixture();

        foreach ([
            'php_local_closure_mixed_param',
            'php_local_closure_byref_param',
            'php_local_closure_optional_param',
            'php_local_closure_compact',
            'php_local_closure_aliased_compact',
        ] as $function) {
            $body = $this->extractFunction($code, $function);
            self::assertStringNotContainsString('auto f = [', $body, $function . ' must not emit a shadowing lambda');
            self::assertStringContainsString('f = php::newCompiledClosure(', $body, $function . ' must fall back to Zend Closure');
        }

        $fresh = $this->extractFunction($code, 'php_local_closure_fresh_still_lowers');
        self::assertMatchesRegularExpression('/auto f = \[tmp_var_\d+_capture = x\]\(\) mutable -> php::Var \{/', $fresh);
        self::assertStringNotContainsString('php::newCompiledClosure(', $fresh);
    }

    public function testAnalyzerRejectsExcludedNamesAndNameReaders(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $analyzer = new LocalClosureAnalyzer();

        $stmts = $parser->parse('<?php $f = fn (): int => 1; $g = fn (): int => 2; return $f() + $g();');
        self::assertNotNull($stmts);

        $all = $analyzer->analyze($stmts);
        self::assertSame(['f', 'g'], array_keys($all));

        $withoutF = $analyzer->analyze($stmts, ['f']);
        self::assertSame(['g'], array_keys($withoutF));

        $compactStmts = $parser->parse('<?php $f = fn (): int => 1; $v = $f(); return compact("f", "v");');
        self::assertNotNull($compactStmts);
        self::assertSame([], $analyzer->analyze($compactStmts));

        $aliasedCompactStmts = $parser->parse('<?php $f = fn (): int => 1; $v = $f(); return pack_locals("f", "v");');
        self::assertNotNull($aliasedCompactStmts);
        self::assertSame([], $analyzer->analyze($aliasedCompactStmts, [], ['compact', 'get_defined_vars', 'pack_locals']));
    }

    private function compileFixture(): string
    {
        global $translator;

        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/local-closure-param-collision.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $generated = $compiler->convertFile($source);
        $code = file_get_contents($generated);

        self::assertIsString($code);
        return $code;
    }

    private function extractFunction(string $code, string $name): string
    {
        $pattern = '/^[^\n]*\b' . preg_quote($name, '/') . '\([^)]*\) \{.*?\n\}/ms';
        self::assertMatchesRegularExpression($pattern, $code);
        preg_match($pattern, $code, $matches);
        return $matches[0];
    }
}
