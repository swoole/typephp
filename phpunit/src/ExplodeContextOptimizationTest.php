<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

use TypePhp\CompilerTest;

/**
 * @internal
 * @coversNothing
 */
final class ExplodeContextOptimizationTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/explode-contexts.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $m));
        return $m[1];
    }

    public function testCountConsumersDoNotMaterializeTokenArrays(): void
    {
        $code = $this->generate();
        foreach (['countSplit', 'countLimited', 'countNamed', 'splitimported__size'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::fn::explodeCount(', $body);
            self::assertStringNotContainsString('php::fn::explode(', $body);
            self::assertStringContainsString('php::binary::snapshot(', $body);
        }
        foreach (['countMixed', 'countRecursive', 'splitshadow__size'] as $name) {
            self::assertStringNotContainsString('php::fn::explodeCount(', $this->body($code, $name));
        }
    }

    public function testJoinFusionRetainsLimitAndResolutionFallbacks(): void
    {
        $code = $this->generate();
        foreach (['joinSplit', 'aliasSplit', 'splitimported__replace', 'joinLiteralEffect'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::fn::explodeJoin(', $body);
            self::assertStringNotContainsString('php::fn::explode(', $body);
        }
        foreach (['joinLimited', 'joinMixed', 'joinNamed', 'ordinaryJoin', 'joinLateGlue', 'splitshadow__replace'] as $name) {
            self::assertStringNotContainsString('php::fn::explodeJoin(', $this->body($code, $name));
        }
        self::assertStringContainsString('php::fn::implode(', $this->body($code, 'ordinaryJoin'));
    }
}
