<?php

use TypePhp\CompilerTest;

final class LoopIndexAccessTest extends BaseTest
{
    public function testReadGuardsAndLiteralBasePrefixes(): void
    {
        $this->compile('loop-read-consumers.php');
        global $translator;
        $code = file_get_contents($translator->getCppFile(TYPEPHP_ROOT_PATH . '/phpunit/code/loop-read-consumers.php'));

        self::assertStringContainsString('typephp_try_sum_associative(map, ', $code);
        self::assertStringContainsString('typephp_try_sum_property(items, ', $code);
        self::assertStringContainsString('typephp_try_unset_property_key(owner, ', $code);
        self::assertStringContainsString('probePropertyIndex(owner, ', $code);
        self::assertStringContainsString('typephp_probe_integer_dim(items, i)', $code);
        self::assertStringContainsString('typephp_empty_dim(map, ', $code);
        self::assertStringContainsString('typephp_count_field(php::fn::count, map, 0L)', $code);
        self::assertStringContainsString('typephp_repeat_length(text, n)', $code);
        foreach ([1, 3, 4] as $bits) {
            self::assertSame(1, substr_count($code, "prefixed_base_decode<{$bits}>("));
        }
        self::assertSame(2, substr_count($code, 'php::fn::hexdec('));
    }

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
