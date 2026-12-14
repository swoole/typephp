<?php

use TypePhp\CompilerBase;
use TypePhp\CompilerTest;

final class NextHotPathStorageTest extends BaseTest
{
    private function generate(): array
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $compiler->setBuildMode(CompilerBase::BUILD_MODE_BIN);
        $compiler->setTargetName('next_hotpath_storage');
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/next-hotpath-storage.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $compiler->convert([$source]);
        return [(string)file_get_contents($compiler->getCppFile($source)),
            (string)file_get_contents($compiler->getBuildDir() . '/extension-next_hotpath_storage.cc')];
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . $name . '\([^\n]*\) \{(.*?)\n\}(?=\n|$)/s', $code, $match));
        return $match[1];
    }

    public function testTemplatesHaveRequestLifetimeAndUsesOwnValues(): void
    {
        [$code, $extension] = $this->generate();
        $literal = $this->body($code, 'sharedliteral');
        self::assertStringContainsString('get_literal_array(', $literal);
        self::assertStringContainsString('return php::Array(*slot)', $literal);
        self::assertStringContainsString('slot == nullptr', $literal);
        self::assertStringNotContainsString('php::Array value', $this->body($code, 'localliteral'));
        self::assertStringNotContainsString('get_literal_array(', $this->body($code, 'dynamicliteral'));
        self::assertStringContainsString('php::Var literal_array_map[', $extension);
        self::assertStringContainsString('static THREAD_LOCAL php_request_cache_storage *php_request_cache', $extension);
        self::assertStringContainsString('delete php_request_cache;', $extension);
    }

    public function testOnlyStaticallyBoundClassConstantsShareArrayTemplates(): void
    {
        [$code] = $this->generate();
        $layout = $this->body($code, 'layoutliteral');
        self::assertSame(1, substr_count($layout, 'get_literal_array('));
        self::assertStringContainsString('return php::Array(*slot)', $layout);
        foreach (['layoutdefaults__late', 'dynamicclassliteral', 'dynamicnameliteral'] as $function) {
            self::assertStringNotContainsString('get_literal_array(', $this->body($code, $function));
        }
    }

    public function testConstantPrefixesRemoveLocalsAndIntermediateArrayViews(): void
    {
        [$code] = $this->generate();
        $folded = $this->body($code, 'foldedprefix');
        self::assertStringNotContainsString('php::Array rows', $folded);
        self::assertStringNotContainsString('php::toArray(', $folded);
        self::assertStringNotContainsString('.item(', $folded);
        self::assertSame(1, substr_count($folded, '.get('));
        self::assertStringContainsString('php::Array rows', $this->body($code, 'dynamicprefix'));
        self::assertStringContainsString('php::Array rows', $this->body($code, 'compactprefix'));
    }

}
