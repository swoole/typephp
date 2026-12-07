<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

use TypePhp\CompilerTest;

/**
 * @internal
 * @coversNothing
 */
final class BuiltinSyntaxNormalizationTest extends BaseTest
{
    private function generate(string $file='builtin-syntax.php'): string
    {
        global $translator;
        $compiler=CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator=$compiler;
        $source=TYPEPHP_ROOT_PATH . '/phpunit/code/' . $file;
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $m));
        return $m[1];
    }

    public function testEquivalentSyntaxUsesExistingConsumers(): void
    {
        $code=$this->generate();
        foreach (['syntaxNamed', 'syntaxMethod'] as $name) {
            self::assertStringContainsString('php::fn::substrCase(', $this->body($code, $name));
        }
        self::assertStringContainsString('php::fn::substrTrim(', $this->body($code, 'syntaxTrim'));
        self::assertStringContainsString('php::fn::implodeKeys(', $this->body($code, 'syntaxKeys'));
        self::assertStringContainsString('php::fn::array_values(', $this->body($code, 'syntaxUnique'));
    }

    public function testPredicateMetadataProducesAnOwnedTypeMaskConsumer(): void
    {
        $code=$this->generate();
        foreach (['syntaxPredicate'=>'IS_LONG', 'syntaxFloat'=>'IS_DOUBLE', 'syntaxBool'=>'IS_FALSE'] as $name=>$kind) {
            $body=$this->body($code, $name);
            self::assertStringContainsString('php::fn::filterTypeValues(', $body);
            self::assertStringContainsString($kind, $body);
            self::assertStringContainsString('php::copyValue(', $body);
        }
    }

    public function testUnprovenCallbacksEffectsAndObjectsRemainDynamic(): void
    {
        $code=$this->generate();
        self::assertStringContainsString('php::toExactString(', $this->body($code, 'syntaxEncoded'));
        foreach (['syntaxDynamic', 'syntaxMode', 'syntaxAlias', 'syntaxInvalidPrefix'] as $name) {
            self::assertStringNotContainsString('filterTypeValues(', $this->body($code, $name));
        }
        foreach (['syntaxNamedEffects', 'syntaxObject', 'syntaxNullsafe'] as $name) {
            self::assertStringNotContainsString('substrCase(', $this->body($code, $name));
        }
    }

    public function testKeywordProvidersKeepPrecedenceOverBuiltinMethods(): void
    {
        $body=$this->body($this->generate('builtin-syntax-keyword-shadow.php'), 'syntaxKeyword');
        self::assertStringContainsString('php_syntaxkeywordprovider__lower(',$body);
        self::assertStringNotContainsString('substrCase(',$body);
    }
}
