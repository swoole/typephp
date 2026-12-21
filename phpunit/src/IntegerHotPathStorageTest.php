<?php

use TypePhp\CompilerBase;
use TypePhp\CompilerTest;

final class IntegerHotPathStorageTest extends BaseTest
{
    private function generate(): array
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $compiler->setBuildMode(CompilerBase::BUILD_MODE_BIN);
        $compiler->setTargetName('integer_hotpath_storage');
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/integer-hotpath-storage.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $compiler->convert([$source]);
        return [(string)file_get_contents($compiler->getCppFile($source)),
            (string)file_get_contents($compiler->getBuildDir() . '/extension-integer_hotpath_storage.cc')];
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . $name . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testComputedIntegersAvoidZendButMixedArithmeticDoesNot(): void
    {
        [$code] = $this->generate();
        self::assertStringNotContainsString('php::call(', $this->body($code, 'computedclamp'));
        self::assertStringContainsString('php::call(', $this->body($code, 'mixedclamp'));
    }

    public function testOnlyNonNullableIntegerReadsUseNativeSnapshots(): void
    {
        [$code] = $this->generate();
        $typed = $this->body($code, 'typedpropertymath');
        self::assertStringNotContainsString('php::Var tmp_var_', $typed);
        self::assertStringContainsString('typephp_read_integer_property(object,', $typed);
        self::assertStringContainsString('php::Var tmp_var_', $this->body($code, 'nullablepropertymath'));
    }

    public function testMixedAdditionUsesTheAccumulatorStorageType(): void
    {
        [$code] = $this->generate();
        $float = $this->body($code, 'accumulatemixed');
        self::assertSame(3, substr_count($float, 'typephp_float_add('));
        self::assertStringContainsString('typephp_float_add(sum, value)', $float);
        self::assertStringContainsString('typephp_copy_property(row,', $float);
        $integer = $this->body($code, 'accumulatecount');
        self::assertStringContainsString('typephp_copy_property(row,', $integer);
        self::assertStringNotContainsString('typephp_float_add(', $integer);
        self::assertStringNotContainsString('typephp_float_add(', $this->body($code, 'accumulatedynamic'));
    }
}
