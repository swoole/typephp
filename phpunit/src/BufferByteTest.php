<?php

use PHPUnit\Framework\Attributes\DataProvider;
use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;

final class BufferByteTest extends BaseTest
{
    private function generate(string $file): string
    {
        global $translator;
        $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
        $translator->addFiles([$file]);
        $translator->prepareFile($file);
        return file_get_contents($translator->convertFile($file));
    }

    public function testTypedStreamsCallPhpxDirectly(): void
    {
        $code = $this->generate(TYPEPHP_ROOT_PATH . '/phpunit/code/buffer-bytes.php');
        foreach (['writeByte', 'fill', 'writeInt<uint32_t, php::binary::Order::Big>',
            'writeFloat<double, php::binary::Order::Little>', 'readFloat<float, php::binary::Order::Native>',
            'readInt<int16_t, php::binary::Order::Little>'] as $name) {
            self::assertStringContainsString("php::buffer::{$name}(", $code);
        }
        self::assertStringNotContainsString('Bin', $code);
        self::assertSame(2, substr_count($code, 'php::buffer::writeInt<uint32_t, php::binary::Order::Big>'));
        self::assertStringContainsString('php::buffer::readInt<uint8_t, php::binary::Order::Native>', $code);
        self::assertStringContainsString('php::buffer::writeFloat<float, php::binary::Order::Big>', $code);
        self::assertStringNotContainsString('typephp_call_method_cached(', $code);
    }

    public function testAllEnumCasesAreErased(): void
    {
        self::assertFalse((new ReflectionEnum(Bin::class))->isBacked());
        $formats = array_column(Bin::cases(), null, 'name');
        $body = '$w = std::writeBuffer(); $r = std::readBuffer(str: "");';
        $bases = ['Int8', 'UInt8', 'Int16', 'UInt16', 'Int24', 'UInt24', 'Int32', 'UInt32',
            'Int48', 'UInt48', 'Int64', 'UInt64',
            'BCD8', 'BCD16', 'BCD24', 'BCD32', 'BCD40', 'BCD48', 'BCD56', 'BCD64', 'Float16', 'BFloat16', 'Float32', 'Float64'];
        foreach ($bases as $base) {
            $float = str_contains($base, 'Float');
            $type = $float ? 'Float' : 'Int';
            $value = $float ? '1.5' : '1';
            foreach (in_array($base, ['Int8', 'UInt8', 'BCD8'], true) ? [''] : ['', 'LE', 'BE'] as $suffix) {
                $case = $base . $suffix;
                self::assertSame($case, $formats[$case]->name);
                unset($formats[$case]);
                $body .= '$w->write' . $type . "($value, Bin::$case);";
                $body .= 'echo $r->read' . $type . "(Bin::$case);";
            }
        }
        foreach (['UInt64', 'Int128', 'UInt128'] as $base) {
            foreach (['', 'LE', 'BE'] as $suffix) {
                $case = $base . $suffix;
                self::assertSame($case, constant('Bin::' . $case)->name);
                unset($formats[$case]);
                $body .= '$w->writeBigInt($r->readBigInt(Bin::' . $case . '), Bin::' . $case . ');';
            }
        }
        self::assertSame(['UVarInt' => Bin::UVarInt, 'VarInt' => Bin::VarInt, 'VLQ' => Bin::VLQ], $formats);
        $code = $this->generateBody($body);
        self::assertStringContainsString('php::buffer::createWriter()', $code);
        self::assertStringContainsString('php::buffer::createReader(', $code);
        self::assertSame(32, substr_count($code, 'php::buffer::writeInt<'));
        self::assertSame(32, substr_count($code, 'php::buffer::readInt<'));
        self::assertStringContainsString('php::buffer::readInt<int32_t, php::binary::Order::Big, 3>', $code);
        self::assertStringContainsString('php::buffer::writeInt<uint64_t, php::binary::Order::Little, 6>', $code);
        self::assertSame(9, substr_count($code, 'php::buffer::readBigInt<'));
        self::assertSame(9, substr_count($code, 'php::buffer::writeBigInt<'));
        self::assertStringContainsString('php::buffer::readBigInt<8, false, php::binary::Order::Big>', $code);
        self::assertStringContainsString('php::buffer::writeBigInt<16, true, php::binary::Order::Little>', $code);
        self::assertStringContainsString('php::buffer::readBigInt<16, false, php::binary::Order::Native>', $code);
        self::assertStringNotContainsString('typephp_call_method_cached(', $code);
        self::assertSame(22, substr_count($code, 'php::buffer::readBCD<'));
        self::assertSame(22, substr_count($code, 'php::buffer::writeBCD<'));
        self::assertStringContainsString('php::buffer::writeBCD<2, php::binary::Order::Big>', $code);
        self::assertSame(12, substr_count($code, 'php::buffer::writeFloat<'));
        self::assertSame(12, substr_count($code, 'php::buffer::readFloat<'));
        self::assertStringContainsString('php::buffer::readFloat<php::binary::Float16, php::binary::Order::Big>', $code);
        self::assertStringContainsString('php::buffer::writeFloat<php::binary::BFloat16, php::binary::Order::Little>', $code);
        self::assertStringNotContainsString('Bin', $code);
    }

