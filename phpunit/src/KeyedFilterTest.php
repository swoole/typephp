<?php

use TypePhp\CompilerTest;

final class KeyedFilterTest extends BaseTest
{
    public function testKeyModeAndParameterBindingsMustBeKnown(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/keyed-filters.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_keyedpredicates\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinaryfilters\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(4, substr_count($safe[1], 'accept(item, &offset)'));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('if (!key) { valid = false; break; }', $safe[1]);
        self::assertStringContainsString('if (key) { valid = false; break; }', $safe[1]);
        self::assertStringContainsString('Z_TYPE_P(row) != IS_LONG', $safe[1]);
        self::assertStringContainsString('Z_TYPE_P(offset) != IS_STRING', $safe[1]);
        self::assertStringContainsString('_capture = prefix', $safe[1]);
        self::assertStringNotContainsString('_capture = k', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
    }
}
