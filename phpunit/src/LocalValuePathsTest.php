<?php

use TypePhp\CompilerTest;

final class LocalValuePathsTest extends BaseTest
{
    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/\bphp_' . $name . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testLocalValuesKeepEscapeAndDispatchGuards(): void
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/local-value-paths.php';
        $translator->addFiles([$source]);
        $translator->prepareFile($source);
        $code = file_get_contents($translator->convertFile($source));

        $loop = $this->body($code, 'loopfields');
        self::assertStringContainsString('php::NativeStackSlot<php_valuebuffer>', $loop);
        self::assertStringContainsString('php::NativeStackSlot<php_valuelabel>', $loop);
        self::assertStringContainsString('typephp_store_dim(', $loop);
        self::assertSame(2, substr_count($loop, 'php::copyValue('));
        self::assertStringNotContainsString(' = buffer;', $loop);
        self::assertStringContainsString('(label->name).length()', $loop);
        foreach (['loopunknown', 'loopobject'] as $name) {
            self::assertStringContainsString('php::nativeConstructObject<php_valuebuffer>', $this->body($code, $name));
        }

        $leaf = $this->body($code, 'applyleaf');
        self::assertSame(1, substr_count($leaf, 'php_localproduct('));
        self::assertSame(1, substr_count($leaf, 'typephp_call_cached('));
        self::assertSame(2, substr_count($this->body($code, 'reboundleaf'), 'typephp_call_cached('));
        self::assertStringContainsString('php_parentvalue__value(this_)', $this->body($code, 'childvalue__value'));
        self::assertStringContainsString('typephp_resolve_late_static_method(', $this->body($code, 'childvalue__late'));

        $consumers = $this->body($code, 'integerconsumers');
        self::assertStringContainsString('php::fn::number_format_integer(', $consumers);
        self::assertStringContainsString('typephp_compare_integers(', $consumers);
        self::assertStringContainsString('typephp_dim_strlen(', $consumers);
        self::assertStringContainsString('typephp_array_flip(', $consumers);
    }
}
