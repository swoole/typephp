<?php

use TypePhp\CompilerTest;

final class ArrayEmptyValueTest extends BaseTest
{
    public function testOrdinaryArraySlotsAndEmptyLiteralsAvoidFreshTables(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/array-empty-values.php';
        $translator->addFiles([$source]);
        $translator->prepareFile($source);
        $code = file_get_contents($translator->convertFile($source));

        foreach (['emptyArrayResult', 'lateArrayLocal', 'writeEmptyLocal'] as $name) {
            self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $body));
            self::assertStringContainsString(' = php::Array::emptyValue();', $body[1]);
            self::assertStringNotContainsString('php::Array{}', $body[1]);
            self::assertDoesNotMatchRegularExpression('/php::Array \w+;/', $body[1]);
        }
    }
}
