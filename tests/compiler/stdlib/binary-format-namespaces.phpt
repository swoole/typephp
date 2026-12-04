--TEST--
Binary format specialization respects namespace overrides and imported builtins
--FILE--
<?php
namespace WireShadow {
    function pack(string $format, int $value): string { return 'local:' . $format . ':' . $value; }
    function unpack(string $format, string $data): array { return ['local' => $format . $data]; }
    function shadow(): void
    {
        echo pack('N', 7), "\n";
        echo pack('N', 7) . pack('N', 8) . 'tail', "\n";
        var_dump(unpack('N', 'data'));
        echo bin2hex(\pack('N', 7) . \pack('n', 8) . 'tail'), "\n";
    }
}
namespace WireImport {
    use function pack as encode;
    use function unpack as decode;
    function imported(int $a, int $b): void
    {
        $packet = encode('N', $a) . encode('n', $b) . 'tail';
        echo bin2hex($packet), "\n";
        var_dump(decode('Na/nb/a*body', $packet));
    }
}
namespace {
    function main(): void
    {
        \WireShadow\shadow();
        \WireImport\imported(7, 8);
    }
}
?>
--EXPECT--
local:N:7
local:N:7local:N:8tail
array(1) {
  ["local"]=>
  string(5) "Ndata"
}
0000000700087461696c
0000000700087461696c
array(3) {
  ["a"]=>
  int(7)
  ["b"]=>
  int(8)
  ["body"]=>
  string(4) "tail"
}
