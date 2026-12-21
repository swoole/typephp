<?php

use TypePhp\CompilerTest;

final class ArrayFieldWriteTest extends BaseTest
{
    public function testOnlyDiscardedFieldWritesConsumeTheirSnapshots(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/array-field-write.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));

        self::assertSame(1, preg_match('/php_collectmixedfields\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertSame(2, substr_count($match[1], 'typephp_append_dim('));
        self::assertStringContainsString('typephp_copy_property(row, ', $match[1]);
        self::assertStringContainsString('php::copyValue(typephp_read_dim(row, ', $match[1]);
        self::assertMatchesRegularExpression('/typephp_copy_dim\(row, .*php::copyValue\(key\).*typephp_store_dim\(/s', $match[1]);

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
