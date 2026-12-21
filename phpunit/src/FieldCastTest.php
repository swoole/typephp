<?php

use TypePhp\CompilerTest;

final class FieldCastTest extends BaseTest
{
    public function testCastOnlyConsumesSimpleReads(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/field-cast.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));

        self::assertSame(1, preg_match('/php_castfields\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        foreach (['Int' => 2, 'Float' => 2, 'Str' => 2, 'Bool' => 6] as $type => $count) {
            self::assertSame($count, substr_count($match[1], 'typephp_cast_field<php::' . $type . '>('));
        }
        self::assertStringContainsString('out.appendValue(typephp_cast_field<php::Int>', $match[1]);
        self::assertMatchesRegularExpression('/out\.appendValue\(.*\? .* : /', $match[1]);
        self::assertStringNotContainsString('typephp_read_dim(', $match[1]);
        self::assertStringNotContainsString('typephp_read_property_cached(', $match[1]);

        self::assertSame(1, preg_match('/php_castwitheffects\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('typephp_cast_field<', $match[1]);
    }
}
