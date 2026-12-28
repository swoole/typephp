<?php

use TypePhp\CompilerTest;

final class RowCounterTest extends BaseTest
{
    public function testDiscardedUpdatesOwnTheComputedKeysBeforeWriting(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-counters.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        self::assertSame(1, preg_match('/php_rowcounters\([^\n]*\) \{(.*?)\n\}/s', $code, $updates));
        self::assertSame(1, preg_match('/php_othercounters\([^\n]*\) \{(.*?)\n\}/s', $code, $other));
        foreach (['Increment', 'Decrement', 'Add', 'Subtract'] as $operation) {
            self::assertStringContainsString('typephp_update_dim<php::DimUpdate::' . $operation . '>', $updates[1]);
        }
        self::assertMatchesRegularExpression(
            '/ValueCapture (tmp_var_\d+)\{.*?typephp_detail::copyOffsetOperand\(row, tmp_var_\d+\).*?Increment>\(out, \1\.get\(\)\)/s',
            $updates[1],
        );
        self::assertStringContainsString('typephp_copy_nested_dim(', $updates[1]);
        self::assertMatchesRegularExpression(
            '/php::copyValue\(typephp_field_or\(.*?php::copyValue\(step\).*?DimUpdate::Subtract>/s',
            $updates[1],
        );
        self::assertStringNotContainsString('typephp_update_dim<', $other[1]);
    }
}
