<?php

use TypePhp\CompilerTest;

final class MembershipCallbackTest extends BaseTest
{
    public function testMembershipDistinguishesStrictAndLooseComparisons(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/membership-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_listchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_dynamiclists\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(4, substr_count($safe[1], 'if (!HT_IS_PACKED(table)) return -1;'));
        self::assertStringContainsString('zend_fast_equal_strings(', $safe[1]);
        self::assertStringContainsString('zend_string_equals(', $safe[1]);
        self::assertStringContainsString('_capture = codes', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
