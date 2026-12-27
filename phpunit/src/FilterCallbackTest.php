<?php

use TypePhp\CompilerTest;

final class FilterCallbackTest extends BaseTest
{
    public function testOnlyPureRowPredicatesCanBypassTheCallback(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/filter-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_filteritems\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_dynamicfilters\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(3, substr_count($safe[1], 'const int keep = accept(item)'));
        self::assertSame(3, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('Z_TYPE_P(subject) != IS_FALSE', $safe[1]);
        self::assertStringContainsString('if (match)', $safe[1]);
        self::assertStringContainsString('if (!match)', $safe[1]);
        self::assertStringContainsString('zend_hash_index_add_new(filtered.array()', $safe[1]);
        self::assertStringNotContainsString('const int keep = accept(item)', $other[1]);
    }
}
