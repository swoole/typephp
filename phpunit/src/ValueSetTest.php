<?php

use TypePhp\CompilerTest;

final class ValueSetTest extends BaseTest
{
    public function testValueSetsAndLiteralLookups(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/value-sets.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_buildsets\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_othersets\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(3, substr_count($safe[1], 'struct SetKey'));
        self::assertStringContainsString('php::detail::lookupWritableDim(', $safe[1]);
        self::assertStringContainsString('ZEND_HANDLE_NUMERIC(', $safe[1]);
        self::assertStringContainsString('zend_string_equals(', $safe[1]);
        self::assertStringContainsString('++hits;', $safe[1]);
        self::assertStringContainsString('ZEND_HASH_FOREACH_KEY_VAL(', $safe[1]);
        self::assertStringContainsString('php::callArray(', $safe[1]);
        self::assertStringNotContainsString('struct SetKey', $ordinary[1]);
        self::assertStringNotContainsString('++hits;', $ordinary[1]);
        self::assertStringNotContainsString('ZEND_HASH_FOREACH_KEY_VAL(', $ordinary[1]);
    }
}
