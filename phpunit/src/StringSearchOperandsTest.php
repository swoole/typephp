<?php

use TypePhp\CompilerTest;
use TypePhp\Generator\StringLiteralGenerator;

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

        $transforms = $this->body($code, 'transformself');
        foreach (['UpperFirst', 'LowerFirst', 'Upper', 'Lower'] as $op) {
            self::assertStringContainsString("typephp_try_case_in_place<TypePhpStringTransform::$op>(text)", $transforms);
        }
        self::assertSame(2, substr_count($transforms, 'typephp_try_substr_replace_in_place(text, '));
        self::assertSame(2, substr_count($transforms, 'typephp_substr_replace(text, '));
        self::assertStringContainsString('typephp_try_strtr_in_place(text, ', $transforms);
        self::assertStringContainsString('typephp_mixed_strtr(', $transforms);
        self::assertStringNotContainsString('_in_place', $this->body($code, 'transformordinary'));

        $edits = $this->body($code, 'editself');
        self::assertStringContainsString('typephp_try_replace_in_place<3, true>(text, ', $edits);
        self::assertStringContainsString('typephp_try_replace_in_place<0, true>(text, search, replacement)', $edits);
        self::assertStringContainsString('typephp_try_trim_in_place(text, 1, &', $edits);
        self::assertStringContainsString('typephp_try_trim_in_place(text, 2)', $edits);
        self::assertStringContainsString('typephp_try_trim_in_place(text, 3)', $edits);
        self::assertSame(2, substr_count($edits, 'typephp_try_substr_in_place(text, '));
        foreach (['urldecode', 'stripslashes', 'strrev'] as $function) {
            self::assertStringContainsString('typephp_try_' . $function . '_in_place(text)', $edits);
        }
        self::assertStringNotContainsString('_in_place', $this->body($code, 'editordinary'));

        $chain = $this->body($code, 'chainself');
        self::assertSame(4, substr_count($chain, 'static constexpr TypePhpByteMap '));
        self::assertSame(4, substr_count($chain, 'typephp_try_string_chain_in_place(text, '));
        self::assertStringContainsString('static constexpr php::fn::TrimMask ', $chain);
        self::assertStringNotContainsString('typephp_try_string_chain_in_place(', $this->body($code, 'chainordinary'));

        $spans = $this->body($code, 'spanchainself');
        self::assertSame(5, substr_count($spans, 'typephp_try_string_chain_in_place(text, '));
        self::assertSame(3, substr_count($spans, 'typephp_try_string_chain_in_place(text, nullptr, '));
        self::assertStringContainsString('TypePhpTrimSpan{3}, TypePhpSubstrSpan{offset, length}, TypePhpTrimSpan{2}', $spans);
        self::assertStringContainsString('TypePhpTrimSpan{3, &', $spans);
        self::assertStringNotContainsString('typephp_try_string_chain_in_place(', $this->body($code, 'spanchainordinary'));

        $replacements = $this->body($code, 'replacechainself');
        self::assertSame(6, substr_count($replacements, 'typephp_try_string_chain_in_place(text, '));
        self::assertStringContainsString('TypePhpTrimSpan{3}, TypePhpReplaceSpan<0>{search, replacement}', $replacements);
        self::assertStringContainsString('TypePhpReplaceSpan<0>{search, replacement}, TypePhpSubstrSpan{', $replacements);
        self::assertStringContainsString('TypePhpReplaceSpan<3>{', $replacements);
        self::assertStringContainsString('TypePhpReplaceSpan<0, true>{search, replacement}', $replacements);
        self::assertStringContainsString('TypePhpMapSpan{', $replacements);
        self::assertStringContainsString('TypePhpReplaceSpan<2, true>{', $replacements);
        self::assertStringNotContainsString('typephp_try_string_chain_in_place(', $this->body($code, 'replacechainordinary'));

        $arrays = $this->body($code, 'arrayreplaceself');
        self::assertSame(7, substr_count($arrays, 'typephp_try_string_chain_in_place(text, '));
        self::assertSame(7, substr_count($arrays, 'static constexpr TypePhpByteMap '));
        $bytes = pack('C*', ...range(0, 255));
        $cascade = str_replace(['a', 'b', 'a'], ['b', 'c', 'd'], $bytes);
        self::assertStringContainsString(StringLiteralGenerator::escape($cascade), $arrays);
        self::assertStringContainsString(StringLiteralGenerator::escape(str_ireplace(['X', 'y'], ['y', 'z'], $bytes)), $arrays);
        self::assertSame(2, substr_count($arrays, 'TypePhpReplaceSpan<2>{'));
        self::assertStringContainsString('TypePhpMapSpan{', $arrays);
        self::assertStringContainsString('TypePhpTrimSpan{3, &', $arrays);
        self::assertStringNotContainsString('typephp_try_string_chain_in_place(', $this->body($code, 'arrayreplaceordinary'));

        $values = $this->body($code, 'stringchainvalues');
        self::assertSame(5, substr_count($values, 'typephp_string_chain(text, '));
        self::assertStringContainsString('TypePhpReplaceSpan<0>{search, replacement}', $values);
        self::assertStringContainsString('TypePhpTrimSpan{3}', $values);
        self::assertStringNotContainsString('typephp_try_string_chain_in_place(', $values);
        $returned = $this->body($code, 'stringchainreturn');
        self::assertSame(1, substr_count($returned, 'typephp_string_chain(text, nullptr, '));
        self::assertStringContainsString('TypePhpMapSpan{', $returned);
        self::assertStringContainsString('TypePhpReplaceSpan<3>{', $returned);
        self::assertStringContainsString('TypePhpReplaceSpan<2, true>{', $returned);
        self::assertStringNotContainsString('typephp_string_chain(', $this->body($code, 'stringchainfallback'));
    }
}
