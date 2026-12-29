<?php

use TypePhp\CompilerTest;

final class GroupUpdateTest extends BaseTest
{
    public function testGroupedCounterGuardsAndOperandOrder(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/group-updates.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_updatecounters\([^\n]*\) \{(.*?)\n\}/s', $code, $updates));
        self::assertSame(1, preg_match('/php_otherupdates\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        $body = $updates[1];
        self::assertStringContainsString('DimUpdate::Increment>', $body);
        self::assertStringContainsString('DimUpdate::Decrement>', $body);
        self::assertSame(3, substr_count($body, 'typephp_try_update_nested<'));
        self::assertStringContainsString('typephp_try_update_nested<php::detail::intAddOverflow>', $body);
        self::assertStringContainsString('typephp_try_update_nested<php::detail::intSubOverflow>', $body);
        self::assertMatchesRegularExpression(
            '/typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?php::copyValue\(step\).*?intSubOverflow.*?typephp_writable_dim/s',
            $body,
        );
        self::assertMatchesRegularExpression(
            '/php::copyValue\(typephp_field_or\(.*?php::copyValue\(key\).*?typephp_try_update_nested/s',
            $body,
        );
        self::assertStringNotContainsString('typephp_update_dim<', $other[1]);
        self::assertStringNotContainsString('typephp_try_update_nested', $other[1]);
    }
}
