<?php

final class FilteredSumTest extends BaseTest
{
    public function testOnlyPureKeylessIntegerLoopsCanReplay(): void
    {
        global $translator;
        $this->compile('filtered-sums.php');
        $code = file_get_contents($translator->getCppFile(TYPEPHP_ROOT_PATH . '/phpunit/code/filtered-sums.php'));
        self::assertSame(1, substr_count($code, 'typephp_try_fold_integers('));
        self::assertStringContainsString('Step::Stop', $code);
        self::assertStringContainsString('Step::Next', $code);
        self::assertStringContainsString('Step::Retry', $code);
        self::assertStringContainsString('typephp_unset_index(values, key)', $code);
        self::assertStringContainsString('typephp_order_field(', $code);
        self::assertStringContainsString('typephp_array_slice(', $code);
        self::assertStringContainsString('typephp_snapshot_field(', $code);
        self::assertStringContainsString('php::fn::bin2hex(', $code);
        self::assertStringContainsString('typephp_hex2bin_length(', $code);
    }
}
