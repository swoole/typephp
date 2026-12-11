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
final class FilterCountTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler=CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator=$compiler;
        $source=TYPEPHP_ROOT_PATH . '/phpunit/code/filter-count.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testDefaultFiltersCountWithoutMaterializingAnArray(): void
    {
        $code=$this->generate();
        foreach (['countFilteredRows', 'countNullRows', 'countMethodRows', 'countGeneratedRows', 'countPropertyRows', 'countfilterimport__rows'] as $name) {
            $body=$this->body($code, $name);
            self::assertStringContainsString('php::fn::countFilteredValues(', $body);
            self::assertStringNotContainsString('php::callArray(', $body);
        }
        self::assertStringNotContainsString('php::copyValue(a)', $this->body($code, 'countFilteredRows'));
        self::assertStringContainsString('php::copyValue(', $this->body($code, 'countGeneratedRows'));
        self::assertStringContainsString('php::copyValue(', $this->body($code, 'countPropertyRows'));
    }

    public function testOtherCallbacksModesAndNamespaceTargetsKeepExistingCalls(): void
    {
        $code=$this->generate();
        foreach (['countUnpackedRows', 'countExplicitMode', 'countDynamicRows', 'countFilterMode', 'countfiltershadow__rows', 'countfilterambient__rows', 'countfiltercountshadow__rows'] as $name) {
            self::assertStringNotContainsString('php::fn::countFilteredValues(', $this->body($code, $name));
        }
    }

    public function testStaticTypeCountsReusePredicateMetadataAndValueSnapshots(): void
    {
        $code=$this->generate();
        foreach (['countCallbackRows', 'countStringRows', 'countArrayRows', 'countNullPredicateRows', 'countFloatRows', 'countBoolRows', 'countPredicateMethod', 'countPredicateNamed', 'countPredicateGenerated', 'countPredicateProperty', 'countfilterimport__typed'] as $name) {
            $body=$this->body($code, $name);
            self::assertStringContainsString('php::fn::countTypeFilteredValues(', $body);
            self::assertStringNotContainsString('php::callArray(', $body);
        }
        self::assertStringContainsString('IS_STRING', $this->body($code, 'countStringRows'));
        self::assertStringContainsString('php::fn::countKeyTypes(', $this->body($code, 'countKeyPredicateRows'));
        self::assertStringContainsString('IS_ARRAY', $this->body($code, 'countArrayRows'));
        self::assertStringContainsString('IS_NULL', $this->body($code, 'countNullPredicateRows'));
        self::assertStringNotContainsString('filterTypeValues(', $this->body($code, 'stringPredicateValues'));
        self::assertStringContainsString('IS_DOUBLE', $this->body($code, 'countFloatRows'));
        self::assertStringContainsString('IS_FALSE', $this->body($code, 'countBoolRows'));
        self::assertStringContainsString('IS_TRUE', $this->body($code, 'countBoolRows'));
        self::assertStringContainsString('php::copyValue(', $this->body($code, 'countPredicateGenerated'));
        self::assertStringContainsString('php::copyValue(', $this->body($code, 'countPredicateProperty'));
        foreach (['countPredicateAlias', 'countPredicateInvalid', 'countPredicateKeyMode', 'countPredicateUnpacked', 'countPredicateRecursive', 'countPredicateCustom', 'countDynamicRows', 'countfiltershadow__typed', 'countfilterambient__typed'] as $name) {
            self::assertStringNotContainsString('php::fn::countTypeFilteredValues(', $this->body($code, $name));
        }
    }
}
