<?php

use TypePhp\CompilerTest;

final class ArrayFieldWriteTest extends BaseTest
{
    public function testLocalReadsRequireASimpleReceiverAndDiscardedResult(): void
    {
        $code = $this->compileFields();
        self::assertSame(1, preg_match('/php_readlocalfields\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringContainsString('typephp_assign_field(name, typephp_copy_property(row, ', $match[1]);
        self::assertStringContainsString('typephp_read_dim_into(value, row, key)', $match[1]);
        self::assertStringContainsString('typephp_read_dim_into(item, items, key)', $match[1]);

        self::assertSame(1, preg_match('/php_localfieldfallbacks\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_assign_field(', $match[1]);
        self::assertStringNotContainsString('typephp_read_dim_into(', $match[1]);
    }

    private function compileFields(): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/array-field-write.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    public function testOnlyDiscardedFieldWritesConsumeTheirSnapshots(): void
    {
        $code = $this->compileFields();
        self::assertSame(1, preg_match('/php_collectmixedfields\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertSame(2, substr_count($match[1], 'typephp_append_dim('));
        self::assertStringContainsString('typephp_copy_property(row, ', $match[1]);
        self::assertMatchesRegularExpression(
            '/typephp_detail::copyOffsetOperand\(row, 0L\).*?typephp_append_dim\(/s',
            $match[1],
        );
        self::assertMatchesRegularExpression('/typephp_detail::copyOffsetOperand\(row, .*php::copyValue\(key\).*typephp_store_dim\(/s', $match[1]);

        self::assertSame(1, preg_match('/php_returnedfieldwrite\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_append_dim(', $match[1]);

        self::assertSame(1, preg_match('/php_collectnestedfields\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertSame(2, substr_count($match[1], 'typephp_copy_nested_property('));
        self::assertSame(2, substr_count($match[1], 'typephp_copy_nested_dim('));
        self::assertSame(2, substr_count($match[1], 'typephp_assign_field('));
        self::assertSame(1, preg_match('/php_nestedfieldfallbacks\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_copy_nested_', $match[1]);
    }
}
