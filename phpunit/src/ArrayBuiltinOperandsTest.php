<?php

use TypePhp\CompilerTest;

final class ArrayBuiltinOperandsTest extends BaseTest
{
    private function body(string $code, string $function): string
    {
        self::assertSame(1, preg_match('/php_' . $function . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testArrayResultsAndOrderedReads(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/array-builtin-operands.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));
        $body = $this->body($code, 'arraybuiltinoperands');
        self::assertSame(4, substr_count($body, 'typephp_append_owned_array(out, typephp_array_'));
        self::assertStringContainsString('{php::copyValue(left), typephp_copy_dim(', $body);
        self::assertStringContainsString('typephp_array_reverse(', $body);
        self::assertStringContainsString('typephp_array_slice(', $body);
        $folded = $this->body($code, 'literalpair');
        self::assertStringNotContainsString('array_merge(', $folded);
        self::assertSame(3, substr_count($folded, 'get_literal_array('));
        self::assertStringContainsString('typephp_array_merge(', $this->body($code, 'changingpair'));
        $methods = $this->body($code, 'arraymethods');
        $fallback = $this->body($code, 'ordinaryarraycalls');
        foreach (['merge', 'slice', 'reverse'] as $op) {
            self::assertStringContainsString('typephp_array_' . $op . '(', $methods);
            self::assertStringNotContainsString('typephp_array_' . $op . '(', $fallback);
        }
    }
}
