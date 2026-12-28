<?php

use TypePhp\CompilerTest;

final class SplitSizeCallbackTest extends BaseTest
{
    public function testSplitSizesRequireSafeOffsetsAndLiteralArguments(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/split-size-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_splitsizechecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_othersplitsizes\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(3, substr_count($safe[1], '[](std::string_view bytes, const php::Str &sep)'));
        self::assertStringContainsString('auto rest = bytes;', $safe[1]);
        self::assertStringContainsString('return php::Int(2);', $safe[1]);
        self::assertStringContainsString('return bytes.size();', $safe[1]);
        self::assertStringContainsString('php::fn::explodeCount(', $safe[1]);
        self::assertStringContainsString('bytes.remove_prefix(', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
