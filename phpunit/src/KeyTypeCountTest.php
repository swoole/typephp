<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

use TypePhp\CompilerTest;

/** @internal @coversNothing */
final class KeyTypeCountTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/key-type-count.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testProvenKeyPredicatesAvoidIntermediateArrays(): void
    {
        $code = $this->generate();
        foreach (['keyCountString', 'keyCountInt', 'keyCountNone', 'keyCountMethod', 'keyCountNamed',
            'keyCountProduced', 'keyCountProperty', 'keycountimport__imported'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::fn::countKeyTypes(', $body);
            self::assertStringNotContainsString('php::fn::array_keys(', $body);
            self::assertStringNotContainsString('php::callArray(', $body);
        }
        self::assertStringContainsString('IS_STRING', $this->body($code, 'keyCountString'));
        self::assertStringContainsString('IS_LONG', $this->body($code, 'keyCountInt'));
        self::assertStringContainsString('IS_NULL', $this->body($code, 'keyCountNone'));
        self::assertStringContainsString('php::copyValue(', $this->body($code, 'keyCountProduced'));
        self::assertStringContainsString('php::copyValue(', $this->body($code, 'keyCountProperty'));
    }

    public function testOtherSignaturesAndUnprovenTargetsKeepTheirCalls(): void
    {
        $code = $this->generate();
        foreach (['keyCountDynamic', 'keyCountFilteredKeys', 'keyCountKeyMode', 'keyCountRecursive',
            'keyCountCallbackAlias', 'keyCountMixed', 'keycountimport__keyAlias', 'keycountshadow__shadow', 'keycountambient__ambient'] as $name) {
            self::assertStringNotContainsString('php::fn::countKeyTypes(', $this->body($code, $name));
        }
    }
}
