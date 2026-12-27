<?php

use TypePhp\CompilerTest;

final class PathOffsetTest extends BaseTest
{
    public function testByteProbesRequireStableInputsAndDefaults(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/path-tests.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_pathchecks\([^\n]*\) \{(.*?)\n\}/s', $code, $checks));
        self::assertSame(1, preg_match('/php_patheffects\([^\n]*\) \{(.*?)\n\}/s', $code, $effects));
        foreach (['normalizeOffset(-1L,', 'normalizeOffset(pos,', "ZSTR_VAL(s)[i] == '0'",
            'zend_binary_strcasecmp(', 'typephp_empty_dim(input, offset)'] as $fragment) {
            self::assertStringContainsString($fragment, $checks[1]);
            self::assertStringNotContainsString($fragment, $effects[1]);
        }
        self::assertStringNotContainsString('normalizeOffset(', $effects[1]);
    }
}
