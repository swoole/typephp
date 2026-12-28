<?php

use TypePhp\CompilerTest;

final class RowRegexTest extends BaseTest
{
    public function testGuardedRegexFields(): void
    {
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-regex.php';
        $compiler->addFiles([$file]);
        $compiler->prepareFile($file);
        $code = file_get_contents($compiler->convertFile($file));
        self::assertSame(1, preg_match('/php_regexfields\([^\n]*\) \{(.*?)\n\}/s', $code, $safe));
        self::assertSame(1, preg_match('/php_indirectregexfields\([^\n]*\) \{(.*?)\n\}/s', $code, $ordinary));
        self::assertSame(3, substr_count($safe[1], 'typephp_preg_match('));
        self::assertSame(3, substr_count($safe[1], 'return php::copyValue(*slot)'));
        self::assertStringContainsString('BP_VAR_R', $safe[1]);
        self::assertStringContainsString('BP_VAR_IS', $safe[1]);
        self::assertStringContainsString('typephp_int_add(sum, typephp_preg_match(', $safe[1]);
        self::assertSame(2, substr_count($safe[1], 'typephp_dim_strlen('));
        self::assertStringNotContainsString('typephp_preg_match(', $ordinary[1]);
    }
}
