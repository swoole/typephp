<?php

use TypePhp\CompilerTest;

final class GroupStatsTest extends BaseTest
{
    public function testNestedTotalsKeepOwnedKeysAndValuesBeforeFetchingWritableGroup(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/group-stats.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_groupstats\([^\n]*\) \{(.*?)\n\}/s', $code, $stats));
        self::assertSame(1, preg_match('/php_otherstats\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        self::assertSame(2, substr_count($stats[1], 'return php::copyValue(sum)'));
        self::assertStringContainsString('else if (Z_TYPE_P(slot) <= IS_NULL) store();', $stats[1]);
        self::assertStringContainsString('if (!slot || Z_TYPE_P(slot) <= IS_NULL) fallback();', $stats[1]);
        self::assertMatchesRegularExpression(
            '/ValueCapture (tmp_var_\d+)\{.*?typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?php::copyValue\(sum\).*?typephp_writable_dim\(\w+, \1\.get\(\)/s',
            $stats[1],
        );
        self::assertMatchesRegularExpression(
            '/typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?php::copyValue\(key\).*?typephp_writable_dim.*?\.isArray\(\) && .*?DimUpdate::Subtract>/s',
            $stats[1],
        );
        self::assertStringContainsString('DimUpdate::Add>', $stats[1]);
        self::assertStringNotContainsString('DimUpdate::Add>', $other[1]);
        self::assertStringNotContainsString('auto store, auto fallback', $other[1]);
        self::assertStringNotContainsString('if (!slot || Z_TYPE_P(slot) <= IS_NULL) fallback();', $other[1]);
    }
}
