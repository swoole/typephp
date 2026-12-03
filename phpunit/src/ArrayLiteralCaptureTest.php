<?php

use TypePhp\CompilerTest;

final class ArrayLiteralCaptureTest extends BaseTest
{
    public function testOnlyUniqueLiteralStringKeysUseCapturedEntries(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/array-literal-capture.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));
        self::assertSame(1, preg_match('/php_capturedstringmap\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringContainsString('php::detail::arrayFromStringEntries(', $match[1]);
        self::assertStringContainsString('php::detail::StringKeyValueCapture ', $match[1]);
        self::assertStringContainsString(', value }', $match[1]);
        foreach (['duplicateStringMap', 'constantStringMap', 'referencedStringMap', 'computedStringMap', 'mixedKeyMap'] as $name) {
            self::assertSame(1, preg_match('/php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
            self::assertStringNotContainsString('arrayFromStringEntries', $match[1]);
        }
    }
}
