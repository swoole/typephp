<?php

use TypePhp\CompilerTest;

final class FourthHotPathStorageTest extends BaseTest
{
    private function generate(bool $varint = false): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/'
            . ($varint ? 'fourth-hotpath-varint.php' : 'fourth-hotpath-storage.php');
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testIntegerWritesRequireActualArrayAndScalarStorage(): void
    {
        $code = $this->generate();
        $body = $this->body($code, 'directIntegerStore');
        self::assertStringContainsString('values.assignInteger(index, value)', $body);
        self::assertStringContainsString('values.assignInteger(key, value)', $body);
        foreach (['mixedIntegerStore', 'mixedReceiverStore', 'assignedStore'] as $name) {
            self::assertStringNotContainsString('.assignInteger(', $this->body($code, $name));
        }
        self::assertStringContainsString('php::copyValue(', $this->body($code, 'mixedReceiverStore'));
    }

    public function testLocalStoresCaptureOperandsAndKeepComputedKeysSequenced(): void
    {
        $code = $this->generate();
        $literal = $this->body($code, 'literalStore');
        self::assertStringContainsString('typephp_assign_string_dim(values, ', $literal);
        self::assertSame(2, substr_count($literal, 'php::copyValue('));
        self::assertStringContainsString('typephp_assign_dim(values, {php::copyValue(value)}, key)', $this->body($code, 'mixedReceiverStore'));
        foreach (['assignedStore', 'computedStore', 'numericStringStore'] as $name) {
            self::assertStringNotContainsString('typephp_assign_', $this->body($code, $name));
        }
        $computed = $this->body($code, 'computedStore');
        self::assertSame(1, substr_count($computed, 'php_computedpresencekey('));
        self::assertSame(2, substr_count($computed, 'php::copyValue('));
    }

    public function testDirectPresenceAndIntegerConsumersPreserveStorageBoundaries(): void
    {
        $code = $this->generate();
        $body = $this->body($code, 'directPresence');
        self::assertStringContainsString('values.issetValue(index)', $body);
        self::assertStringContainsString('values.issetValue(key)', $body);
        self::assertStringContainsString('&&', $body);
        $body = $this->body($code, 'directCoalesce');
        self::assertStringContainsString('values.getInteger(key, ', $body);
        self::assertSame(0, preg_match_all('/php::Var tmp_var_\d+;/', $body));
        self::assertStringContainsString('values.issetValue(key, ', $this->body($code, 'directMixedCoalesce'));
        self::assertStringContainsString('values.issetStringKey(', $this->body($code, 'literalPresence'));
        self::assertStringContainsString('values.getIntegerStringKey(', $this->body($code, 'literalCoalesce'));
        self::assertStringContainsString('values.getInteger(', $this->body($code, 'numericLiteralCoalesce'));
        self::assertStringNotContainsString('.getInteger', $this->body($code, 'mixedDefaultCoalesce'));
        self::assertStringContainsString('typephp_isset_dim(values, key)', $this->body($code, 'mixedReceiverPresence'));
        self::assertStringContainsString('typephp_empty_dim(values, ', $this->body($code, 'nestedEmpty'));
        self::assertStringContainsString('typephp_int_dim_or(', $this->body($code, 'mixedInteger'));
        self::assertStringContainsString('typephp_strlen_dim_or(', $this->body($code, 'mixedLength'));
        self::assertStringContainsString('typephp_read_dim(values, ', $this->body($code, 'mixedEquals'));
        foreach (['mixedKeyCoalesce', 'computedPresence'] as $name) {
            self::assertStringContainsString('php::exists(', $this->body($code, $name));
        }
    }

    public function testWidenedIntegerKeysAndValuesRetainGenericPaths(): void
    {
        $code = $this->generate(true);
        self::assertStringNotContainsString('.assignInteger(', $code);
        self::assertStringNotContainsString('.issetValue(', $this->body($code, 'widenedPresence'));
        self::assertStringNotContainsString('.getInteger', $this->body($code, 'widenedCoalesce'));
    }
}
