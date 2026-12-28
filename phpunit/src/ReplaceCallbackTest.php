<?php

use TypePhp\CompilerTest;

final class ReplaceCallbackTest extends BaseTest
{
    public function testReplacementCallbacksGuardAllThreeArguments(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/replace-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_replacechecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherreplacements\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(2, substr_count($safe[1], 'typephp_replace_length('));
        // The ordinary fallback can also call typephp_mixed_replace.
        self::assertSame(2, substr_count($safe[1], ').returnValueTo(result);'));
        self::assertStringContainsString('typephp_mixed_replace(', $safe[1]);
        self::assertStringContainsString('_capture = replacement', $safe[1]);
        self::assertStringNotContainsString('typephp_replace_length(', $ordinary[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
