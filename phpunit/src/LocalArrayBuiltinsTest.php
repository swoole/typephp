<?php

use TypePhp\CompilerTest;

final class LocalArrayBuiltinsTest extends BaseTest
{
    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php_' . $name . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testLocalMutationsAndPointerReads(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/local-array-builtins.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));

        $locals = $this->body($code, 'stacklocals');
        self::assertStringNotContainsString('RefWrap', $locals);
        self::assertStringContainsString('php::fn::array_push(stack, value, stack)', $locals);
        foreach (['Pop', 'Shift', 'Reset', 'Next', 'End', 'Prev', 'Current', 'Key'] as $op) {
            self::assertStringContainsString('out.appendValue(typephp_array_op<TypePhpArrayOp::' . $op . '>', $locals);
        }
        $methods = $this->body($code, 'stackmethods');
        self::assertStringContainsString('php::fn::array_push(queue, item)', $methods);
        $mixed = $this->body($code, 'stackmixed');
        self::assertStringContainsString('typephp_array_push(', $mixed);
        foreach (['Pop', 'Shift'] as $op) {
            self::assertStringContainsString('typephp_array_op<TypePhpArrayOp::' . $op . '>', $methods);
            self::assertStringContainsString('typephp_array_op<TypePhpArrayOp::' . $op . '>', $mixed);
        }
        $mutations = $this->body($code, 'mutatebuiltins');
        self::assertStringNotContainsString('RefWrap', $mutations);
        self::assertSame(2, substr_count($mutations, 'php::fn::array_unshift('));
        self::assertSame(2, substr_count($mutations, 'php::fn::array_splice('));
        self::assertStringContainsString('php::fn::shuffle(items)', $mutations);
        self::assertSame(8, substr_count($mutations, 'php::BuiltinArrayRef(items).arg()'));
        self::assertStringContainsString('php::BuiltinArrayRef(keys).arg()', $mutations);
        $fallback = $this->body($code, 'mutationfallback');
        self::assertStringNotContainsString('BuiltinArrayRef', $fallback);
        self::assertStringContainsString('RefWrap', $fallback);
        $ordinary = $this->body($code, 'stackordinary');
        self::assertSame(2, substr_count($ordinary, 'typephp_array_push_values('));
        foreach (['typephp_array_op<', 'php::fn::array_push(', 'typephp_array_push('] as $call) {
            self::assertStringNotContainsString($call, $ordinary);
        }
    }
}
