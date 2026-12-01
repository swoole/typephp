<?php

use TypePhp\CompilerTest;

final class ArrayAppendCodegenTest extends BaseTest
{
    public function testObjectAppendStoresDoNotRequireWritableSlots(): void
    {
        global $translator;
        $contents = file_get_contents(TYPEPHP_ROOT_PATH . '/tests/compiler/array/array-access-append-receivers.phpt');
        $source = explode('--EXPECT--', explode('--FILE--', $contents, 2)[1], 2)[0];
        $directory = sys_get_temp_dir() . '/typephp-append-codegen-' . bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        $file = $directory . '/fixture.php';
        file_put_contents($file, trim($source));
        try {
            $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
            $translator = $compiler;
            $compiler->addFiles([$file]);
            $compiler->prepareFile($file);
            $code = file_get_contents($compiler->convertFile($file));
            self::assertIsString($code);
            self::assertStringNotContainsString('.newItem()', $code,
                'By-value append stores must not request replacement slots from ArrayAccess');
            self::assertSame(2, substr_count($code, '.fetchAppendForWrite()'),
                'Intermediate [] receivers must accept an object returned by value');
            self::assertMatchesRegularExpression('/\.offsetSet\(php::null, /', $code);
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }
}
