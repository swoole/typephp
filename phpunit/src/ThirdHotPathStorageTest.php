<?php

use TypePhp\CompilerTest;

final class ThirdHotPathStorageTest extends BaseTest
{
    private function generate(bool $inlineStrings = false, bool $varint = false): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        (new ReflectionProperty($compiler, 'noLiteralStrings'))->setValue($compiler, $inlineStrings);
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/'
            . ($varint ? 'literal-identity-varint-storage.php' : 'third-hotpath-storage.php');
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testConcatBorrowsOnlyProvenStringStorage(): void
    {
        $code = $this->generate();
        foreach (['concatProven', 'concatNativeResult'] as $name) {
            self::assertStringContainsString('php::concatStrings({', $this->body($code, $name));
        }
        self::assertStringContainsString('php::concatParts({typephp_substr_part(left, 1L)', $this->body($code, 'concatSlice'));
        self::assertStringNotContainsString('typephp_substr_part(', $this->body($code, 'concatSliceEffect'));
        foreach (['concatMixed', 'concatProperty', 'concatGlobal', 'concatStatic'] as $name) {
            self::assertStringNotContainsString('php::concatStrings(', $this->body($code, $name));
        }
    }

    public function testMixedConcatenationOnlyBorrowsPureLocals(): void
    {
        $code = $this->generate();
        self::assertStringContainsString('php::concatAffixes("ab\000", value, ".php")', $this->body($code, 'concatAffix'));
        self::assertStringContainsString('php::concatAffixes("[", value, "]")', $this->body($code, 'interpolateAffix'));
        foreach (['concatMixed', 'interpolateMixed'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::concatLocalParts(', $body);
            self::assertStringContainsString('return php::concat({', $body);
        }
        self::assertSame(2, substr_count($this->body($code, 'appendMixed'), 'php::tryAppendParts('));
        foreach (['appendMixed', 'concatEffect', 'concatProperty', 'concatGlobal', 'concatStatic', 'concatProven'] as $name) {
            self::assertStringNotContainsString('php::concatLocalParts(', $this->body($code, $name));
            self::assertStringNotContainsString('php::concatAffixes(', $this->body($code, $name));
        }
        $inline = $this->generate(true);
        self::assertStringNotContainsString('php::concatAffixes(', $inline);
        self::assertStringNotContainsString('php::concatLocalParts(', $inline);
    }

    public function testPairBorrowsTheMaterializedResultOfAStringCall(): void
    {
        $body = $this->body($this->generate(), 'concatPair');
        self::assertSame(1, substr_count($body, 'typephp_apply_string('));
        self::assertMatchesRegularExpression('/php::concat\(get_str\(\d+\), tmp_var_\d+\)/', $body);
    }

    public function testInlineLiteralTemporariesKeepTheOwningConcatPath(): void
    {
        $code = $this->generate(true);
        self::assertStringNotContainsString('php::concatStrings(', $this->body($code, 'concatProven'));
        self::assertStringContainsString('php::Str{ZEND_STRL(":")}', $this->body($code, 'concatProven'));
    }

    public function testLoweredMethodResultBorrowsItsStringTemporary(): void
    {
        $body = $this->body($this->generate(), 'ThirdHotpathRoot__concatMethod');
        self::assertStringContainsString('php::concatStrings({', $body);
        self::assertMatchesRegularExpression('/php::Str tmp_var_\d+;/', $body);
        self::assertStringNotContainsString('&(php::toString(', $body);
    }

    public function testLiteralIdentityKeepsIntegerWideningAndNonliteralFallbacks(): void
    {
        $code = $this->generate();
        self::assertMatchesRegularExpression('/php::sameInteger\(value, 7L+\)/', $this->body($code, 'literalInteger'));
        foreach (['literalStringDirect', 'reverseLiteralString'] as $name) {
            self::assertStringContainsString('php::sameString(value, ', $this->body($code, $name));
        }
        self::assertStringContainsString('php::same(', $this->body($code, 'literalString'));
        self::assertStringNotContainsString('php::sameInteger(', $this->body($this->generate(false, true), 'literalInteger'));
    }
}
