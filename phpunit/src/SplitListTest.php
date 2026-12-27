<?php

use TypePhp\CompilerTest;

final class SplitListTest extends BaseTest
{
    public function testLiteralSplitCapturesRequestedTokensBeforeAnyStore(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/split-lists.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_splitlists\([^\n]*\) \{(.*?)\n\}/s', $code, $fields));
        self::assertSame(1, preg_match('/php_computedsplits\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(2, substr_count($fields[1], 'std::string_view bytes(Z_STRVAL_P(input)'));
        self::assertSame(1, substr_count($fields[1], 'php::Var token1{'));
        self::assertStringContainsString('rest.remove_prefix(', $fields[1]);
        self::assertStringContainsString('parts[1] = bytes;', $fields[1]);
        self::assertMatchesRegularExpression('/token0\{.*token2\{.*typephp_assign_field\(out0,.*out2,/s', $fields[1]);
        self::assertStringContainsString('Undefined array key 2', $fields[1]);
        self::assertStringNotContainsString('std::string_view bytes(Z_STRVAL_P(input)', $other[1]);
    }
}
