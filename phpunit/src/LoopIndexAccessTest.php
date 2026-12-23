<?php

use TypePhp\CompilerTest;

final class LoopIndexAccessTest extends BaseTest
{
    public function testOnlyAdjacentReadsOfTheSameSlotCanUseTheCheckedStoreResult(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/loop-index-access.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(2, substr_count($code, 'typephp_store_property_index('));
        self::assertSame(2, substr_count($code, 'typephp_coalesce_integer('));
        self::assertSame(1, substr_count($code, ' = typephp_store_property_index('));
        self::assertSame(1, substr_count($code, ' = typephp_coalesce_integer('));
        self::assertStringContainsString('typephp_add_property_index(', $code);
        self::assertStringContainsString('.writeAt(rows, ', $code);
        self::assertStringContainsString('.addAt(sum, rows, ', $code);
        self::assertStringContainsString('php::concatAffixes(', $code);
        self::assertStringContainsString('typephp_mixed_strlen(', $code);
        self::assertStringContainsString('php::callStaticMethod(', $code);
    }
}
