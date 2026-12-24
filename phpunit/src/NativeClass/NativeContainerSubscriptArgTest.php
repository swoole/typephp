<?php

namespace TypePhp\Tests\NativeClass;

use PHPUnit\Framework\TestCase;
use TypePhp\CompilerTest;

final class NativeContainerSubscriptArgTest extends TestCase
{
    public function testNativeContainerSubscriptPassesTypedPointerWithoutObjectBoxing(): void
    {
        global $translator;

        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/native-container-subscript-native-arg.php';
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $cppFile = $compiler->convertFile($source);
        $code = file_get_contents($cppFile);

        self::assertIsString($code);
        self::assertStringContainsString('php_nativesubscriptargitem *item', $code);
        self::assertStringContainsString('offsetGet(', $code);
        self::assertStringNotContainsString('php::toObject(', $code);
    }
}
