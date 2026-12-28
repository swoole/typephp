<?php

use TypePhp\CompilerTest;

final class HotPathCodegenTest extends \BaseTest
{
    public function testRowArithmeticProbesAndGroupedWritesCaptureOperands(): void
    {
        $code = $this->compileFixture();
        self::assertSame(1, preg_match('/php_hotpathrows\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        $body = $match[1];
        self::assertStringContainsString('php::detail::probeDim(row.unwrap_ptr()', $body);
        self::assertStringContainsString('intMulOverflow(', $body);
        self::assertStringContainsString('intSubOverflow(', $body);
        self::assertStringContainsString('typephp_integer_dim(index.unwrap_ptr())', $body);
        self::assertMatchesRegularExpression(
            '/typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?typephp_update_dim<php::DimUpdate::Add>/s',
            $body,
        );
        self::assertMatchesRegularExpression(
            '/typephp_append_owned_array\(pairs, [^;]*typephp_copy_dim\(row, [^;]*typephp_copy_dim\(row, '
            . '[^;]*;\s*auto \*\w+ = zend_new_array\(2\);.*?ZEND_HASH_FILL_PACKED\(/s',
            $body,
        );

        self::assertSame(1, preg_match('/php_hotpathgroupresult\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_update_dim<', $match[1]);
    }

    public function testComputedIndicesRequirePureNativeOperandsAndDiscardedWrites(): void
    {
        $code = $this->compileFixture();
        self::assertSame(1, preg_match('/php_hotpathindices\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        $body = $match[1];
        self::assertStringContainsString('typephp_read_dim_into(row, rows, ', $body);
        self::assertStringContainsString('typephp_update_dim<php::DimUpdate::Increment>(rows, ', $body);
        self::assertStringContainsString('typephp_update_dim<php::DimUpdate::Subtract>(rows, ', $body);
        self::assertStringContainsString('php::fn::array_key_first(php::Array(row.unwrap_ptr()))', $body);
        self::assertStringContainsString('php::fn::array_key_last(php::Array(row.unwrap_ptr()))', $body);
        self::assertMatchesRegularExpression(
            '/php::copyValue\([^;]*\+[^;]*\)\};.*php::copyValue\(typephp_dim_arithmetic<false>.*typephp_store_dim\(/s',
            $body,
        );
        self::assertStringContainsString('typephp_try_update_index<true>(rows, i, 10L, 2L)', $body);
        // The helper receives the CV by reference and snapshots it after the RHS.
        self::assertStringContainsString(
            'typephp_assign_index(rows, {php::copyValue(typephp_dim_arithmetic<true>(10L, 2L, rows, i))}, i)',
            $body,
        );

        self::assertSame(1, preg_match('/php_hotpatheffectfulindices\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_read_dim_into(', $match[1]);
        self::assertStringNotContainsString('typephp_update_dim<', $match[1]);
        self::assertStringNotContainsString('typephp_try_update_index<', $match[1]);
        self::assertSame(2, substr_count($match[1], 'i++'));
    }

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

        // A literal array offset is read once and the fallback stays lazy.
        self::assertMatchesRegularExpression(
            '/typephp_truthy_dim\(hash, \(get_str\(\d+\)\)\.str\(\), \[&\]\(\) \{ return php::copyValue\(fallback\); \}\)/',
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
