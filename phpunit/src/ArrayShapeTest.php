<?php

use TypePhp\CompilerTest;

final class ArrayShapeTest extends BaseTest
{
    public function testArrayProducingCallbacksAndSizeConsumers(): void
    {
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/array-shapes.php';
        $compiler->addFiles([$file]);
        $compiler->prepareFile($file);
        $code = file_get_contents($compiler->convertFile($file));
        self::assertSame(1, preg_match('/php_shapedrows\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinaryshapes\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(4, substr_count($safe[1], 'auto project = '));
        self::assertSame(2, substr_count($safe[1], 'auto accept = '));
        self::assertSame(1, substr_count($safe[1], 'chunk = zend_new_array('));
        self::assertSame(2, substr_count($safe[1], 'zend_symtable_update(out.array()'));
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
