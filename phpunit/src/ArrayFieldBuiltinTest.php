<?php

use TypePhp\CompilerTest;

final class ArrayFieldBuiltinTest extends BaseTest
{
    public function testArrayFieldGuardsRequireStableArguments(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/array-fields.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_listfields\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_otherlists\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['Z_TYPE_P(field) <= IS_NULL', 'intAddOverflow(', 'intMulOverflow(',
                  'zend_symtable_exists(table', 'php::Array(field)', 'zend_hash_exists(table',
                  'zend_is_identical(needle, item)', 'ZEND_HASH_FOREACH_KEY_VAL('] as $fragment) {
            self::assertStringContainsString($fragment, $fast[1]);
            self::assertStringNotContainsString($fragment, $slow[1]);
        }
        self::assertStringContainsString('return fallback()', $fast[1]);
        self::assertStringContainsString('php::call(', $fast[1]);
        self::assertSame(4, substr_count($slow[1], 'php_nextkey('));
    }
}
