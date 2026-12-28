<?php

use TypePhp\CompilerTest;

final class LookupCallbackTest extends BaseTest
{
    public function testTableLookupsRequirePureKeysAndValueCaptures(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/lookup-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_lookupchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherlookups\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(4, substr_count($safe[1], '_capture = table'));
        self::assertStringContainsString('ZEND_HANDLE_NUMERIC(Z_STR_P(key)', $safe[1]);
        self::assertStringContainsString('php::detail::intMulOverflow(', $safe[1]);
        self::assertStringContainsString('ZVAL_DEREF(bucket)', $safe[1]);
        self::assertStringContainsString('key.unwrap_ptr(), BP_VAR_IS)', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
