<?php

use TypePhp\Backend\CompilerBackend;
use TypePhp\Backend\Gcc;
use TypePhp\Backend\Msvc;
use TypePhp\CompilerTest;
use TypePhp\Platform\Linux;
use TypePhp\Platform\Windows;

final class FourthHotPathStorageTest extends BaseTest
{
    private function generate(bool $varint = false, ?CompilerBackend $backend = null): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        if ($backend !== null) {
            (new ReflectionProperty($compiler, 'compilerBackend'))->setValue($compiler, $backend);
        }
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
        self::assertStringContainsString('typephp_assign_integer_index(values, index, value)', $body);
        self::assertStringContainsString('values.assignInteger(key, value)', $body);
        foreach (['mixedIntegerStore', 'mixedReceiverStore', 'assignedStore'] as $name) {
            self::assertStringNotContainsString('.assignInteger(', $this->body($code, $name));
            self::assertStringNotContainsString('typephp_assign_integer_index(', $this->body($code, $name));
        }
        self::assertStringContainsString('php::copyValue(', $this->body($code, 'mixedReceiverStore'));
    }

    public function testLocalStoresCaptureOperandsAndKeepComputedKeysSequenced(): void
    {
        $code = $this->generate(backend: new Gcc(new Linux()));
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

    public function testMsvcStoresUseLocalSnapshotsInPhpEvaluationOrder(): void
    {
        $code = $this->generate(backend: new Msvc(new Windows()));
        self::assertStringNotContainsString('typephp_assign_string_dim(', $code);
        self::assertStringNotContainsString('typephp_assign_dim(', $code);
        self::assertStringContainsString('typephp_assign_integer_index(values, index, value)', $code);
        self::assertStringContainsString('values.assignInteger(key, value)', $this->body($code, 'directIntegerStore'));
        $literal = $this->body($code, 'literalStore');
        $variable = $this->body($code, 'mixedReceiverStore');
        self::assertSame(2, substr_count($literal, 'php::copyValue('));
        self::assertSame(2, substr_count($variable, 'php::copyValue('));
        self::assertMatchesRegularExpression(
            '/ValueCapture (\w+)\{php::copyValue\([^;]+\.str\(\)\)\};\s*php::detail::ValueCapture (\w+)\{php::copyValue\(name\)\};\s*php::detail::assignDim<true>\(values, \1\.get\(\), \2\.value\)/',
            $literal,
        );
        self::assertMatchesRegularExpression(
            '/ValueCapture (\w+)\{php::copyValue\(value\)\};\s*php::detail::ValueCapture (\w+)\{php::copyValue\(key\)\};\s*php::detail::assignDim<false>\(values, \2\.get\(\), \1\.value\)/',
            $variable,
        );
        foreach (['assignedStore', 'computedStore', 'numericStringStore'] as $name) {
            self::assertStringNotContainsString('php::detail::assignDim<', $this->body($code, $name));
        }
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
        self::assertStringContainsString('typephp_fetch_dim(', $this->body($code, 'mixedKeyCoalesce'));
        self::assertStringContainsString('php::exists(', $this->body($code, 'computedPresence'));
    }

    public function testWidenedIntegerKeysAndValuesRetainGenericPaths(): void
    {
        $code = $this->generate(true);
        self::assertStringNotContainsString('.assignInteger(', $code);
        self::assertStringNotContainsString('.issetValue(', $this->body($code, 'widenedPresence'));
        self::assertStringNotContainsString('.getInteger', $this->body($code, 'widenedCoalesce'));
    }
}
