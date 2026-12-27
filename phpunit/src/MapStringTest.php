<?php

use TypePhp\CompilerTest;

final class MapStringTest extends BaseTest
{
    public function testMapStringChainsUseCheckedSpansAndKeepDynamicCalls(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/map-strings.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_normalizedvalues\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_othertransforms\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(4, substr_count($safe[1], 'project(item, &result)'));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(4, substr_count($safe[1], 'php::detail::StringSpan span{Z_STRVAL_P(field)'));
        self::assertStringContainsString('ZVAL_LONG(result, span.length)', $safe[1]);
        self::assertStringContainsString('zend_str_toupper_copy(ZSTR_VAL(out)', $safe[1]);
        self::assertStringContainsString('zend_str_tolower_copy(ZSTR_VAL(out)', $safe[1]);
        self::assertStringNotContainsString('project(item, &result)', $other[1]);
    }
}
