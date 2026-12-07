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
final class FilterValuesContextOptimizationTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/filter-values-contexts.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testArrayCompositionsConsumeAnOwnedSnapshot(): void
    {
        $code = $this->generate();
        foreach (['filteredValues', 'nullFilteredValues', 'temporaryFilteredValues', 'filtervaluesimported__compacted'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::fn::filterValues(php::Array(std::move(', $body);
            self::assertStringContainsString('php::copyValue(', $body);
            self::assertStringNotContainsString('php::fn::array_values(', $body);
        }
    }

    public function testCallbacksCoercionsAndUnprovenResolutionUseOrdinaryCalls(): void
    {
        $code = $this->generate();
        foreach (['callbackFilteredValues', 'modeFilteredValues', 'mixedFilteredValues', 'namedFilteredValues', 'namedOuterValues', 'ordinaryValues', 'filtervaluesshadow__compacted'] as $name) {
            self::assertStringNotContainsString('php::fn::filterValues(', $this->body($code, $name));
        }
    }
}
