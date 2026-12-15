<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

use TypePhp\CompilerTest;

/**
 * @internal
 * @coversNothing
 */
final class ArrowFunctionCaptureScopeTest extends BaseTest
{
    public function testArrowFunctionCapturesRespectLexicalScopesAndStaticGlobalBindings(): void
    {
        $code = $this->compileFixture();

        $captureStatic = $this->extractFunction($code, 'php_arrow_scope_capture_static');
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_0, { counter }, {}, nullptr)', $captureStatic);

        $localStatic = $this->extractFunction($code, 'php_arrow_scope_local_static');
        self::assertStringNotContainsString('auto fn = [', $localStatic);
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_0, { counter }, {}, nullptr)', $localStatic);

        $captureGlobal = $this->extractFunction($code, 'php_arrow_scope_capture_global');
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_0, { arrowScopeGlobal }, {}, nullptr)', $captureGlobal);

        $nestedClosureShadow = $this->extractFunction($code, 'php_arrow_scope_nested_closure_shadow');
        self::assertSame(2, substr_count($nestedClosureShadow, 'php::checkUnboundCompiledClosure(execute_data);'));
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_0, {  }, {}, nullptr)', $nestedClosureShadow);

        $nestedClosureUse = $this->extractFunction($code, 'php_arrow_scope_nested_closure_use');
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_0, { outer }, {}, nullptr)', $nestedClosureUse);
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_1, { param, outer }, {}, nullptr)', $nestedClosureUse);

        $nestedArrowShadow = $this->extractFunction($code, 'php_arrow_scope_nested_arrow_shadow');
        self::assertSame(2, substr_count($nestedArrowShadow, 'php::checkUnboundCompiledClosure(execute_data);'));
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_0, {  }, {}, nullptr)', $nestedArrowShadow);

        $nestedArrowCapture = $this->extractFunction($code, 'php_arrow_scope_nested_arrow_capture');
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_0, { outer }, {}, nullptr)', $nestedArrowCapture);
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_1, { left, outer }, {}, nullptr)', $nestedArrowCapture);

        $anonClassShadow = $this->extractFunction($code, 'php_arrow_scope_anon_class_shadow');
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_0, { arg }, {}, nullptr)', $anonClassShadow);

        $superglobal = $this->extractFunction($code, 'php_arrow_scope_superglobal');
        self::assertStringContainsString('php::checkUnboundCompiledClosure(execute_data);', $superglobal);
        self::assertStringContainsString('php::newCompiledClosure(tmp_var_0, {  }, {}, nullptr)', $superglobal);
    }

    public function testNestedHandlersDoNotEncloseOtherClosureBodies(): void
    {
        $code = $this->extractFunction($this->compileFixture(), 'php_arrow_scope_layered');
        self::assertSame(3, substr_count($code, 'static const php::CompiledClosureSignature'));
        self::assertSame(3, substr_count($code, 'php::newCompiledClosure('));
        self::assertStringNotContainsString('auto result_ = [&]', $code);

        // Each handler must finish before another starts, regardless of the
        // naming or ordering of the generated body functions.
        $handlers = explode('[](INTERNAL_FUNCTION_PARAMETERS)', $code);
        self::assertCount(4, $handlers);
        foreach (array_slice($handlers, 1) as $handler) {
            self::assertStringContainsString('php::ClosureStrictTypes::Enabled', $handler);
        }
    }

    public function testDynamicVariableInsideArrowFunctionReportsCompileError(): void
    {
        $dir = sys_get_temp_dir() . '/typephp-arrow-dynamic-var-' . bin2hex(random_bytes(8));
        mkdir($dir, 0777, true);
        $source = $dir . '/program.php';
        file_put_contents($source, "<?php\nfunction bad(string \$k): Closure {\n    return fn () => \$\$k;\n}\n");

        try {
            global $translator;
            $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
            $translator = $compiler;
            $compiler->addFiles([$source]);
            $compiler->prepareFile($source);

            try {
                $compiler->convertFile($source);
                self::fail('Expected unsupported variable-variable diagnostic');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('The `$$` syntax is not supported', $exception->getMessage());
            }
        } finally {
            @unlink($source);
            @rmdir($dir);
        }
    }

    private function compileFixture(): string
    {
        global $translator;

        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/arrow-function-capture-scope.php';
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
