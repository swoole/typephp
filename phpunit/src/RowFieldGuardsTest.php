<?php

final class RowFieldGuardsTest extends BaseTest
{
    public function testOnlyIndependentRowOperationsCanDeferTheirWrites(): void
    {
        global $translator;
        $this->compile('row-field-guards.php');
        $code = file_get_contents($translator->getCppFile(TYPEPHP_ROOT_PATH . '/phpunit/code/row-field-guards.php'));
        self::assertSame(1, substr_count($code, 'typephp_try_sum_rows('));
        self::assertSame(1, substr_count($code, 'typephp_try_find_row('));
        self::assertSame(1, substr_count($code, 'typephp_try_index_rows('));
        self::assertStringContainsString('nextPackedValue(item)', $code);
    }
}
