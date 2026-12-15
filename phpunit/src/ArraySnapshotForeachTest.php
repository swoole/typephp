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

        $typed = $this->body($code, 'snapshotMixedTyped');
        self::assertStringContainsString('.next()', $typed);
        self::assertStringContainsString('.value()', $typed);
        self::assertStringContainsString('php::toInt(', $typed);
    }

    public function testTargetBindingAndScalarConversionsRemainExplicit(): void
    {
        $code = $this->generate();
        self::assertStringContainsString('.nextPackedValue(v)', $this->body($code, 'snapshotValues'));
        self::assertStringContainsString('.nextKeyValue(k, v)', $this->body($code, 'snapshotKeys'));
        self::assertStringContainsString('.nextKeyValue(v, v)', $this->body($code, 'snapshotSame'));
        $typed = $this->body($code, 'snapshotTyped');
        self::assertStringContainsString('.next()', $typed);
        self::assertStringContainsString('.value()', $typed);
        self::assertStringContainsString('php::toInt(', $typed);
    }
}
