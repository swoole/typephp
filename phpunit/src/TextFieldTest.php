<?php

use TypePhp\CompilerTest;

final class TextFieldTest extends BaseTest
{
    public function testTextFieldsRequireStableOffsetsAndSupportedCalls(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/text-fields.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_fieldtext\([^\n]*\) \{(.*?)\n\}/s', $code, $fast));
        self::assertSame(1, preg_match('/php_othertext\([^\n]*\) \{(.*?)\n\}/s', $code, $slow));
        foreach (['php::String::normalizeOffset(', 'return i >= 0 ? 1 : 2;', 'php::fn::explodeCount(',
                  'bytes.find(sep.data()', 'bytes.substr(0, bytes.find(', 'bytes.find_first_of(',
                  'find_first_of(mask.data()'] as $fragment) {
            self::assertStringContainsString($fragment, $fast[1]);
            self::assertStringNotContainsString($fragment, $slow[1]);
        }
        self::assertStringContainsString('typephp_isset_dim(', $fast[1]);
        self::assertStringContainsString('typephp_empty_dim(', $fast[1]);
        self::assertStringContainsString('typephp_copy_nested_dim(', $fast[1]);
        self::assertStringContainsString('php::call(', $slow[1]);
    }
}
