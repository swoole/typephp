<?php

use TypePhp\CompilerTest;

final class PropertyAndArrayProbesTest extends BaseTest
{
    public function testGuardedPropertyAndArrayOperations(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/property-and-array-probes.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertStringContainsString('typephp_field_or(0L, ', $code);
        self::assertStringContainsString('typephp_int_add(total, ', $code);
        self::assertSame(1, substr_count($code, 'typephp_isset_magic_property_direct('));
        self::assertSame(1, substr_count($code, 'typephp_array_intersect_key('));
        self::assertMatchesRegularExpression('/php::newObject\([^\n]+php::BuiltinArgs/', $code);
    }
}