    public function testSliceAndVariableIntegersUseNativeCalls(): void
    {
        $code = $this->generateBody(<<<'PHP'
            $w = std::writeBuffer();
            $w->writeInt(300, Bin::VLQ);
            $w->writeByte(4);
            $w->writeInt(-123, Bin::VarInt);
            $w->writeInt(300, Bin::UVarInt);
            $w->truncate(length: $w->length());
            $r = std::readBuffer($w->toString());
            echo $r->readInt(Bin::VLQ);
            $child = $r->slice(length: $r->readInt(Bin::UInt8));
            echo $child->readInt(Bin::VarInt), $child->readInt(Bin::UVarInt);
            PHP);
        foreach (['slice', 'truncate', 'writeVLQ', 'readVLQ', 'writeVarInt', 'writeUVarInt', 'readVarInt', 'readUVarInt'] as $name) {
            self::assertStringContainsString("php::buffer::{$name}(", $code);
        }
        self::assertStringNotContainsString('typephp_call_method_cached(', $code);
        self::assertStringNotContainsString('Bin', $code);
    }

    public function testFuseOnlyDirectTransfersWithSimpleLengths(): void
    {
        $body = '$r = std::readBuffer("abcd"); $w = std::writeBuffer(); $n = 1;';
        $code = $this->generateBody($body . '$w->writeBytes($r->readBytes($n)); $w->writeBytes($r->readBytes());');
        self::assertSame(2, substr_count($code, 'php::buffer::transfer('));
        self::assertStringNotContainsString('php::buffer::readBytes(', $code);
        self::assertStringNotContainsString('typephp_call_method_cached(', $code);
        $code = $this->generateBody($body . '$w->writeBytes($r->readBytes($n++));');
        self::assertStringNotContainsString('php::buffer::transfer(', $code);
    }

    private function generateBody(string $body): string
    {
        return $this->generateSource('function example(): void {' . $body . '}');
    }

    private function generateSource(string $source): string
    {
        $file = tempnam(sys_get_temp_dir(), 'buffer-');
        try {
            file_put_contents($file, '<?php ' . $source);
            return $this->generate($file);
        } finally {
            unlink($file);
        }
    }

    public function testBinIsReservedForTheCompileTimeEnum(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('Bin is a built-in type');
        $this->generateSource('enum Bin { case Custom; }');
    }

