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
        self::assertSame(3, substr_count($body, '!writable(root)'));
        self::assertSame(3, substr_count($body, '!writable(group)'));
        self::assertStringContainsString('IS_ARRAY_IMMUTABLE', $body);
        self::assertStringContainsString('zend_symtable_find(table, Z_STR_P(index))', $body);
        self::assertStringContainsString('intAddOverflow(Z_LVAL_P(slot)', $body);
        self::assertStringContainsString('intSubOverflow(Z_LVAL_P(slot)', $body);
        self::assertMatchesRegularExpression(
            '/typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?php::copyValue\(step\).*?intSubOverflow.*?typephp_writable_dim/s',
            $body,
        );
        self::assertMatchesRegularExpression(
            '/php::copyValue\(typephp_field_or\(.*?php::copyValue\(key\).*?!writable\(root\)/s',
            $body,
        );
        self::assertStringNotContainsString('typephp_update_dim<', $other[1]);
        self::assertStringNotContainsString('!writable(group)', $other[1]);
    }
}
