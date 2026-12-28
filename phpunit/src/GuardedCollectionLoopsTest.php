<?php

final class GuardedCollectionLoopsTest extends BaseTest
{
    public function testGuardsRequirePureReadersAndIndependentBounds(): void
    {
        global $translator;
        $this->compile('guarded-collection-loops.php');
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/guarded-collection-loops.php';
        $code = file_get_contents($translator->getCppFile($file));
        self::assertSame(2, substr_count($code, 'php::detail::probePropertyIndex('));
        self::assertSame(1, substr_count($code, 'typephp_try_project_property('));
        self::assertSame(1, substr_count($code, 'typephp_try_count_property('));
        self::assertSame(1, substr_count($code, 'typephp_try_fold_integers('));
        self::assertStringContainsString('typephp_try_sum_range(rows, index, rows, sum)', $code);
        self::assertStringNotContainsString('(n).str()', $code);
    }
}
