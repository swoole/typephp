<?php

use TypePhp\CompilerTest;

final class MapCaptureTest extends BaseTest
{
    public function testTypedCapturesAreBoundOnceOutsideTheProjection(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/map-captures.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_capturedmaps\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinarymaps\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(5, substr_count($safe[1], 'auto project = [&]'));
        self::assertSame(5, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(2, substr_count($safe[1], '_capture = row'));
        self::assertSame(4, substr_count($safe[1], '_capture = key'));
        self::assertSame(2, substr_count($safe[1], '_capture = source'));
        self::assertStringContainsString('php::detail::intMulOverflow(', $safe[1]);
        self::assertStringContainsString('(std::min<php::Int>)', $safe[1]);
        self::assertStringContainsString('(std::max<php::Int>)', $safe[1]);
        self::assertStringContainsString('_capture.isString()', $safe[1]);
        self::assertStringNotContainsString('_capture = v', $other[1]);
        self::assertSame(1, substr_count($other[1], 'project(item, &result)'));
    }
}
