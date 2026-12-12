<?php

use TypePhp\CompilerTest;

final class LocalStringConstantCodegenTest extends BaseTest
{
    public function testOnlyProvenExpressionsLoseTheirRuntimeWork(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/local-string-constants.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));
        self::assertSame(1, preg_match('/php_unchangedstrings\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('php::concat', $match[1]);
        self::assertStringNotContainsString('php::fn::strlen', $match[1]);
        self::assertStringContainsString('10L', $match[1]);
        self::assertStringContainsString('if (out.str() != ', $match[1]);
        self::assertSame(1, preg_match('/php_mergedstrings\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('php::fn::strlen', $match[1]);
        self::assertStringContainsString('3L', $match[1]);
        self::assertSame(1, preg_match('/php_foreachstrings\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertStringNotContainsString('php::concat', $match[1]);
        self::assertStringContainsString('if (out.str() != ', $match[1]);
        self::assertSame(1, preg_match('/php_mixedstrings\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        self::assertMatchesRegularExpression('/php::concat\(get_str\(\d+\), suffix\)/', $match[1]);
        foreach (['changingstring', 'runtimestrings'] as $name) {
            self::assertSame(1, preg_match('/php_' . $name . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
            self::assertStringContainsString('php::concat', $match[1]);
        }
    }
}
