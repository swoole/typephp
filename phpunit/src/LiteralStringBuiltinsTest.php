<?php

use TypePhp\Analysis\PrintfFormat;
use TypePhp\CompilerTest;

final class LiteralStringBuiltinsTest extends BaseTest
{
    public function testLiteralPlan(): void
    {
        self::assertSame([
            ['index' => 1, 'code' => 's', 'width' => 0],
            "/%/\0",
            ['index' => 0, 'code' => 'd', 'width' => 4],
            ['index' => 0, 'code' => 's', 'width' => 0],
        ], PrintfFormat::parse('%2$s/%%/' . "\0" . '%1$04d%s', 2));
        foreach (['%', '%%', '%s%', '%0$s', '%2$d', '%s%s', '%s%Q', '%04s', '%+d', '%*s',
            '%020d', '% d', '%.2f', '%1$.*s', str_repeat('%1$s', PrintfFormat::MAX_PARTS + 1)] as $format) {
            self::assertNull(PrintfFormat::parse($format, 1), $format);
        }
        self::assertNull(PrintfFormat::parse('%s', 2));
    }

    public function testOnlySafeOperandsUseSpecializedCalls(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/literal-string-builtins.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));
        self::assertSame(1, preg_match('/php_literalstringbuiltins\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertSame(3, substr_count($match[1], 'typephp_sprintf('));
        self::assertSame(2, substr_count($match[1], 'typephp_preg_match('));
        self::assertStringContainsString('TypePhpFormatPart::decimal(p0, 4)', $match[1]);
        self::assertSame(1, preg_match('/php_ordinarystringbuiltins\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_sprintf(', $match[1]);
        self::assertStringNotContainsString('typephp_preg_match(', $match[1]);
    }
}
