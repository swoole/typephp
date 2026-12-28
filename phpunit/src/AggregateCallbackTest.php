<?php

use TypePhp\CompilerTest;

final class AggregateCallbackTest extends BaseTest
{
    public function testAggregateCallbacksGuardElementsAndOverflow(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/aggregate-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_aggregatechecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otheraggregates\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(2, substr_count($safe[1], 'intAddOverflow(total, n, &total)'));
        self::assertSame(1, substr_count($safe[1], 'intMulOverflow(total, n, &total)'));
        self::assertSame(2, substr_count($safe[1], 'if (!zend_hash_num_elements(table))'));
        self::assertStringContainsString('if (n == ZEND_LONG_MIN)', $safe[1]);
        self::assertStringContainsString('_capture = limit', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
