<?php

use TypePhp\CompilerTest;

final class LoopValueGuardsTest extends BaseTest
{
    public function testLoopGuardsAndFallbacks(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/loop-value-guards.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertStringContainsString('typephp_new_promoted_object(', $code);
        self::assertStringContainsString('.add(sum, row, ', $code);
        self::assertStringContainsString('TypePhpEnumCaseCache ', $code);
        self::assertStringContainsString('typephp_enum_value_strlen_or(', $code);
        self::assertStringContainsString('typephp_enum_value_length(typephp_enum_from(', $code);
        self::assertStringContainsString('TypePhpConstantCache ', $code);
        self::assertStringContainsString('typephp_unpack_scalars(numbers, nullptr, second)', $code);
        self::assertStringContainsString('php::matchMethodReceiver(', $code);
        self::assertStringContainsString('typephp_call_cached(', $code);
    }
}
