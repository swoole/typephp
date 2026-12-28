<?php

use TypePhp\CompilerTest;

final class KeySetCallbackTest extends BaseTest
{
    public function testKeySetCallbacksKeepLeftValuesAndGuardCaptures(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/key-set-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_keysetchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherkeysets\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(3, substr_count($safe[1], 'auto project = '));
        self::assertSame(2, substr_count($safe[1], 'auto accept = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(6, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('if (!present) continue;', $safe[1]);
        self::assertStringContainsString('if (present) continue;', $safe[1]);
        self::assertStringContainsString('php::fn::detail::copyArrayEntry(value)', $safe[1]);
        self::assertStringContainsString('zend_hash_index_exists(b, pos)', $safe[1]);
        self::assertStringContainsString('_capture.unwrap_ptr()', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
