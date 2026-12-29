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

        $selective = $this->extractFunction($code, 'php_local_closure_selective_compact');
        self::assertStringContainsString('auto f = [', $selective);
        self::assertStringContainsString('_php__var__class = php::newCompiledClosure(', $selective);
        self::assertStringContainsString('php::Var(_php__var__class)', $selective);
    }

    public function testLoopReferenceCapturesRequireStableBindings(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $analyzer = new LocalClosureAnalyzer();
        $loop = '<?php for ($i = 0; $i < 3; ++$i) { $a = [3]; '
            . '$f = function () use (&$a): int { return $a[0]; }; $f(); }';
        self::assertSame(['f'], array_keys($analyzer->analyze($parser->parse($loop))));
        foreach (['unset($a);', '$a = &$other;', 'foreach ($rows as &$a) {}', 'return $f;'] as $tail) {
            self::assertSame([], $analyzer->analyze($parser->parse($loop . $tail)), $tail);
        }
        $value = str_replace('&$a', '$a', $loop);
        self::assertSame(['f'], array_keys($analyzer->analyze($parser->parse($value))));
        self::assertSame([], $analyzer->analyze($parser->parse($value . 'return $f;')));
        self::assertSame([], $analyzer->analyze($parser->parse(str_replace('use ($a)', 'use ($a, $b)', $value))));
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

    public function testCompactReadsOnlySurvivingLiteralNames(): void
    {
        $parser = (new ParserFactory())->createForHostVersion();
        $analyzer = new LocalClosureAnalyzer(['pack_locals' => 'Compact', 'locals' => 'get_defined_vars']);
        $prefix = '<?php $f = fn() => 1; $g = fn() => 2; $v = $f() + $g(); return ';
        foreach ([
            'compact("v")' => ['f', 'g'],
            'PACK_LOCALS("g")' => ['f'],
            '\pack_locals("g")' => ['f', 'g'],
            '\COMPACT("f", ["v"])' => ['g'],
            'compact(["key" => "g", "key" => [["f"]]])' => ['g'],
            'compact(["F", [], "g"])' => ['f'],
            'compact($names)' => [],
            'compact(...$names)' => [],
            'get_defined_vars()' => [],
            'locals()' => [],
        ] as $call => $expected) {
            $statements = $parser->parse($prefix . $call . ';');
            self::assertNotNull($statements);
            self::assertSame($expected, array_keys($analyzer->analyze($statements)), $call);
        }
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
