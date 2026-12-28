<?php

use TypePhp\CompilerTest;

final class StringCallbackTest extends BaseTest
{
    public function testStringPredicatesRequireReplayableReadsAndGuardedNeedles(): void
    {
        if (PHP_VERSION_ID < 80400) {
            self::markTestSkipped('Array queries require PHP 8.4');
        }
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/string-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_stringpredicates\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinarystringchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(4, substr_count($safe[1], 'auto accept = '));
        self::assertSame(3, substr_count($safe[1], 'auto project = '));
        self::assertSame(7, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('Z_TYPE_P(offset) != IS_STRING)) return -1;', $safe[1]);
        self::assertStringContainsString('auto *t = Z_STR_P(offset);', $safe[1]);
        self::assertStringContainsString('php_memnstr(', $safe[1]);
        self::assertStringContainsString('zend_string_starts_with(s, t)', $safe[1]);
        self::assertStringContainsString('ZSTR_LEN(s) >= ZSTR_LEN(t)', $safe[1]);
        self::assertStringContainsString('Z_TYPE_P(row) != IS_STRING) return -1;', $safe[1]);
        self::assertStringContainsString('_capture = suffix', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
