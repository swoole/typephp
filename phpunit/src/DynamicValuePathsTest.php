<?php

use TypePhp\CompilerTest;

final class DynamicValuePathsTest extends BaseTest
{
    public function testDynamicGuardsAndResolvedCallTargets(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/dynamic-value-paths.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertStringContainsString('TypePhpClassNameCache ', $code);
        self::assertStringContainsString('typephp_instanceof_name(obj, className, &', $code);
        self::assertSame(1, substr_count($code, 'typephp_function_closure('));
        self::assertStringContainsString('php_localdifference(php::toInt(i)', $code);
        self::assertStringContainsString('typephp_call_cached(callback, ', $code);
        self::assertStringContainsString('typephp_unpack_keys(data, ', $code);
        self::assertStringContainsString('typephp_read_dim_into(x, ', $code);
        self::assertSame(2, substr_count($code, 'zend_string *const '));
        self::assertStringContainsString('typephp_unset_index(data, ', $code);
        self::assertStringContainsString('typephp_accumulate_integers(total, ', $code);
    }

    public function testTernaryCannotBoxNativePointerAsBoolean(): void
    {
        $this->exec('Native object ternary branches require a common Native class or null', 'native-ternary-mixed-models.php');
    }
}
