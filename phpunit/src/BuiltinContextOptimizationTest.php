<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

use TypePhp\CompilerTest;

/**
 * @internal @coversNothing
 * @coversNothing
 */
final class BuiltinContextOptimizationTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/builtin-contexts.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testDirnameChainsReuseTheExistingLevelsCall(): void
    {
        $code = $this->generate();
        foreach (['contextParents', 'contextLevels', 'contextimports__parents'] as $name) {
            $body = $this->body($code, $name);
            self::assertSame(1, substr_count($body, 'php::fn::dirname('));
            if ($name !== 'contextimports__parents') {
                self::assertStringNotContainsString('php::Var tmp_var_', $body);
            }
        }
        self::assertStringContainsString('3L)', $this->body($code, 'contextParents'));
        self::assertStringContainsString('5L)', $this->body($code, 'contextLevels'));
        self::assertSame(2, substr_count($this->body($code, 'contextOverflowLevels'), 'php::fn::dirname('));
    }

    public function testOnlyStrictSearchMissChecksUseMembership(): void
    {
        $code = $this->generate();
        foreach (['contextFound', 'contextMissing', 'contextMethod', 'contextimports__found'] as $name) {
            $body = $this->body($code, $name);
            self::assertSame(1, substr_count($body, 'php::fn::in_array('), $name);
            self::assertStringNotContainsString('php::fn::array_search(', $body);
        }
        foreach (['contextLoose', 'contextZero', 'contextInvalid', 'contextshadow__found'] as $name) {
            self::assertStringNotContainsString('php::fn::in_array(', $this->body($code, $name), $name);
        }
    }

    public function testCountsDoNotConstructUnusedKeyArrays(): void
    {
        $code = $this->generate();
        foreach (['contextKeys', 'contextNamedKeys', 'contextimports__entries'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringNotContainsString('php::fn::array_keys(', $body);
            self::assertStringContainsString('.count()', $body);
        }
    }

    public function testUnsupportedModesAndCallResolutionArePreserved(): void
    {
        $code = $this->generate();
        foreach (['contextDynamicLevels', 'contextInvalidLevels', 'contextMixedParent',
            'contextshadow__parents', 'contextambient__parents'] as $name) {
            self::assertStringNotContainsString(', 2L)', $this->body($code, $name));
        }
        self::assertStringContainsString(', 2L)', $this->body($code, 'contextNamedParent'));
        foreach (['contextFiltered', 'contextRecursive'] as $name) {
            self::assertStringContainsString('php::fn::array_keys', $this->body($code, $name));
        }
        foreach (['contextMixedKeys', 'contextshadow__entries', 'contextambient__entries'] as $name) {
            self::assertStringNotContainsString('map.count()', $this->body($code, $name));
        }
    }
}
