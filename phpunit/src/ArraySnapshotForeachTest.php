<?php

use TypePhp\CompilerTest;

/** @internal @coversNothing */
final class ArraySnapshotForeachTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/array-snapshot-foreach.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testOnlyProvenByValueArraysUseTheSnapshotCursor(): void
    {
        $code = $this->generate();
        foreach (['snapshotValues', 'snapshotKeys', 'snapshotSame', 'snapshotTyped', 'snapshotProduced'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::ArraySnapshotIterator ', $body);
            self::assertStringNotContainsString('php::ForeachIterator ', $body);
        }
        foreach (['snapshotRefs', 'snapshotMixedRef', 'snapshotObject'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::ForeachIterator ', $body);
            self::assertStringNotContainsString('::byValue(', $body);
            self::assertStringNotContainsString('php::ArraySnapshotIterator ', $body);
        }
    }

    public function testMixedReadsUseOneScopedCursorAndKeepTypedAssignments(): void
    {
        $code = $this->generate();
        $local = $this->body($code, 'snapshotMixed');
        self::assertStringContainsString('php::ForeachIterator::byValue(rows, nullptr)', $local);
        self::assertStringContainsString('.nextPackedValue(v)', $local);

        $dimension = $this->body($code, 'snapshotDimension');
        self::assertStringContainsString('::byValue(typephp_copy_dim(row, ', $dimension);
        self::assertStringContainsString('.nextKeyValue(k, v)', $dimension);
        self::assertStringNotContainsString('.value()', $dimension);

        $property = $this->body($code, 'snapshotProperty');
        self::assertStringContainsString('::byValue(typephp_copy_property(row, ', $property);
        self::assertStringContainsString('.nextPackedValue(v)', $property);

        $this->assertConvertedSlot($this->body($code, 'snapshotMixedTyped'));
    }

    public function testOptionalDimensionsFeedTheSnapshotCursorOnce(): void
    {
        $code = $this->generate();
        foreach (['snapshotOptionalItems', 'snapshotOptionalNested', 'snapshotOptionalLookup'] as $name) {
            $body = $this->body($code, $name);
            self::assertSame(1, substr_count($body, 'typephp_foreach_dim(row, '));
            self::assertStringContainsString('php::ArraySnapshotIterator ', $body);
            self::assertStringNotContainsString('typephp_field_or(', $body);
        }
        $pair = $this->body($code, 'snapshotOptionalItems');
        self::assertStringContainsString('.nextPackedKeyValue(k, v)', $pair);
        self::assertStringContainsString('.accumulatePackedIntegers(sum, v, &k)', $pair);
        $this->assertConvertedSlot($this->body($code, 'snapshotOptionalNested'));
        self::assertStringNotContainsString('typephp_foreach_dim(', $this->body($code, 'snapshotOtherDefaults'));
    }

    public function testOnlyUnfilteredKeysOfStableArraysStreamDirectly(): void
    {
        $code = $this->generate();
        foreach (['snapshotOnlyKeys', 'snapshotIndexedKeys', 'snapshotTypedIndex'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::detail::ArrayKeysIterator ', $body);
            self::assertStringNotContainsString('php::fn::array_keys(', $body);
        }
        self::assertStringContainsString('.nextPackedValue(key)', $this->body($code, 'snapshotOnlyKeys'));
        self::assertStringContainsString('.nextKeyValue(i, key)', $this->body($code, 'snapshotIndexedKeys'));
        self::assertStringContainsString('.assignCurrentValue(key)', $this->body($code, 'snapshotTypedIndex'));
        foreach (['snapshotModifiedKeys', 'snapshotSortedKeys', 'snapshotAliasedKeys', 'snapshotFilteredKeys'] as $name) {
            self::assertStringNotContainsString('ArrayKeysIterator ', $this->body($code, $name));
        }
    }

    public function testTargetBindingAndScalarConversionsRemainExplicit(): void
    {
        $code = $this->generate();
        self::assertStringContainsString('.nextPackedValue(v)', $this->body($code, 'snapshotValues'));
        self::assertStringContainsString('.nextPackedKeyValue(k, v)', $this->body($code, 'snapshotKeys'));
        self::assertStringContainsString('.nextPackedKeyValue(v, v)', $this->body($code, 'snapshotSame'));
        $this->assertConvertedSlot($this->body($code, 'snapshotTyped'));
    }

    private function assertConvertedSlot(string $body): void
    {
        self::assertMatchesRegularExpression('/\.nextPackedValue\((tmp_var_\d+)\).*?v = php::toInt\(\1\);/s', $body);
        self::assertStringNotContainsString('.value()', $body);
    }

    public function testKeyConversionCompletesBeforeTheCurrentValueIsAssigned(): void
    {
        $code = $this->generate();
        $typed = $this->body($code, 'snapshotTypedPair');
        self::assertMatchesRegularExpression(
            '/\.nextKey\((tmp_var_\d+)\).*?k = php::toInt\(\1\);.*?\.assignCurrentValue\((tmp_var_\d+)\);.*?v = php::toInt\(\2\);/s',
            $typed,
        );
        self::assertDoesNotMatchRegularExpression('/\.next(?:Packed)?KeyValue\(/', $typed);
        $plain = $this->body($code, 'snapshotValuePair');
        self::assertMatchesRegularExpression('/\.nextPackedKeyValue\(k, (tmp_var_\d+)\).*?v = php::toInt\(\1\);/s', $plain);
    }

    public function testListAndLocalReadsCaptureOwnedValues(): void
    {
        $code = $this->generate();
        $list = $this->body($code, 'snapshotList');
        self::assertStringContainsString('typephp_try_unpack_next(', $list);
        self::assertStringContainsString('.nextPackedValue(tmp_var_', $list);
        self::assertSame(2, substr_count($list, 'typephp_read_dim_into('));
        $assignment = $this->body($code, 'snapshotAssignment');
        self::assertStringContainsString('typephp_read_dim_into(first, row, ', $assignment);
        self::assertStringContainsString('typephp_read_dim_into(last, row, ', $assignment);
    }
}
