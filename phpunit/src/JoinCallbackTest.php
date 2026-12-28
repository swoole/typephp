<?php

use TypePhp\CompilerTest;

final class JoinCallbackTest extends BaseTest
{
    public function testJoinCallbacksGuardElementsAndMeasureLengths(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/join-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_joinchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_otherjoins\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(1, substr_count($safe[1], 'auto accept = '));
        self::assertSame(2, substr_count($safe[1], 'auto project = '));
        self::assertSame(1, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(2, substr_count($safe[1], 'php_implode(glue.str(), pieces, result);'));
        self::assertSame(3, substr_count($safe[1], 'php::detail::ConcatPart(Z_LVAL_P(piece)).length'));
        self::assertStringContainsString('ZSTR_MAX_LEN', $safe[1]);
        self::assertStringContainsString('ZVAL_EMPTY_STRING(result)', $safe[1]);
        self::assertStringContainsString('_capture = glue', $safe[1]);
        self::assertStringNotContainsString('auto accept = ', $ordinary[1]);
        self::assertStringNotContainsString('auto project = ', $ordinary[1]);
    }
}
