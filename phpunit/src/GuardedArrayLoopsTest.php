<?php

final class GuardedArrayLoopsTest extends BaseTest
{
    public function testOnlyStableOffsetsAndIndependentCursorsCanBeGrouped(): void
    {
        $this->compile('guarded-array-loops.php');
        global $translator;
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/guarded-array-loops.php';
        $code = file_get_contents($translator->getCppFile($file));
        foreach (['typephp_try_packed_transfers(', 'typephp_try_index_range(', 'typephp_try_sum_range('] as $guard) {
            self::assertSame(1, substr_count($code, $guard), $guard);
        }
        self::assertStringContainsString('typephp_try_packed_transfers(row, ', $code);
        self::assertStringContainsString('typephp_try_index_range(rows, i, index, ', $code);
        self::assertStringContainsString('typephp_try_sum_range(data, i, limit, total)', $code);
        self::assertStringNotContainsString(' = typephp_assign_string_dim(', $code);
    }
}
