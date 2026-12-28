<?php

use TypePhp\CompilerTest;

final class MergeCallbackTest extends BaseTest
{
    public function testMergeCallbacksGuardBothOperandsAndRespectNumericKeys(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/merge-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_mergechecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_othermerges\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(3, substr_count($safe[1], 'auto project = '));
        self::assertSame(2, substr_count($safe[1], 'auto accept = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(6, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('php::fn::detail::mergeArrayPair(', $safe[1]);
        self::assertStringContainsString('zend_hash_merge(out.array(), second, zval_add_ref, true)', $safe[1]);
        self::assertStringContainsString('php_array_merge(out, first)', $safe[1]);
        self::assertStringContainsString('zend_hash_index_exists(b, pos)', $safe[1]);
        self::assertStringContainsString('if (key || seen++ != ', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
