<?php

use TypePhp\CompilerTest;

final class SliceCallbackTest extends BaseTest
{
    public function testSliceCallbacksShareRangeAndKeepFallbacks(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/slice-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_slicechecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherslices\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(3, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(5, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(5, substr_count($safe[1], 'typephp_detail::sliceRange('));
        self::assertSame(1, substr_count($safe[1], 'typephp_detail::copyPackedRange<false>('));
        self::assertStringContainsString('typephp_detail::reduceIntegers<false>(', $safe[1]);
        self::assertStringContainsString('zend_hash_index_add_new(out.array(), index, copy)', $safe[1]);
        self::assertStringContainsString('_capture = limit', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
