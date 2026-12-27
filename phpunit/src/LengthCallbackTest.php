<?php

use TypePhp\CompilerTest;

final class LengthCallbackTest extends BaseTest
{
    public function testOnlyGuardedStringLengthsAndIntegerBoundsUseTheLoop(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/length-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_lengthchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_dynamiclengths\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(2, substr_count($safe[1], 'auto accept = '));
        self::assertSame(1, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(2, substr_count($safe[1], '_capture = limit'));
        self::assertStringContainsString('static_cast<php::Int>(Z_STRLEN_P(offset))', $safe[1]);
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
