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
final class TrimContextOptimizationTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/trim-contexts.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testProvenConsumersBorrowFixedLocalsWithoutTrimmedStrings(): void
    {
        $code = $this->generate();
        foreach (['trimSize', 'leftSize', 'rightSize', 'trimimported__size'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::fn::trimLength(s, ', $body);
            self::assertStringNotContainsString('php::Str tmp_var_', $body);
        }
        foreach (['lowerTrim', 'upperTrim', 'lowerLeft', 'upperLeft', 'lowerRight', 'upperRight', 'trimimported__normalize'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::fn::trimCase(s, ', $body);
            self::assertStringNotContainsString('php::binary::snapshot(', $body);
        }
        $temporary = $this->body($code, 'temporaryTrim');
        self::assertStringContainsString('php::binary::snapshot(', $temporary);
        self::assertStringContainsString('php::fn::trimCase(', $temporary);
    }

    public function testMasksCoercionsAndResolutionRemainOnExistingPaths(): void
    {
        $code = $this->generate();
        foreach (['mixedTrim', 'dynamicMaskTrim', 'invalidMaskTrim', 'ordinaryLower', 'ordinaryLength', 'ordinaryTrim', 'trimshadow__size', 'trimshadow__normalize'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringNotContainsString('php::fn::trimLength(', $body);
            self::assertStringNotContainsString('php::fn::trimCase(', $body);
        }
        self::assertStringContainsString('php::fn::trimLength(', $this->body($code, 'namedTrim'));
        self::assertStringContainsString('php::fn::strtolower(', $this->body($code, 'ordinaryLower'));
    }

    public function testLiteralMasksAreConstantDataAndNeverParsedAtRuntime(): void
    {
        $code = $this->generate();
        foreach (['maskedTrim', 'rangeTrim', 'emptyMaskTrim', 'twoMaskTrims'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('static constexpr php::fn::TrimMask ', $body);
            self::assertStringContainsString('php::fn::trim', $body);
            self::assertStringNotContainsString('php::call(', $body);
        }
        self::assertSame(2, substr_count($this->body($code, 'twoMaskTrims'), 'static constexpr php::fn::TrimMask '));
    }
}
