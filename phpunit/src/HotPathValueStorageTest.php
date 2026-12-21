<?php

use TypePhp\CompilerTest;

final class HotPathValueStorageTest extends BaseTest
{
    private string $code;

    protected function setUp(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/hotpath-value-storage.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $this->code = file_get_contents($compiler->convertFile($source));
    }

    private function body(string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $this->code, $match));
        return $match[1];
    }

    public function testLiteralMembershipAvoidsArraysAndKeepsStrictMixedComparisons(): void
    {
        foreach (['setInt', 'setString', 'setMixed'] as $name) {
            $body = $this->body($name);
            self::assertStringNotContainsString('php::Array{', $body);
            self::assertStringNotContainsString('php::fn::in_array(', $body);
        }
        self::assertStringContainsString('.equals(', $this->body('setString'));
        self::assertStringNotContainsString('php::copyValue(', $this->body('setMixed'));
        self::assertStringContainsString('php::copyValue(', $this->body('setMixedRead'));
        self::assertStringContainsString('.isInt()', $this->body('setMixed'));
        self::assertStringContainsString('.isString()', $this->body('setMixed'));
        self::assertStringContainsString('Z_STR_P(', $this->body('setMixed'));
        self::assertStringNotContainsString('.str()', $this->body('setMixed'));
        foreach (['setLoose', 'setLarge'] as $name) {
            self::assertStringContainsString('php::fn::in_array(', $this->body($name));
        }
        self::assertStringNotContainsString('.equals(', $this->body('setNamed'));
    }

    public function testLooseMembershipOnlyUsesExactComparisonsForCompatibleValues(): void
    {
        foreach (['looseString', 'looseInt', 'looseLower'] as $name) {
            $body = $this->body($name);
            self::assertStringNotContainsString('get_literal_array(', $body);
            self::assertStringNotContainsString('php::fn::in_array(', $body);
        }
        self::assertSame(1, substr_count($this->body('looseLower'), 'typephp_transform_string<'));
        foreach (['looseField' => 'IS_STRING', 'looseProperty' => 'IS_LONG'] as $name => $tag) {
            $body = $this->body($name);
            self::assertStringContainsString('typephp_literal_contains<' . $tag . '>', $body);
            self::assertStringNotContainsString('typephp_read_', $body);
        }
        foreach (['looseNumeric', 'looseHeterogeneous'] as $name) {
            self::assertStringContainsString('php::fn::in_array(', $this->body($name));
        }
    }

    public function testStringMembershipUsesBytesWithoutConstructingLiteralStrings(): void
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        (new ReflectionProperty($compiler, 'noLiteralStrings'))->setValue($compiler, true);
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/hotpath-value-storage.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        $this->code = file_get_contents($compiler->convertFile($source));
        $body = $this->body('setString');
        self::assertStringContainsString('ZEND_STRL("a")', $body);
        self::assertStringNotContainsString('php::Str{', $body);
        self::assertStringNotContainsString('get_str(', $body);
    }

    public function testArrayExpressionsUseCombinedIterationButDynamicCallsDoNot(): void
    {
        foreach (['expressionValues', 'nativeExpression'] as $name) {
            $body = $this->body($name);
            self::assertStringContainsString('.nextPackedValue(value)', $body);
            self::assertStringNotContainsString('.value()', $body);
            self::assertMatchesRegularExpression('/php::Array tmp_var_\d+ = /', $body);
            self::assertStringContainsString('php::Array::emptyValue()', $body);
        }
        self::assertStringContainsString('.nextPackedKeyValue(key, value)', $this->body('expressionKeys'));
        $dynamic = $this->body('dynamicExpression');
        self::assertStringContainsString('.next()', $dynamic);
        self::assertStringContainsString('.value()', $dynamic);
    }

    public function testStringAndArrayCallStorageFollowsCppAbi(): void
    {
        foreach (['storedSubstring', 'useNativeString'] as $name) {
            $body = $this->body($name);
            self::assertMatchesRegularExpression('/php::Str tmp_var_\d+;/', $body);
            self::assertStringNotContainsString('php::Var tmp_var_', $body);
            self::assertStringNotContainsString('php::toString(', $body);
        }
        $array = $this->body('storedArray');
        self::assertMatchesRegularExpression('/php::Array tmp_var_\d+ = /', $array);
        self::assertStringContainsString('php::Array::emptyValue()', $array);
        self::assertStringNotContainsString('php::toArray(', $array);
        $hash = $this->body('storedHash');
        self::assertStringContainsString('php::Var tmp_var_', $hash);
        self::assertStringContainsString('php::toString(', $hash);
    }
}
