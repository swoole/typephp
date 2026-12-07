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
final class RuntimeArrayResultTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler=CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator=$compiler;
        $source=TYPEPHP_ROOT_PATH . '/phpunit/code/runtime-array-result.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $m));
        return $m[1];
    }

    public function testKnownArrayResultsUseTypedBridge(): void
    {
        $code=$this->generate();
        foreach (['runtimeUnique', 'runtimeFilter', 'runtimeEmptyArgs', 'runtimeNamed', 'runtimeUnpacked', 'runtimearrayimports__values'] as $name) {
            self::assertStringContainsString('php::callArray(', $this->body($code, $name));
        }
    }

    public function testUnionDynamicAndNamespaceResolutionRemainUnchanged(): void
    {
        $code=$this->generate();
        foreach (['runtimeUnion', 'runtimeDynamic', 'runtimearrayshadow__values', 'runtimearrayambient__values'] as $name) {
            self::assertStringNotContainsString('php::callArray(', $this->body($code, $name));
        }
    }
}
