<?php

use TypePhp\CompilerTest;

final class ScalarCallbackTest extends BaseTest
{
    public function testMapsCheckScalarArgumentsAndRetainTheOriginalCallback(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/scalar-callbacks.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_scalarmaps\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_dynamicmaps\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(4, substr_count($safe[1], 'project(item, &result)'));
        self::assertSame(4, substr_count($safe[1], 'php::newCompiledClosure('));
        self::assertStringContainsString('if (Z_TYPE_P(row) != IS_STRING) return false', $safe[1]);
        self::assertStringContainsString('if (Z_TYPE_P(row) != IS_LONG) return false', $safe[1]);
        self::assertStringContainsString('if (Z_TYPE_P(row) > IS_ARRAY) return false', $safe[1]);
        self::assertStringNotContainsString('project(item, &result)', $other[1]);
    }
}
