<?php

use TypePhp\CompilerTest;

final class BoundaryCallbackTest extends BaseTest
{
    public function testBoundaryCallbacksPreserveKeyTypesAndFallback(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/boundary-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_boundarychecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherboundaries\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(2, substr_count($safe[1], 'ZEND_HASH_FOREACH_KEY(Z_ARRVAL_P('));
        self::assertSame(2, substr_count($safe[1], 'ZEND_HASH_REVERSE_FOREACH_KEY(Z_ARRVAL_P('));
        self::assertStringContainsString('zend_fetch_dimension_const(', $safe[1]);
        self::assertStringContainsString('php::detail::findDim(table,', $safe[1]);
        self::assertStringContainsString('_capture = target', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
