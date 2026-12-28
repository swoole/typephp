<?php

final class NestedArrayLoopsTest extends BaseTest
{
    public function testOnlyIndependentCounterAndKeyLengthCanBeFolded(): void
    {
        global $translator;
        $this->compile('nested-array-loops.php');
        $code = file_get_contents($translator->getCppFile(TYPEPHP_ROOT_PATH . '/phpunit/code/nested-array-loops.php'));
        self::assertSame(1, substr_count($code, 'typephp_try_sum_counted<php::detail::intMulOverflow>'));
        self::assertSame(1, substr_count($code, 'typephp_try_sum_associative<php::detail::intAddOverflow>'));
        self::assertStringContainsString('typephp_append_nested_dim(', $code);
        self::assertStringContainsString('typephp_unset_nested_index(', $code);
        self::assertStringContainsString('typephp_isset_dim(data, ', $code);
        self::assertStringContainsString('php::detail::probeDim(row.unwrap_ptr()', $code);
        self::assertSame(2, substr_count($code, 'typephp_truthy_dim('));
        self::assertStringNotContainsString('php::toString(((i)', $code);
    }
}
