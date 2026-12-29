<?php

use TypePhp\CompilerTest;

final class RowBuiltinTest extends BaseTest
{
    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php_' . $name . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testRowProbesRequirePureOperandsAndGlobalBuiltins(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $file = TYPEPHP_ROOT_PATH . '/phpunit/code/row-builtins.php';
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        $code = file_get_contents($translator->convertFile($file));

        $fast = $this->body($code, 'rowprobes');
        $ordinary = $this->body($code, 'normalrowcalls');
        $shadow = $this->body($code, 'rowoverride__check');
        self::assertStringContainsString('typephp_mixed_array_is_list(', $fast);
        foreach (['php::fn::countFilteredValues', 'typephp_detail::sliceRange', 'zend_hash_exists(table', 'intMulOverflow', 'intAddOverflow',
                  'zend_string_equals', 'HT_IS_WITHOUT_HOLES', 'typephp_integer_dim(', 'intSubOverflow'] as $op) {
            self::assertStringContainsString($op, $fast);
            self::assertStringNotContainsString($op, $ordinary);
            self::assertStringNotContainsString($op, $shadow);
        }
        self::assertSame(4, substr_count($ordinary, 'php_sideeffect('));
        self::assertStringContainsString('php::call(', $fast);
    }
}
