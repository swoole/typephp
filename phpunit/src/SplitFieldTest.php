<?php

use TypePhp\CompilerTest;

final class SplitFieldTest extends BaseTest
{
    public function testOnlySilentOrGuaranteedReadsUseTokenViews(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/split-fields.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_splitfields\([^\n]*\) \{(.*?)\n\}/s', $code, $fields));
        self::assertSame(1, preg_match('/php_dynamictokens\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(3, substr_count($fields[1], 'php::Str(bytes.data(), bytes.size())'));
        self::assertSame(1, substr_count($fields[1], 'rest.remove_prefix('));
        self::assertMatchesRegularExpression(
            '/php::copyValue\(php::callArray\([^\n]*\.item\(0L, false\)\)/',
            $fields[1],
        );
        self::assertStringNotContainsString('std::string_view bytes, const php::Str &sep', $other[1]);
    }
}
