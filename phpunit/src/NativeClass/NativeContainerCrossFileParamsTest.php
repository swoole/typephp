<?php

namespace TypePhp\Tests\NativeClass;

use PHPUnit\Framework\TestCase;
use TypePhp\CompilerTest;

final class NativeContainerCrossFileParamsTest extends TestCase
{
    public function testNativeContainerParamsAcceptClassDeclaredInLaterFile(): void
    {
        global $translator;

        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $directory = TYPEPHP_ROOT_PATH . '/phpunit/code/native-container-cross-file-params/';
        // The function signatures precede the Native class declaration file.
        $files = [$directory . 'functions.php', $directory . 'item.php', $directory . 'main.php'];
        $compiler->addFiles($files);
        $compiler->discoverNativeClassDeclarations($files);
        foreach ($files as $file) {
            $compiler->prepareFile($file);
        }
        foreach ($files as $file) {
            $compiler->convertFile($file);
        }

        $this->addToAssertionCount(1);
    }
}
