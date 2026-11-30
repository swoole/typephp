<?php

use TypePhp\CompilerTest;

final class MatchLoweringTest extends BaseTest
{
    public function testDispatchUsesProvenStorageAndKeepsDynamicFallback(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/match-lowering.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));
        $body = static function (string $name) use ($code): string {
            self::assertSame(1, preg_match('/php::Int php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
            return $match[1];
        };

        $integer = $body('matchInteger');
        self::assertStringContainsString('switch (', $integer);
        self::assertMatchesRegularExpression('/case 2L{1,2}:/', $integer);
        self::assertStringNotContainsString('php::Var ', $integer);
        self::assertStringNotContainsString('php::same(', $integer);

        foreach (['matchMixed', 'matchDuplicate', 'matchDeclaredZendProperty'] as $name) {
            $fallback = $body($name);
            self::assertStringNotContainsString('switch (', $fallback);
            self::assertStringContainsString($name === 'matchDuplicate' ? ' == ' : 'php::same(', $fallback);
        }
        $strict = $body('matchStrict');
        self::assertStringContainsString('static_cast<void>(', $strict);
        self::assertStringNotContainsString('php::same(', $strict);
        foreach (['matchFloat', 'matchBoolean'] as $name) {
            $native = $body($name);
            self::assertStringNotContainsString('php::Var ', $native);
            self::assertStringNotContainsString('php::same(', $native);
        }
    }
}
