<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

use TypePhp\Analysis\BinaryFormat;
use TypePhp\CompilerTest;

/**
 * @internal
 * @coversNothing
 */
final class BinaryFormatOptimizationTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/binary-formats.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testLiteralLayoutsBecomeNativeWritesAndOneAllocation(): void
    {
        $code = $this->generate();
        foreach (['wirePack', 'wireConstant', 'wireClassConstant', 'wirePacket'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringNotContainsString('php::call(', $body);
            self::assertStringNotContainsString('php::callString(', $body);
            self::assertSame(2, substr_count($body, 'writeInteger<uint32_t, php::binary::Order::Big>'));
            self::assertStringContainsString($name === 'wirePacket' ? 'php::binary::allocateSegments({8,' : 'php::binary::allocate(8)', $body);
            self::assertStringNotContainsString('checkedSize', $body);
        }
        $packet = $this->body($code, 'wirePacket');
        self::assertStringContainsString('memcpy(output + cursor,', $packet);
        self::assertStringNotContainsString('php::concat', $packet);
        $segments = $this->body($code, 'wireSegments');
        self::assertSame(1, substr_count($segments, 'php::binary::allocateSegments('));
        self::assertSame(3, substr_count($segments, 'php::binary::writeInteger<'));
        self::assertSame(2, substr_count($segments, 'memcpy(output + cursor,'));
        self::assertStringNotContainsString('php::call(', $segments);
        self::assertStringNotContainsString('php::callString(', $segments);
        self::assertStringNotContainsString('php::binary::allocateSegments(', $this->body($code, 'wireOtherFunction'));
    }

    public function testExpressionsAndDynamicFormatsRetainCalls(): void
    {
        $code = $this->generate();
        foreach (['wireDynamic', 'wireExpression', 'wireUnpackDynamic'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString($name === 'wireUnpackDynamic' ? 'php::call(' : 'php::callString(', $body);
            self::assertStringNotContainsString('php::binary::', $body);
        }
        self::assertStringContainsString('.isInt()', $this->body($code, 'wireMixed'));
        self::assertStringContainsString('php::call(', $this->body($code, 'wireMixed'));
    }

    public function testUnpackChoosesDecodersAtCompileTime(): void
    {
        $code = $this->generate();
        foreach (['wireUnpack', 'wireUnpackStar'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('readInteger<uint32_t, php::binary::Order::Big, false>', $body);
            self::assertStringContainsString('php::binary::snapshot(', $body);
            self::assertSame(1, substr_count($body, 'result.table()'));
            self::assertStringNotContainsString('php::binary::put(result,', $body);
            self::assertStringNotContainsString('php::call(', $body);
        }
    }

    public function testDirectLayoutsRequireDistinctNonNumericKeys(): void
    {
        $code = $this->generate();
        foreach (['wireUnpack', 'wireUnpackLeadingZero'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::binary::putUnique(', $body);
            self::assertStringContainsString('return result.release();', $body);
        }
        foreach (['wireUnpackDuplicate', 'wireUnpackNumeric', 'wireUnpackStar'] as $name) {
            self::assertStringNotContainsString('php::binary::putUnique(', $this->body($code, $name));
        }
    }

    public function testOnlyConsecutiveUniqueIntegerKeysUsePackedWrites(): void
    {
        $code = $this->generate();
        foreach (['wireUnpackBytes', 'wireUnpackLongs', 'wireUnpackFloats', 'wireUnpackText', 'wireUnpackCursor'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::binary::putPacked<1>', $body);
            self::assertStringNotContainsString('php::binary::put(table,', $body);
            self::assertStringContainsString('reader.need(', $body);
        }
        self::assertStringContainsString('Result result(5, false)', $this->body($code, 'wireUnpackBytes'));
        self::assertStringContainsString('php::binary::putPacked<8>', $this->body($code, 'wireUnpackLongs'));
        foreach (['wireUnpackOverlap', 'wireUnpackUnnamedStar', 'wireUnpackNamedBytes', 'wireUnpackNumeric', 'wireUnpackEmpty'] as $name) {
            self::assertStringNotContainsString('php::binary::putPacked<', $this->body($code, $name));
        }
    }

    public function testKnownReturnKindsOnlyRemoveFullyCoveredChecks(): void
    {
        $code = $this->generate();
        self::assertStringNotContainsString('php::throwReturnTypeError(', $this->body($code, 'wireUnpack'));
        self::assertStringContainsString('php::throwReturnTypeError(', $this->body($code, 'wireUnpackNarrow'));
        self::assertStringContainsString('php::throwReturnTypeError(', $this->body($code, 'wireUnpackDynamicNarrow'));
    }

    public function testMalformedAndLargeLayoutsRetainNativeDiagnostics(): void
    {
        foreach (['?', 'N2', 'NN'] as $format) {
            self::assertNull(BinaryFormat::pack($format, 1));
        }
        self::assertNull(BinaryFormat::unpack('N257value'));
        self::assertNull(BinaryFormat::unpack('N2147483648value'));
        self::assertSame(1024, BinaryFormat::pack('Cx1024', 1)[1]['count']);
    }
}
