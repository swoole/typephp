<?php

use TypePhp\CompilerTest;

final class RowChoiceTest extends BaseTest
{
    public function testCheckedChoicesRequirePureBranchesOnOneRow(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-choices.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_rowchoices\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_otherchoices\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['php::Int selected', 'const auto *flag', 'bool test', 'std::optional<bool>'] as $fragment) {
            self::assertStringContainsString($fragment, $fast[1]);
            self::assertStringNotContainsString($fragment, $slow[1]);
        }
        self::assertStringContainsString('typephp_accumulate_integers', $fast[1]);
        self::assertStringContainsString('intMulOverflow', $fast[1]);
        self::assertStringContainsString('== IS_NULL', $fast[1]);
    }
}
