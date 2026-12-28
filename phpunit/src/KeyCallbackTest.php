<?php

use TypePhp\CompilerTest;

final class KeyCallbackTest extends BaseTest
{
    public function testKeyChecksUseZendKeySemanticsAndKeepFallbacks(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/key-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_keychecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_dynamickeys\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('zend_symtable_exists(', $safe[1]);
        self::assertStringContainsString('zend_hash_index_exists(', $safe[1]);
        self::assertStringContainsString('_capture = table', $safe[1]);
        self::assertStringContainsString('_capture = field', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
