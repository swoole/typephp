--TEST--
Std buffer imports, fully qualified names and Bin constants respect namespace boundaries
--FILE--
<?php
namespace Vendor {
    final class ReadBuffer {}
    final class Bin { public const UInt8 = 42; }
}
namespace Consumer {
    use Vendor\ReadBuffer;
    use Vendor\Bin;
    function check(ReadBuffer $value): void {
        echo get_class($value), '/', Bin::UInt8, "\n";
    }
}
namespace Example {
    use Std\Bin;
    use Std\ReadBuffer;
    use Std\WriteBuffer;
    final class Packet {
        public ReadBuffer $body;
        public function __construct(\Std\ReadBuffer $input) {
            $this->body = $input;
        }
    }
    function encode(WriteBuffer $w): ReadBuffer {
        $w->writeInt(1, Bin::UInt16LE);
        $w->writeInt(2, \Std\Bin::UInt16BE);
        return std::readBuffer($w->toString());
    }
    function check(): void {
        $w = std::writeBuffer();
        $p = new Packet(encode($w));
        echo bin2hex($p->body->toString()), '/', $p->body->readInt(Bin::UInt16LE), "\n";
        $fn = new \ReflectionFunction('Example\encode');
        echo $fn->getParameters()[0]->getType()->getName(), '/', $fn->getReturnType()->getName(), "\n";
        $prop = new \ReflectionProperty(Packet::class, 'body');
        echo $prop->getType()->getName(), "\n";
        echo (new \ReflectionMethod(ReadBuffer::class, 'slice'))->getReturnType()->getName(), "\n";
        var_dump(class_exists('ReadBuffer', false), class_exists('WriteBuffer', false), class_exists('Std\\Bin', false));
    }
}
namespace {
    function main(): void {
        Example\check();
        Consumer\check(new Vendor\ReadBuffer());
    }
}
?>
--EXPECT--
01000002/1
Std\WriteBuffer/Std\ReadBuffer
Std\ReadBuffer
Std\ReadBuffer
bool(false)
bool(false)
bool(false)
Vendor\ReadBuffer/42
