<?php

use TypePhp\CompilerTest;

final class CapturedCallbackTest extends BaseTest
{
    public function testPredicatesOnlyCaptureFixedStorageOuterLocals(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Requires the PHP 8.4 array query functions');
        }
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/captured-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_capturedpredicates\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_unsafepredicates\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(5, substr_count($safe[1], 'auto accept = [&]'));
        self::assertSame(5, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(3, substr_count($safe[1], '_capture = source'));
        self::assertStringContainsString('zend_string_starts_with(s, t)', $safe[1]);
        self::assertStringContainsString('php_memnstr(', $safe[1]);
        self::assertStringContainsString('Undefined array key', $safe[1]);
        self::assertStringNotContainsString('auto accept =', $other[1]);
    }
}
