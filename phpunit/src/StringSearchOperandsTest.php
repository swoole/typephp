<?php

use TypePhp\CompilerTest;

final class StringSearchOperandsTest extends BaseTest
{
    private function body(string $code, string $function): string
    {
        self::assertSame(1, preg_match('/php_' . $function . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testStringSearchOperandsAndFallbacks(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/string-search-operands.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $code = file_get_contents($compiler->convertFile($source));

        $values = $this->body($code, 'searchvalues');
        foreach (['strpos', 'strrpos', 'strstr'] as $name) {
            self::assertStringContainsString('out.appendValue(typephp_mixed_search<php::fn::' . $name . '>', $values);
        }
        self::assertStringContainsString('typephp_copy_dim(', $values);
        self::assertStringContainsString('out.appendValue(typephp_search_property<php::fn::stripos>', $values);
        $methods = $this->body($code, 'searchmethods');
        self::assertStringContainsString('php::fn::strpos(', $methods);
        $fallback = $this->body($code, 'searchfallbacks');
        self::assertStringNotContainsString('typephp_mixed_search<', $fallback);
        self::assertStringNotContainsString('typephp_search_property<', $fallback);
        foreach (['typephp_substr_count(', 'typephp_mixed_replace('] as $helper) {
            self::assertStringContainsString($helper, $values);
            self::assertStringContainsString($helper, $methods);
            self::assertStringNotContainsString($helper, $fallback);
        }

        $self = $this->body($code, 'replaceself');
        self::assertSame(3, substr_count($self, 'typephp_try_replace_in_place'));
        self::assertSame(3, substr_count($self, 'typephp_mixed_replace('));
        self::assertStringContainsString('typephp_try_replace_in_place<3>(text, ', $self);
        self::assertStringContainsString('typephp_try_replace_in_place<1>(text, ', $self);
        self::assertStringContainsString('typephp_try_replace_in_place(text, search, replacement)', $self);
        self::assertStringNotContainsString('zend_string_forget_hash_val(', $self);
        $mixed = $this->body($code, 'replacemixed');
        self::assertStringContainsString('typephp_try_replace_in_place<2>(text, ', $mixed);
        self::assertStringNotContainsString('typephp_try_replace_in_place', $this->body($code, 'replaceordinary'));
    }
}
