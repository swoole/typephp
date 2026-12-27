<?php

use TypePhp\CompilerTest;

final class ReduceCaptureTest extends BaseTest
{
    public function testScalarCapturesArePrivateAndNeverShadowTheAccumulator(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/reduce-captures.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_reducesnapshots\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinaryreductions\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(3, substr_count($safe[1], 'auto reduceRow = '));
        self::assertSame(3, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertSame(2, substr_count($safe[1], '_capture = row'));
        self::assertSame(2, substr_count($safe[1], '_capture = total'));
        self::assertSame(1, substr_count($safe[1], '_capture = source'));
        self::assertStringNotContainsString('auto reduceRow = ', $ordinary[1]);
    }
}
