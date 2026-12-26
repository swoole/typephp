<?php

use TypePhp\CompilerBase;
use TypePhp\CompilerTest;

final class MethodDispatchProofTest extends BaseTest
{
    public function testOnlyUniqueTargetsAreCalledDirectlyUnlessTheLibraryIsOpenWorld(): void
    {
        foreach ([CompilerBase::BUILD_MODE_BIN, CompilerBase::BUILD_MODE_EXT, CompilerBase::BUILD_MODE_LIB] as $mode) {
            $code = $this->generatedCode($mode);
            $openWorld = $mode === CompilerBase::BUILD_MODE_LIB;
            foreach (['mid__current', 'rootparameter', 'midparameter', 'returnedbound', 'replacedlocal'] as $method) {
                $body = $this->body($code, $method);
                self::assertStringContainsString('typephp_call_method_', $body, "$mode: $method");
                if (in_array($method, ['rootparameter', 'replacedlocal'], true)) {
                    self::assertGuardedMethodCall($body, 'php_dispatchproof__root__value');
                } else {
                    self::assertStringNotContainsString('php_dispatchproof__root__value(', $body, "$mode: $method");
                }
            }
            foreach (['branch__current', 'leafparameter', 'branchparameter'] as $method) {
                $body = $this->body($code, $method);
                if ($openWorld) {
                    // A library is extended by consumers this compilation cannot
                    // see, so a unique target in this closed hierarchy is not proof.
                    self::assertStringContainsString('typephp_call_method_', $body, "$mode: $method");
                    self::assertStringNotContainsString('php_dispatchproof__root__value(', $body, "$mode: $method");
                } else {
                    self::assertStringContainsString('php_dispatchproof__root__value(', $body, "$mode: $method");
                    self::assertStringNotContainsString('typephp_call_method_', $body, "$mode: $method");
                    self::assertStringNotContainsString('php::matchMethodReceiver(', $body, "$mode: $method");
                }
            }
            foreach (['finalparameter', 'exactlocal', 'exacttemporary'] as $method) {
                $body = $this->body($code, $method);
                self::assertStringContainsString('php_dispatchproof__root__value(', $body, "$mode: $method");
                self::assertStringNotContainsString('typephp_call_method_', $body, "$mode: $method");
                self::assertStringNotContainsString('php::matchMethodReceiver(', $body, "$mode: $method");
            }
            self::assertStringContainsString('php_dispatchproof__root__fixed(', $this->body($code, 'finalmethod'));
            self::assertStringContainsString('php_dispatchproof__root__hidden(', $this->body($code, 'root__lexical'));
            $abstractBody = $this->body($code, 'abstractroot__current');
            $abstractParameter = $this->body($code, 'abstractparameter');
            if ($openWorld) {
                self::assertStringContainsString('typephp_call_method_', $abstractBody);
                self::assertStringContainsString('typephp_call_method_', $abstractParameter);
            } else {
                self::assertStringContainsString('php_dispatchproof__concretereceiver__value(', $abstractBody);
                self::assertStringContainsString('php_dispatchproof__concretereceiver__value(', $abstractParameter);
            }
        }
    }

    public function testSwitchingModesReusesOnlyTheClassGraph(): void
    {
        global $translator;
        $translator = $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/devirtualization-proof.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);

        foreach ([CompilerBase::BUILD_MODE_BIN, CompilerBase::BUILD_MODE_LIB, CompilerBase::BUILD_MODE_BIN] as $mode) {
            $compiler->setBuildMode($mode);
            $body = $this->body(file_get_contents($compiler->convertFile($source)), 'branch__current');
            $expected = $mode === CompilerBase::BUILD_MODE_LIB ? 'typephp_call_method_' : 'php_dispatchproof__root__value(';
            self::assertStringContainsString($expected, $body, $mode);
        }
    }

    private function generatedCode(string $mode): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $compiler->setBuildMode($mode);
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/devirtualization-proof.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $method): string
    {
        self::assertSame(1, preg_match(
            '/[\w:]+ php_dispatchproof__' . preg_quote($method, '/') . '\([^\n]*\) \{(?<body>.*?)\n\}/s',
            $code,
            $match,
        ), "Generated body not found: $method");
        return $match['body'];
    }
}
