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
final class ArrowFunctionAfterStatementsTest extends BaseTest
{
    public function testArrowFunctionBodiesEmitAfterStatementsBeforeReturning(): void
    {
        $code = $this->compileFixture();

        $compiledPostInc = $this->extractFunction($code, 'php_arrow_after_compiled_post_inc');
        self::assertMatchesRegularExpression(
            '/tmp_var_0 = typephp_read_property_cached\(box,.*?\);\s*tmp_var_1 = \(tmp_var_0\);\s*typephp_write_property_cached\(box,.*?tmp_var_0 \+ 1.*?;\s*tmp_var_2 = tmp_var_1;/s',
            $compiledPostInc,
        );

        $localPostInc = $this->extractFunction($code, 'php_arrow_after_local_post_inc');
        self::assertStringContainsString('auto inc = [', $localPostInc);
        self::assertMatchesRegularExpression(
            '/tmp_var_0 = typephp_read_property_cached\(box,.*?\);\s*tmp_var_1 = \(tmp_var_0\);\s*typephp_write_property_cached\(box,.*?tmp_var_0 \+ 1.*?;\s*tmp_var_2 = tmp_var_1;/s',
            $localPostInc,
        );

        $suppressVar = $this->extractFunction($code, 'php_arrow_after_error_suppress_var');
        self::assertMatchesRegularExpression(
            '/auto tmp_var_0 = EG\(error_reporting\);\s*php::call\([^;]+\{E_FATAL_ERRORS\}\);\s*tmp_var_1 = \(typephp_read_array_string\(items, [^;]+\)\);\s*php::call\([^;]+\{tmp_var_0\}\);\s*return tmp_var_1;/s',
            $suppressVar,
        );

        $suppressChecked = $this->extractFunction($code, 'php_arrow_after_error_suppress_checked');
        self::assertMatchesRegularExpression(
            '/auto tmp_var_0 = EG\(error_reporting\);\s*php::call\([^;]+\{E_FATAL_ERRORS\}\);\s*tmp_var_1 = \(typephp_read_array_string\(items, [^;]+\)\);\s*php::call\([^;]+\{tmp_var_0\}\);\s*tmp_var_2 = tmp_var_1;\s*if \(UNEXPECTED\(!\(tmp_var_2\.isInt\(\)\)\)\)/s',
            $suppressChecked,
        );

        $suppressScalar = $this->extractFunction($code, 'php_arrow_after_error_suppress_scalar');
        self::assertMatchesRegularExpression(
            '/auto tmp_var_0 = EG\(error_reporting\);\s*php::call\([^;]+\{E_FATAL_ERRORS\}\);\s*tmp_var_1 = \(php::fn::intdiv\(x, 2L+\)\);\s*php::call\([^;]+\{tmp_var_0\}\);\s*return tmp_var_1;/s',
            $suppressScalar,
        );

        $suppressVoid = $this->extractFunction($code, 'php_arrow_after_error_suppress_void');
        self::assertMatchesRegularExpression(
            '/auto tmp_var_0 = EG\(error_reporting\);\s*php::call\([^;]+\{E_FATAL_ERRORS\}\);\s*php_arrow_after_noop\(\);\s*php::call\([^;]+\{tmp_var_0\}\);\s*return php::null;/s',
            $suppressVoid,
        );

        $refBridge = $this->extractFunction($code, 'php_arrow_after_ref_bridge');
        self::assertMatchesRegularExpression(
            '/php::RefWrap<php::Int> tmp_var_1\(tmp_var_0\);\s*tmp_var_2 = \(php_arrow_after_inc_ref\(tmp_var_1\.typed\(\)\)\);\s*tmp_var_1\.commit\(\);\s*return tmp_var_2;/s',
            $refBridge,
        );
    }

    private function compileFixture(): string
    {
        global $translator;

        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/arrow-function-after-statements.php';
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
