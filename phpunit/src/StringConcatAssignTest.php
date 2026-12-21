<?php

use TypePhp\CompilerTest;

final class StringConcatAssignTest extends \BaseTest
{
    public function testLocalStringConcatAssignmentUsesInPlaceAppend(): void
    {
        global $translator;

        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/string-concat-assign.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $generated = $compiler->convertFile($source);
        $code = file_get_contents($generated);

        self::assertIsString($code);
        self::assertStringContainsString('php::tryAppendParts(value,', $code);
        self::assertGreaterThanOrEqual(3, substr_count($code, 'value.append('));
        self::assertStringContainsString('value.append(php::concat(', $code);
        self::assertStringNotContainsString('value = php::concat({value,', $code);

        self::assertSame(4, substr_count($code, 'php::tryAppendParts(buffer,'));
        self::assertStringContainsString('php::tryAppendParts(buffer, {&part})', $code);
        self::assertStringContainsString('buffer = php::concat({php::toString(buffer), php::toString(part)})', $code);
        self::assertStringNotContainsString('buffer.append(', $code);

        self::assertSame(2, substr_count($code, 'typephp_append_field(out, row,'));
        self::assertStringContainsString('typephp_append_field(out, row, index)', $code);
        self::assertSame(1, substr_count($code, 'php::tryAppendParts(out,'));
    }
}
