<?php

namespace TypePhp\Tests\NativeClass;

use PHPUnit\Framework\TestCase;
use TypePhp\CompilerTest;

final class NativeContainerForeachMethodCallTest extends TestCase
{
    public function testNativeContainerForeachElementCanCallInstanceMethod(): void
    {
        global $translator;

        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/native-container-foreach-method-call.php';
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $cppFile = $compiler->convertFile($source);
        $code = file_get_contents($cppFile);

        self::assertIsString($code);
        self::assertStringContainsString(
            'php::nativeRequireObject(item, "NativeForeachMethodItem")->doubled()',
            $code,
        );
        self::assertStringNotContainsString('zend_call_method', $code);
    }
}