    public function testBinCannotEscapeThroughARuntimeParameter(): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage('Bin is a compile-time enum');
        $this->generateSource('function passthrough(Bin $format): void {}');
    }

    public static function invalidCalls(): iterable
    {
        yield ['$b = std::readBuffer(""); $b->truncate(0);', 'Std\\ReadBuffer::truncate'];
        yield ['$b = std::writeBuffer(); $b->slice(0);', 'Std\\WriteBuffer::slice'];
        yield ['$b = std::readBuffer(""); $b->readFloat(Bin::VarInt);', 'Incompatible Bin'];
        yield ['$b = std::writeBuffer(); $b->writeFloat(1.0, Bin::UVarInt);', 'Incompatible Bin'];
        yield ['$b = std::readBuffer(""); $b->readInt(Bin::UVarIntLE);', 'Unknown Bin'];
        yield ['std::buffer();', 'std::buffer() was removed'];
        yield ['std::buffer("abc");', 'std::buffer() was removed'];
        yield ['std::writeBuffer("");', 'std::writeBuffer() expects an integer capacity'];
        yield ['std::writeBuffer(1.5);', 'std::writeBuffer() expects an integer capacity'];
        yield ['std::writeBuffer(1, 2);', 'std::writeBuffer() accepts one optional integer argument'];
        yield ['std::writeBuffer(size: 64);', 'argument named $capacity'];
        yield ['std::writeBuffer(...[64]);', 'std::writeBuffer() accepts one optional integer argument'];
        yield ['std::readBuffer();', 'std::readBuffer() expects one string argument'];
        yield ['std::readBuffer("", "");', 'std::readBuffer() expects one string argument'];
        yield ['std::readBuffer(data: "");', 'argument named $str'];
        yield ['std::readBuffer(42);', 'std::readBuffer() expects a string'];
        yield ['$b = std::readBuffer(""); $b->writeByte(1);', 'Std\\ReadBuffer::writeByte'];
        yield ['$b = std::writeBuffer(); $b->readInt(Bin::Int8);', 'Std\\WriteBuffer::readInt'];
        yield ['$b = std::readBuffer(""); $b->readFloat(Bin::UInt8);', 'Incompatible Bin'];
        yield ['$b = std::writeBuffer(); $b->writeInt(1, Bin::Float64);', 'Incompatible Bin'];
        yield ['$b = std::readBuffer(""); $b->readInt(Bin::Int8LE);', 'Unknown Bin'];
        yield ['$b = std::readBuffer(""); $b->readInt("UInt8");', 'literal Bin enum case'];
        yield ['$b = std::readBuffer(""); $f = "UInt8"; $b->readInt($f);', 'literal Bin enum case'];
        yield ['$f = Bin::UInt8;', 'direct typed buffer call'];
        yield ['$b = std::readBuffer(""); $b->readInt(BinaryFormat::UInt8);', 'literal Bin enum case'];
        yield ['$b = std::readBuffer(""); $b->readInt(Bin::UInt8BE);', 'Unknown Bin'];
        yield ['$b = std::readBuffer(""); $b->readFloat(Bin::Float24LE);', 'Unknown Bin'];
        yield ['$b = std::readBuffer(""); $b->readFloat(Bin::Float48BE);', 'Unknown Bin'];
        yield ['$b = std::writeBuffer(); $b->writeInt(1, Bin::Float16);', 'Incompatible Bin'];
        yield ['$b = std::readBuffer(""); $b->readInt(Bin::BFloat16BE);', 'Incompatible Bin'];
        yield ['$b = std::readBuffer(""); $b->readFloat(Bin::BFloat32);', 'Unknown Bin'];
        yield ['$b = std::readBuffer(""); $b->readFloat(Bin::VLQ);', 'Incompatible Bin'];
        yield ['$b = std::readBuffer(""); $b->readInt(Bin::VLQLE);', 'Unknown Bin'];
        yield ['$b = std::readBuffer(""); $b->readFloat(Bin::BCD8);', 'Incompatible Bin'];
        yield ['$b = std::readBuffer(""); $b->readInt(Bin::BCD8BE);', 'Unknown Bin'];
        yield ['$b = std::readBuffer(""); $b->readInt(Bin::BCD72);', 'Unknown Bin'];
        yield ['$b = std::writeBuffer(); $b->writeInt(1, Bin::uint16le);', 'Unknown Bin'];
        yield ['$b = std::writeBuffer(); $b->writeInt(1.25, Bin::Int8);', 'statically typed numeric'];
        yield ['$b = std::readBuffer(""); $b->readInt();', 'literal Bin enum case'];
        yield ['$b = std::writeBuffer(); $b->writeInt(1);', 'literal Bin enum case'];
        yield ['$b = std::readBuffer(""); $b->readInt(0, Bin::UInt8);', 'literal Bin enum case'];
        yield ['$b = std::writeBuffer(); $b->writeInt(1, 0);', 'literal Bin enum case'];
        yield ['$b = std::readBuffer(""); $b->readInt(Bin::UInt128);', 'requires readBigInt()'];
        yield ['$b = std::writeBuffer(); $b->writeInt(1, Bin::Int128LE);', 'requires writeBigInt()'];
        yield ['$b = std::readBuffer(""); $b->readBigInt(Bin::Int64);', 'Incompatible Bin'];
        yield ['$b = std::readBuffer(""); $b->readBigInt(Bin::UVarInt);', 'Incompatible Bin'];
        yield ['$b = std::readBuffer(""); $b->readBigInt(Bin::Float64);', 'Incompatible Bin'];
        yield ['$b = std::readBuffer(""); $b->readBigInt(Bin::BCD64);', 'Incompatible Bin'];
        yield ['$b = std::readBuffer(""); $b->readBigInt("UInt128");', 'literal Bin enum case'];
        yield ['$b = std::writeBuffer(); $b->writeBigInt(1, Bin::UInt64BE);', 'expects a BigInt'];
        yield ['$b = std::writeBuffer(); $b->writeBigInt("1", Bin::Int128);', 'expects a BigInt'];
        yield ['$b = std::writeBuffer(); $b->writeBigInt(1.0, Bin::Int128);', 'expects a BigInt'];
        yield ['Bin::cases();', 'compile-time format'];
        yield ['new Bin();', 'compile-time format'];
        yield ['$r = std::any(std::readBuffer("a")); $r->readInt(Bin::UInt8);', 'direct typed buffer call'];
    }

    #[DataProvider('invalidCalls')]
    public function testRejectsInvalidCalls(string $body, string $message): void
    {
        $this->expectException(TestError::class);
        $this->expectExceptionMessage($message);
        $this->generateBody($body);
    }
}
