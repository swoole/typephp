<?php

use TypePhp\CompilerTest;

final class ByteIntrinsicsTest extends BaseTest
{
    private function generate(bool $varint = false): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/'
            . ($varint ? 'byte-intrinsics-varint.php' : 'byte-intrinsics.php');
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testNativeReadsKeepIntegerCapturesAtTheirEvaluationPoints(): void
    {
        $code = $this->generate();
        foreach (['byteNative', 'bytePair', 'bytePostfix'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('.byteAt(', $body);
            self::assertStringNotContainsString('php::call(', $body);
            self::assertStringNotContainsString('php::Var tmp_var_', $body);
        }
        self::assertSame(2, substr_count($this->body($code, 'bytePair'), '.byteAt('));
    }

    public function testMixedByteReadsRequireASimpleIndexAndAnUnaliasedLocal(): void
    {
        $code = $this->generate();
        self::assertStringContainsString('typephp_mixed_ord_at(', $this->body($code, 'byteMixed'));
        foreach (['byteMixedPostfix', 'byteArray', 'byteReference', 'byteGlobal', 'byteStatic', 'byteDynamicIndex'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringNotContainsString('.byteAt(', $body);
            self::assertStringNotContainsString('typephp_mixed_ord_at(', $body);
        }
    }

    public function testChrOnlySpecializesTheSupportedCallForms(): void
    {
        $code = $this->generate();
        self::assertStringContainsString('.byteAt(', $this->body($code, 'byteNamed'));
        self::assertStringContainsString('php::fn::chrChecked(', $this->body($code, 'chrNamed'));
        self::assertStringContainsString('php::fn::chr(', $this->body($code, 'chrNative'));
        self::assertStringContainsString('php::fn::chrChecked(', $this->body($code, 'chrMixed'));
        foreach (['chrUnpacked'] as $name) {
            self::assertStringNotContainsString('php::fn::chrChecked(', $this->body($code, $name));
            self::assertStringContainsString('php::call(', $this->body($code, $name));
        }
    }

    public function testBoxedIntegerModeKeepsItsExistingRead(): void
    {
        self::assertStringNotContainsString('.byteAt(', $this->body($this->generate(true), 'byteBoxedIndex'));
    }
}
