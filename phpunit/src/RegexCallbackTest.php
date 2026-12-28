<?php

use TypePhp\CompilerTest;

final class RegexCallbackTest extends BaseTest
{
    public function testOnlyCompleteRegexCallbacksUseCachedMatches(): void
    {
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/regex-callbacks.php';
        $compiler->addFiles([$file]);
        $compiler->prepareFile($file);
        $code = file_get_contents($compiler->convertFile($file));
        self::assertSame(1, preg_match('/php_regexcallbacks\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_ordinaryregexcallbacks\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(4, substr_count($safe[1], 'typephp_try_preg_match('));
        self::assertStringContainsString('text, result)', $safe[1]);
        self::assertStringContainsString('ZVAL_BOOL(result, !', $safe[1]);
        self::assertStringNotContainsString('typephp_try_preg_match(', $ordinary[1]);
    }
}
