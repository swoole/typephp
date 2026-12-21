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
final class SliceConsumerOptimizationTest extends BaseTest
{
    private function generate(): string
    {
        global $translator;
        $compiler = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator = $compiler;
        $source = TYPEPHP_ROOT_PATH . '/phpunit/code/slice-consumers.php';
        $compiler->addFiles([$source]);
        $compiler->prepareFile($source);
        return file_get_contents($compiler->convertFile($source));
    }

    private function body(string $code, string $name): string
    {
        self::assertSame(1, preg_match('/php::\w+ php_' . strtolower($name) . '\([^\n]*\) \{(.*?)\n\}/s', $code, $match));
        return $match[1];
    }

    public function testUnpackBoundsAreProvenBeforeRemovingSlices(): void
    {
        $code = $this->generate();
        foreach (['sliceUnpackHead', 'sliceUnpackOffset', 'sliceUnpackTail', 'sliceimported__binary'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringNotContainsString('php::fn::substr(', $body);
            self::assertStringContainsString('php::binary::Reader', $body);
        }
        foreach (['sliceUnpackBoundedStar', 'sliceUnpackShortBound', 'sliceUnpackZeroSeek', 'sliceUnpackDynamic', 'sliceUnpackEffect', 'sliceUnpackOuterOffset'] as $name) {
            self::assertMatchesRegularExpression('/php::(?:fn::substr|callString)\(/', $this->body($code, $name));
        }
    }

    public function testExtentIncludesSeeksHexAndZeroSeekSemantics(): void
    {
        foreach (['Nvalue'=>4, 'Cfirst/@0/Csecond'=>2, '@9/Cvalue/X3/H5'=>10, 'x4/Cvalue'=>5, 'a0empty'=>0] as $format=>$size) {
            self::assertSame($size, BinaryFormat::unpackReadExtent(BinaryFormat::unpack($format)));
        }
        self::assertNull(BinaryFormat::unpackReadExtent(BinaryFormat::unpack('C*')));
    }

    public function testUnserializeKeepsItsZendCallFrame(): void
    {
        $code = $this->generate();
        foreach (['directUnserialize', 'sliceUnserialize', 'sliceUnserializeNull', 'sliceUnserializeNamed',
            'sliceimported__packet', 'sliceUnserializeBounded', 'sliceUnserializeNegative', 'sliceUnserializeMixed',
            'sliceUnserializeNullable', 'sliceshadow__packet'] as $name) {
            $body = $this->body($code, $name);
            self::assertStringContainsString('php::call(get_persistent_func(', $body, $name);
            self::assertStringNotContainsString('php::fn::unserialize', $body, $name);
        }
        self::assertStringContainsString('php::fn::substr(', $this->body($code, 'sliceUnserialize'));
        self::assertStringNotContainsString('json_decode_substr', $code);
    }
}
