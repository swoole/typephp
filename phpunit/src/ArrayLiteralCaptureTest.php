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
        self::assertStringContainsString('php::detail::arrayFromUniqueStringEntries(', $match[1]);
        self::assertStringContainsString('php::detail::StringKeyValueCapture ', $match[1]);
        self::assertStringContainsString(', value }', $match[1]);
        self::assertSame(1, preg_match('/php_numericstringmap\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringContainsString('php::detail::arrayFromStringEntries(', $match[1]);
        foreach (['duplicateStringMap', 'constantStringMap', 'referencedStringMap', 'computedStringMap', 'mixedKeyMap'] as $name) {
            self::assertSame(1, preg_match('/php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
            self::assertStringNotContainsString('arrayFromStringEntries', $match[1]);
            self::assertStringNotContainsString('arrayFromUniqueStringEntries', $match[1]);
        }

        self::assertSame(1, preg_match('/php_capturefields\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertSame(2, substr_count($match[1], 'typephp_copy_property('));
        self::assertStringContainsString('typephp_copy_dim(', $match[1]);
        self::assertStringContainsString('typephp_append_owned_array(out, ', $match[1]);
        self::assertStringNotContainsString('typephp_read_property_cached(', $match[1]);
        self::assertSame(1, preg_match('/php_capturewithcall\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_copy_property(', $match[1]);
    }
}
