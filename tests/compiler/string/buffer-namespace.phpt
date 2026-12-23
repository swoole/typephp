--TEST--
buffer is a global Zend class in namespaced signatures, properties and reflection
--FILE--
<?php
namespace Vendor {
    final class Buffer {}
}
namespace Consumer {
    use Vendor\Buffer;
    function check(Buffer $value): void {
        echo get_class($value), "\n";
    }
}
namespace Example {
    final class Packet {
        public buffer $body;
        public function __construct(\buffer $input) {
            $this->body = $input;
        }
        public function data(): buffer {
            return $this->body;
        }
    }
    function change(buffer $data): \buffer {
        $data->write(0, 'ok', 2);
        return $data;
    }
    function check(): void {
        $b = std::buffer('1234');
        $p = new Packet($b);
        $v = change($p->data());
        var_dump(get_class($v), $v instanceof buffer, $v instanceof \buffer, $v === $b, $b->toString());
        $r = new \ReflectionFunction('Example\change');
        echo $r->getParameters()[0]->getType()->getName(), '/', $r->getReturnType()->getName(), "\n";
        $prop = new \ReflectionProperty(Packet::class, 'body');
        echo $prop->getType()->getName(), "\n";
    }
}
namespace {
    function main(): void {
        Example\check();
        Consumer\check(new Vendor\Buffer());
    }
}
?>
--EXPECT--
string(6) "buffer"
bool(true)
bool(true)
bool(true)
string(4) "ok34"
buffer/buffer
buffer
Vendor\Buffer
