<?php

use TypePhp\CompilerTest;

final class SplitCallbackTest extends BaseTest
{
    public function testSplitCallbacksOnlyScanSafeLiteralOffsets(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/split-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_splitchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_othersplits\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(4, substr_count($safe[1], '[](std::string_view bytes, const php::Str &sep)'));
        self::assertStringContainsString('auto rest = bytes;', $safe[1]);
        self::assertStringContainsString('bytes.empty() || bytes == "0"', $safe[1]);
        self::assertStringContainsString('bytes.remove_prefix(', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
