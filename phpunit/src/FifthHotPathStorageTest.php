<?php
use TypePhp\CompilerTest;
final class FifthHotPathStorageTest extends BaseTest
{
    private function generate(string $mode = 'storage'): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/fifth-hotpath-' . $mode . '.php';
        $compiler->addFiles([$file]);
        $compiler->prepareFile($file);
        return file_get_contents($compiler->convertFile($file));
    }
    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/(?:php::\w+|void) php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $m));
        return $m[1];
    }
    public function testMixedOperatorsSelectOnlyExistingPrimitiveOverloads(): void
    {
        $code = $this->generate();
        foreach (['mixedAdd', 'mixedSub', 'mixedMul', 'mixedLess', 'mixedFloatLess'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::Var(value)', $body);
            self::assertStringNotContainsString('php::Var(right)', $body);
        }
        foreach (['mixedBoolean', 'mixedFloatAdd', 'mixedUnknown', 'mixedRef'] as $name) {
            self::assertStringContainsString('php::Var(', $this->body($code, $name));
        }
        self::assertStringContainsString('php::Var(right)', $this->body($code, 'mixedBoolean'));
        self::assertStringContainsString('php::Var(right)', $this->body($code, 'mixedFloatAdd'));
        self::assertStringContainsString('php::Var(right)', $this->body($code, 'mixedRef'));
        self::assertStringContainsString('php::equals(value, right)', $this->body($code, 'mixedEqual'));
    }
    public function testPropertyStoresRequireProvenMutableScalarStorage(): void
    {
        $code = $this->generate();
        self::assertStringContainsString('typephp_write_bool_property(', $this->body($code, 'writeBoolean'));
        foreach (['writeFloat', 'writeFloatInteger'] as $name) {
            self::assertStringContainsString('typephp_write_float_property(', $this->body($code, $name));
        }
        foreach (['writeNullable', 'writeInteger', 'writeUnknown', 'writeCall', 'FifthStoreBox__initReadonly'] as $name) {
            self::assertStringNotContainsString('typephp_write_bool_property(', $this->body($code, $name));
            self::assertStringNotContainsString('typephp_write_float_property(', $this->body($code, $name));
        }
    }
    public function testWideningModesUseActualOperandStorage(): void
    {
        $code = $this->generate('varint');
        self::assertStringContainsString('php::Var(right)', $this->body($code, 'widenedMixedAdd'));
        self::assertMatchesRegularExpression('/php::Var\(1L+\)/', $this->body($code, 'widenedLiteral'));
        $wide = $this->generate('wide');
        self::assertStringNotContainsString('php::Var(right)', $this->body($wide, 'widenedMixedAdd'));
        self::assertStringContainsString('php::Int right', $wide);
        self::assertStringNotContainsString('php::Var(right)', $this->body($wide, 'widenedMixedLess'));
        self::assertStringContainsString('php::Float right', $wide);
        self::assertStringContainsString('typephp_write_float_property(', $this->body($wide, 'widenedFloatStore'));
        self::assertStringContainsString('php::BigInt::add(', $this->body($wide, 'widenedBigLiteral'));
        self::assertStringContainsString('php::Decimal::cmp(', $this->body($wide, 'widenedDecimalLiteral'));
    }
}
