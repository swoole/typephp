<?php

use TypePhp\CompilerTest;

final class HotPathCodegenTest extends \BaseTest
{
    public function testOnlyDiscardedArrayConcatenationsUpdateSlotsDirectly(): void
    {
        $code = $this->compileFixture();
        self::assertSame(1, preg_match('/php_hotpatharrayconcat\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        $body = $match[1];
        self::assertSame(1, substr_count($body, 'typephp_concat_dim<true>('));
        self::assertSame(2, substr_count($body, 'typephp_concat_dim('));
        self::assertSame(2, substr_count($body, 'php::concat('));
        self::assertMatchesRegularExpression('/php::copyValue\(suffix\).*?php::copyValue\(key\).*?typephp_concat_dim\(/s', $body);
    }

    public function testKnownArrayStatementWritesAvoidResultTemporaries(): void
    {
        $code = $this->compileFixture();

        self::assertStringContainsString('typephp_assign_integer_index(items, 0L, value);', $code);
        self::assertStringContainsString('items.appendValue(value);', $code);
        self::assertStringContainsString('typephp_update_dim<php::DimUpdate::Add>(items, 0L, value);', $code);
        self::assertStringContainsString('items.item(0L, true) += php::toInt(other.get(0L));', $code);
        self::assertStringContainsString('items.item(2L, true) = php::toInt(other.get(0L));', $code);
        // Value-producing compound writes must also retain array buckets:
        // offsetSet() would replace an existing referenced element.
        self::assertStringNotContainsString('items.offsetSet(', $code);
    }

    public function testCounterUpdatesRequireSimpleOperandsAndADiscardedResult(): void
    {
        $code = $this->compileFixture();
        self::assertSame(1, preg_match('/php_hotpathcounters\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        $body = $match[1];
        self::assertSame(6, substr_count($body, 'typephp_update_dim<'));
        self::assertSame(2, substr_count($body, 'typephp_update_dim<php::DimUpdate::Increment>(values, key)'));
        self::assertSame(2, substr_count($body, 'typephp_update_dim<php::DimUpdate::Decrement>'));
        self::assertStringContainsString('typephp_update_dim<php::DimUpdate::Add>(values, key, step)', $body);
        self::assertStringContainsString('typephp_update_dim<php::DimUpdate::Subtract>(values, get_str(', $body);
        self::assertStringContainsString('values.item(key, true)++', $body);
        self::assertStringContainsString('++values.item(key, true)', $body);
        self::assertSame(1, substr_count($body, 'step++'));
        self::assertSame(1, substr_count($body, 'php_hotpathtrace('));
    }

    public function testKnownArrayAppendFallbackAvoidsDynamicDispatch(): void
    {
        $code = $this->compileFixture();

        self::assertStringNotContainsString('items.offsetSet(php::null,', $code);
        self::assertMatchesRegularExpression('/items\.append\(tmp_var_\d+\)/', $code);
    }

    public function testSafeTwoOperandConcatAndExactStringArgumentStayUnboxed(): void
    {
        $code = $this->compileFixture();

        self::assertMatchesRegularExpression(
            '/php::concatParts\(\{&\(get_str\(\d+\)\), limit\}\)/',
            $code,
        );
        self::assertMatchesRegularExpression(
            '/(tmp_var_\d+) = php_hotpathtrace\([^\n]+\);\s*(tmp_var_\d+) = php_hotpathtrace\([^\n]+\);\s*php::assignConcat\(ordered, \1, \2\);/',
            $code,
        );
        self::assertStringNotContainsString('php::fn::strlen(php::toString(php::concat(', $code);
    }

    public function testNativePostDecrementConditionUsesNativeTemporary(): void
    {
        $code = $this->compileFixture();

        self::assertMatchesRegularExpression('/php::Int (tmp_var_\d+) = 0;[\s\S]*?\\1 = php::toInt\(limit--\);/', $code);
        self::assertDoesNotMatchRegularExpression('/php::Var (tmp_var_\d+);[\s\S]*?\\1 = limit--;/', $code);
    }

    public function testTypedReadsAndSimpleShorthandTernariesUseFastPaths(): void
    {
        $code = $this->compileFixture();

        self::assertMatchesRegularExpression(
            '/typephp_read_array_string\(hash, \(get_str\(\d+\)\)\.str\(\)\)/',
            $code,
        );
        self::assertStringContainsString('str.offsetGet(0L)', $code);
        self::assertStringNotContainsString('php::notEmpty(hash, {},', $code);
        self::assertStringNotContainsString('php::notEmpty(flag, {},', $code);
        self::assertStringContainsString('php::toBool(hash)', $code);
        self::assertStringContainsString('php::toBool(flag)', $code);

        // Compound receivers retain the evaluate-once chain implementation.
        self::assertMatchesRegularExpression(
            '/php::notEmpty\(hash, \{\{php::ArrayDimFetch, php::Var\(get_str\(\d+\)\)\}\}, tmp_var_\d+\)/',
            $code,
        );
    }

    private function compileFixture(): string
    {
        global $translator;

        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/hot-path-codegen.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $generated = $compiler->convertFile($source);
        $code = file_get_contents($generated);

        self::assertIsString($code);
        return $code;
    }
}
