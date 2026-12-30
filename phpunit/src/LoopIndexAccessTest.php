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

        self::assertSame(1, substr_count($code, 'typephp_accumulate_counters('));
        self::assertSame(1, substr_count($code, 'typephp_try_update_index<false>('));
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

    public function testPropertyAndReferenceUpdatesRequireStableOperands(): void
    {
        global $translator;
        $this->compile('loop-index-access.php');
        $code = file_get_contents($translator->getCppFile(TYPEPHP_ROOT_PATH . '/phpunit/code/loop-index-access.php'));
        self::assertStringContainsString('probeChildIndex(group, ', $code);
        self::assertStringContainsString('typephp_dim_present(php::detail::probePropertyIndex(owner, ', $code);
        self::assertStringContainsString('typephp_try_append_property(owner, ', $code);
        self::assertStringContainsString('typephp_take_property<false>(owner, ', $code);
        self::assertSame(1, substr_count($code, 'typephp_try_adjust_property_index<'));
        self::assertSame(1, substr_count($code, 'typephp_try_update_references<'));
        self::assertStringContainsString('typephp_try_update_references<true>(rows, row, i, ', $code);
        self::assertStringContainsString('.nextValueRef(value)', $code);
    }

    public function testChildArrayGuardsRequireReplayableArguments(): void
    {
        global $translator;
        $this->compile('loop-child-array.php');
        $code = file_get_contents($translator->getCppFile(TYPEPHP_ROOT_PATH . '/phpunit/code/loop-child-array.php'));
        [$fast, $ordinary] = explode('php::Int php_keepcallbacks(', $code, 2);

        self::assertSame(2, substr_count($fast, 'typephp_array_sum_term('));
        foreach (['typephp_array_sum_term(', 'typephp_implode_length(', 'typephp_replace_array_patch('] as $helper) {
            self::assertStringContainsString($helper, $fast);
            self::assertStringNotContainsString($helper, $ordinary);
        }
    }

    public function testProjectionGuardsRequireMatchingPathsAndConstantChunkSize(): void
    {
        global $translator;
        $this->compile('loop-child-projection.php');
        $code = file_get_contents($translator->getCppFile(TYPEPHP_ROOT_PATH . '/phpunit/code/loop-child-projection.php'));
        [$fast, $ordinary] = explode('php::Int php_keeplookups(', $code, 2);

        foreach (['typephp_try_copy_sum(', 'typephp_try_fold_fields<true>(', 'typephp_try_sum_chunks('] as $helper) {
            self::assertStringContainsString($helper, $fast);
            self::assertStringNotContainsString($helper, $ordinary);
        }
    }

    public function testCrossTableGuardsOnlyUseStableKeysAndOperands(): void
    {
        global $translator;
        $this->compile('loop-table-lookups.php');
        $code = file_get_contents($translator->getCppFile(TYPEPHP_ROOT_PATH . '/phpunit/code/loop-table-lookups.php'));
        [$fast, $ordinary] = explode('php::Int php_readchangingkeys(', $code, 2);

        foreach (['typephp_try_fold_keys(', 'typephp_try_copy_sum(', 'typephp_array_sum_term(', 'typephp_implode_length('] as $helper) {
            self::assertStringContainsString($helper, $fast);
            self::assertStringNotContainsString($helper, $ordinary);
        }
    }
}
