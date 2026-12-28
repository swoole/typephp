<?php

use TypePhp\CompilerTest;

final class RowShapeTest extends BaseTest
{
    public function testLoopProjectionsAndDirectReads(): void
    {
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-shapes.php';
        $compiler->addFiles([$file]);
        $compiler->prepareFile($file);
        $code = file_get_contents($compiler->convertFile($file));
        self::assertSame(1, preg_match('/php_rowshapes\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinaryrowshapes\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'chunk = zend_new_array('));
        self::assertSame(2, substr_count($safe[1], 'zend_symtable_update(out.array()'));
        self::assertSame(1, substr_count($safe[1], 'ZEND_HANDLE_NUMERIC('));
        self::assertStringContainsString('index < 0 || index >= size', $safe[1]);
        self::assertStringContainsString('std::max<php::Int>', $safe[1]);
        self::assertStringNotContainsString('chunk = zend_new_array(', $ordinary[1]);
        self::assertStringNotContainsString('zend_symtable_update(out.array()', $ordinary[1]);
    }
}
