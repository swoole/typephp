<?php

final class GuardedKeyProjectionsTest extends BaseTest
{
    public function testOnlyIndependentArrayLoopsUseTheGuards(): void
    {
        $this->compile('guarded-key-projections.php');
        global $translator;
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/guarded-key-projections.php';
        $code = file_get_contents($translator->getCppFile($file));
        self::assertSame(2, substr_count($code, 'typephp_try_project_keys('));
        self::assertSame(1, substr_count($code, 'typephp_try_sum_range('));
        self::assertStringContainsString('typephp_try_sum_range(matrix, col, width, sum, index)', $code);
        self::assertSame(2, substr_count($code, 'typephp_copy_for_write('));
        self::assertStringContainsString('typephp_copy_for_write(out, source, index)', $code);
        self::assertSame(1, substr_count($code, 'typephp_integer_dim(php::detail::probePropertyIndex('));
    }
}
