<?php

use TypePhp\CompilerTest;

/** @internal @coversNothing */
final class ContextConsumersTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/context-consumers.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testStrictPredicatesEliminateProducerResults(): void
    {
        $code = $this->generate();
        foreach (['contextPrefix', 'contextSlicePrefix'] as $name) {
            self::assertStringContainsString('php::fn::str_starts_with(', $this->body($code, $name));
        }
        self::assertStringContainsString('php::fn::strncasecmp(', $this->body($code, 'contextInsensitive'));
        self::assertStringContainsString('php::fn::str_ends_with(', $this->body($code, 'contextSliceSuffix'));
        $membership = $this->body($code, 'contextmembership__small');
        self::assertStringContainsString('zend_string_equals_literal(', $membership);
        self::assertStringNotContainsString('php::call(', $membership);
        self::assertStringContainsString('php::call(', $this->body($code, 'contextmembership__loose'));
        self::assertStringNotContainsString('php::fn::str_starts_with(', $this->body($code, 'contextLoose'));
        self::assertStringNotContainsString('php::fn::str_starts_with(', $this->body($code, 'contextOffset'));
    }

    public function testStringCompositionsKeepUnprovenAndCountedCalls(): void
    {
        $code = $this->generate();
        self::assertStringContainsString('php::fn::deleteBytes(', $this->body($code, 'contextDelete'));
        foreach (['contextNotBytes', 'contextCounted'] as $name) {
            self::assertStringNotContainsString('php::fn::deleteBytes(', $this->body($code, $name));
        }
        foreach (['contextReverse', 'contextReverseMethod'] as $name) {
            self::assertStringContainsString('php::fn::trimCase(', $this->body($code, $name));
        }
        self::assertStringNotContainsString('php::fn::trimCase(', $this->body($code, 'contextCustom'));
    }

    public function testTokenFastPathPreservesEffectsAndSilentReadFallback(): void
    {
        $code = $this->generate();
        foreach (['contextToken', 'contextKey'] as $name) {
            self::assertStringContainsString('php::fn::explodeItem(', $this->body($code, $name));
        }
        self::assertStringContainsString('php::copyValue(1.5)', $this->body($code, 'contextFloatIndex'));
        foreach (['contextOverflowLimit', 'contextNegatedLimit'] as $name) {
            self::assertStringNotContainsString('php::fn::explodeItem(', $this->body($code, $name));
        }
        $effect = $this->body($code, 'contextEffect');
        self::assertStringContainsString('php::fn::ExplodeTokens ', $effect);
        self::assertStringContainsString('php::copyValue(', $effect);
        self::assertLessThan(strpos($effect, 'php_contextindex('), strpos($effect, 'php::fn::ExplodeTokens '));
        self::assertStringNotContainsString('php::fn::explodeItem(', $this->body($code, 'contextTokenSilent'));
    }

    public function testMergeReuseRequiresAnOwnedLocalAssignmentAndPureRhs(): void
    {
        $code = $this->generate();
        self::assertStringContainsString('php::fn::arrayMergeAssign(', $this->body($code, 'contextMerge'));
        foreach (['contextMergeArgument', 'contextMergeCall', 'contextMergeExpression'] as $name) {
            self::assertStringNotContainsString('php::fn::arrayMergeAssign(', $this->body($code, $name));
        }
        self::assertStringContainsString('typephp_merge_list_chunk(', $this->body($code, 'contextMergeBatches'));
        $call = $this->body($code, 'contextMergeCall');
        self::assertStringContainsString('typephp_array_merge(', $call);
        self::assertStringContainsString('php::copyValue(out)', $call);
        self::assertLessThan(strpos($call, 'php_contextmergeeffect('), strpos($call, 'php::copyValue(out)'));
        $loop = $this->body($code, 'contextMergeLoopCall');
        self::assertSame(1, substr_count($loop, 'typephp_merge_list_chunk('));
        self::assertSame(1, substr_count($loop, 'php_contextmergeeffect('));
        self::assertStringContainsString('php::copyValue(out)', $loop);
        self::assertLessThan(strpos($loop, 'php_contextmergeeffect('), strpos($loop, 'php::copyValue(out)'));
        self::assertStringNotContainsString('typephp_merge_list_chunk(', $this->body($code, 'contextMergeOtherWrites'));
    }
}
