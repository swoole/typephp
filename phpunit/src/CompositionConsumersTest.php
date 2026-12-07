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
final class CompositionConsumersTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler=CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator=$compiler;
        $source=TYPEPHP_ROOT_PATH . '/phpunit/code/composition-consumers.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testPureSlicesAvoidIntermediateStrings(): void
    {
        $code=$this->generate();
        foreach (['spanTrim', 'spanLeft', 'spanRight', 'spanMask', 'spanTail', 'spanDifference'] as $name) {
            $body=$this->body($code, $name);
            self::assertStringContainsString('php::fn::substrTrim(', $body);
            self::assertStringNotContainsString('php::binary::snapshot(', $body);
        }
        foreach (['spanLower', 'spanUpper', 'spanNamed', 'compositionimported__value'] as $name) {
            self::assertStringContainsString('php::fn::substrCase(', $this->body($code, $name));
        }
        self::assertStringContainsString('static constexpr php::fn::TrimMask ', $this->body($code, 'spanMask'));
        self::assertStringContainsString('php::fn::substrReplace(', $this->body($code, 'spanReplace'));
    }

    public function testKeyJoiningConsumesAnOwnedSource(): void
    {
        $code=$this->generate();
        foreach (['keyJoined', 'keyJoinedVariable', 'keyProducer'] as $name) {
            $body=$this->body($code, $name);
            self::assertStringContainsString('php::fn::implodeKeys(', $body);
            self::assertStringContainsString('php::copyValue(', $body);
            self::assertStringContainsString('php::Array(std::move(', $body);
            self::assertStringNotContainsString('php::fn::array_keys(', $body);
        }
        foreach (['keyFiltered', 'keyUnsafeGlue'] as $name) {
            self::assertStringNotContainsString('php::fn::implodeKeys(', $this->body($code, $name));
        }
    }

    public function testDigestSegmentsAvoidConcatenationAndOwnReentrantInputs(): void
    {
        $code=$this->generate();
        self::assertStringContainsString('php::fn::md5Parts(', $this->body($code, 'composedMd5'));
        self::assertStringContainsString('php::fn::sha1Parts(', $this->body($code, 'composedSha1'));
        $hash=$this->body($code, 'composedHash');
        self::assertStringContainsString('php::fn::hashParts(', $hash);
        self::assertStringContainsString('php::Str(a.str())', $hash);
        self::assertStringContainsString('php::Str(b.str())', $hash);
        foreach (['composedMd5', 'composedSha1', 'composedHash'] as $name) {
            self::assertStringNotContainsString('php::concat', $this->body($code, $name));
        }
    }

    public function testUnprovenModesAndEffectsKeepExistingCalls(): void
    {
        $code=$this->generate();
        foreach (['spanMixed', 'spanDynamicMask', 'spanInvalidMask', 'spanNullable', 'spanSideEffect', 'compositionshadow__value'] as $name) {
            $body=$this->body($code, $name);
            self::assertStringNotContainsString('php::fn::substrTrim(', $body);
            self::assertStringNotContainsString('php::fn::substrCase(', $body);
        }
        foreach (['dynamicHashAlgorithm', 'mixedDigest', 'ordinaryMd5'] as $name) {
            $body=$this->body($code, $name);
            self::assertStringNotContainsString('php::fn::hashParts(', $body);
            self::assertStringNotContainsString('php::fn::md5Parts(', $body);
        }
    }
}
