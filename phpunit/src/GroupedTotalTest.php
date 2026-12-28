<?php

use TypePhp\CompilerTest;

final class GroupedTotalTest extends BaseTest
{
    public function testCheckedTotalsKeepOperandSnapshotsAndLateVariableKeys(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/group-totals.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_groupedtotals\([^\n]*\) \{(.*?)\n\}/s', $code, $totals));
        self::assertSame(1, preg_match('/php_dynamictotals\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(3, substr_count($totals[1], 'return php::copyValue(sum)'));
        self::assertStringContainsString('intAddOverflow(a.value, b.value', $totals[1]);
        self::assertStringContainsString('intSubOverflow(a.value, b.value', $totals[1]);
        self::assertStringContainsString('Undefined array key', $totals[1]);
        self::assertMatchesRegularExpression(
            '/ValueCapture (tmp_var_\d+)\{.*?typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?intAddOverflow.*?typephp_store_dim\(\w+, \1\.get\(\)/s',
            $totals[1],
        );
        self::assertMatchesRegularExpression(
            '/intSubOverflow.*?php::copyValue\(sum\).*?auto&& \w+ = out;\s+php::detail::ValueCapture \w+\{php::copyValue\(key\)/s',
            $totals[1],
        );
        self::assertStringContainsString('if (!slot || Z_TYPE_P(slot) <= IS_NULL) fallback();', $totals[1]);
        self::assertStringNotContainsString('return php::copyValue(sum)', $other[1]);
    }
}
