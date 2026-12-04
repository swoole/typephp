--TEST--
Constant binary formats preserve bytes, keys, offsets, diagnostics and pack concatenation
--FILE--
<?php
function integerFields(int $v): string
{
    return pack('cCsSiIlLnNvVqQJP', $v, $v, $v, $v, $v, $v, $v, $v, $v, $v, $v, $v, $v, $v, $v, $v);
}
function floatFields(float $v): string { return pack('fgGdeE', $v, $v, $v, $v, $v, $v); }
function decodeIntegers(string $v): array|false { return unpack('cc/CC/ss/SS/ii/II/ll/LL/nn/NN/vv/VV/qq/QQ/JJ/PP', $v); }
function decodeFloats(string $v): array|false { return unpack('ff/gg/GG/dd/ee/EE', $v); }
function mixedPack(mixed $a, mixed $b): string { return pack('NN', $a, $b); }
function mixedText(mixed $v): string { return pack('a*', $v); }
function textFields(string $v, string $hex): string { return pack('a4A4Z4h3H3a*Z*', $v, $v, $v, $hex, $hex, $v, $v); }
function packetHeader(int $a, int $b, string $body): string { return pack('NN', $a, $b) . $body; }
function segments(int $a, int $b, string $str1, string $str2): string
{
    return pack('N', $a) . pack('n', $b) . $str1 . pack('V', $a) . $str2;
}
function variableSegments(string $body): string { return 'prefix' . pack('a*', $body) . pack('Z*', $body) . 'suffix'; }
function parseFields(string $v): array|false { return unpack('N2n/x2/Cc/X1/Cagain/@0/CafterZero/@1/Cfirst', $v); }
function parseStrings(string $v): array|false { return unpack('a3raw/A3trim/Z3zero/H3hex/h*rest', $v); }
function parseStar(string $v): array|false { return unpack('n*value/Ctail', $v); }
function parseEmpty(string $v): array|false { return unpack('a0a/A0b/Z0c/h0d/H0e', $v); }
function parseOffset(string $v, int $offset): array|false { return unpack('Nvalue', $v, $offset); }
function shortData(string $v): array|false { return unpack('Nvalue', $v); }
function shortSkip(string $v): array|false { return unpack('x9/Cvalue', $v); }
function shortText(string $v): array|false { return unpack('a9value', $v); }
function overflowText(string $v): array|false { return unpack('C2prefix/a2147483647large', $v); }
function shortHex(string $v): string { return pack('H6C', $v, 255); }
function rewindFields(int $v): string { return pack('Nx2X1C@12C', $v, $v, $v); }
function zeroFields(int $v): string { return pack('N0C*', $v); }
function numericStrings(string $v): string { return pack('Nf', $v, $v); }
function dynamicFormat(string $format, int $v): string { return pack($format, $v); }
function nextValue(int &$value): int { return ++$value; }
function orderedPack(): string { $value = 1; return pack('NN', $value, nextValue($value)); }
class WireConstants { public const string FORMAT = 'NN'; }
function constantPack(int $a, int $b): string { return pack(WireConstants::FORMAT, $a, $b); }
class BinaryText { public function __toString(): string { return "A\0B"; } }

function main(): void
{
echo bin2hex(orderedPack()), "\n";
echo bin2hex(constantPack(1, 2)), "\n";
foreach ([-1, 0, 255, 65536, PHP_INT_MIN, PHP_INT_MAX] as $v) {
    echo bin2hex(integerFields((int)$v)), "\n";
    var_dump(decodeIntegers(integerFields((int)$v)));
}
foreach ([-1.5, 0.0, -0.0, 1.25, INF, -INF] as $v) {
    echo bin2hex(floatFields((float)$v)), "\n";
    var_dump(decodeFloats(floatFields((float)$v)));
}
echo bin2hex(packetHeader(0x12345678, -1, "\0body")), "\n";
echo bin2hex(segments(0x12345678, 0x4321, "a\0b", "c\xffd")), "\n";
echo bin2hex(variableSegments("a\0b")), "\n";
echo bin2hex(textFields("a\0b", 'aF9')), "\n";
echo bin2hex(mixedPack('17', null)), "\n";
echo bin2hex(mixedPack(17, 33)), "\n";
echo bin2hex(mixedText(new BinaryText())), "\n";
echo bin2hex(numericStrings('42.5')), "\n";
echo bin2hex(numericStrings('nonnumeric')), "\n";
echo bin2hex(rewindFields(257)), "\n";
echo bin2hex(zeroFields(257)), "\n";
echo bin2hex(dynamicFormat('N', 257)), "\n";
var_dump(parseFields(hex2bin('0000000100000002ffff414243')));
var_dump(parseStrings("ABCx \0a\0b\x12\x34\xfe"));
var_dump(parseStar(hex2bin('1234abcdff')));
var_dump(parseEmpty(''));
var_dump(parseOffset("!\x12\x34\x56\x78", 1));
var_dump(unpack('Nsame/Nsame/N1', packetHeader(1, 2, pack('N', 3))));
set_error_handler(function (int $severity, string $message, string $file, int $line): bool { echo $severity, ':', $message, "\n"; return true; });
var_dump(shortData("\0"));
var_dump(shortSkip('abc'));
var_dump(shortText('abc'));
var_dump(overflowText('abc'));
echo bin2hex(shortHex('a')), "\n";
echo bin2hex(shortHex('?12')), "\n";
var_dump(unpack('@9/Cc', 'a'));
restore_error_handler();
foreach ([-1, 6] as $offset) {
    try { parseOffset('abcde', (int)$offset); echo "unexpected-offset\n"; }
    catch (ValueError $error) { echo $error->getMessage(), "\n"; }
}
set_error_handler(function (int $severity, string $message, string $file, int $line): bool { throw new RuntimeException('interrupted:' . $message); });
try { shortData(''); echo "unexpected-read\n"; }
catch (RuntimeException $error) { echo $error->getMessage(), "\n"; }
try { shortHex('?'); echo "unexpected-write\n"; }
catch (RuntimeException $error) { echo $error->getMessage(), "\n"; }
restore_error_handler();
}
?>
--EXPECT--
0000000100000002
0000000100000002
ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff
array(16) {
  ["c"]=>
  int(-1)
  ["C"]=>
  int(255)
  ["s"]=>
  int(-1)
  ["S"]=>
  int(65535)
  ["i"]=>
  int(-1)
  ["I"]=>
  int(4294967295)
  ["l"]=>
  int(-1)
  ["L"]=>
  int(4294967295)
  ["n"]=>
  int(65535)
  ["N"]=>
  int(4294967295)
  ["v"]=>
  int(65535)
  ["V"]=>
  int(4294967295)
  ["q"]=>
  int(-1)
  ["Q"]=>
  int(-1)
  ["J"]=>
  int(-1)
  ["P"]=>
  int(-1)
}
000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000
array(16) {
  ["c"]=>
  int(0)
  ["C"]=>
  int(0)
  ["s"]=>
  int(0)
  ["S"]=>
  int(0)
  ["i"]=>
  int(0)
  ["I"]=>
  int(0)
  ["l"]=>
  int(0)
  ["L"]=>
  int(0)
  ["n"]=>
  int(0)
  ["N"]=>
  int(0)
  ["v"]=>
  int(0)
  ["V"]=>
  int(0)
  ["q"]=>
  int(0)
  ["Q"]=>
  int(0)
  ["J"]=>
  int(0)
  ["P"]=>
  int(0)
}
ffffff00ff00ff000000ff000000ff000000ff00000000ff000000ffff00ff000000ff00000000000000ff0000000000000000000000000000ffff00000000000000
array(16) {
  ["c"]=>
  int(-1)
  ["C"]=>
  int(255)
  ["s"]=>
  int(255)
  ["S"]=>
  int(255)
  ["i"]=>
  int(255)
  ["I"]=>
  int(255)
  ["l"]=>
  int(255)
  ["L"]=>
  int(255)
  ["n"]=>
  int(255)
  ["N"]=>
  int(255)
  ["v"]=>
  int(255)
  ["V"]=>
  int(255)
  ["q"]=>
  int(255)
  ["Q"]=>
  int(255)
  ["J"]=>
  int(255)
  ["P"]=>
  int(255)
}
000000000000000001000000010000000100000001000000000100000000000001000000010000000000000001000000000000000000000100000000010000000000
array(16) {
  ["c"]=>
  int(0)
  ["C"]=>
  int(0)
  ["s"]=>
  int(0)
  ["S"]=>
  int(0)
  ["i"]=>
  int(65536)
  ["I"]=>
  int(65536)
  ["l"]=>
  int(65536)
  ["L"]=>
  int(65536)
  ["n"]=>
  int(0)
  ["N"]=>
  int(65536)
  ["v"]=>
  int(0)
  ["V"]=>
  int(65536)
  ["q"]=>
  int(65536)
  ["Q"]=>
  int(65536)
  ["J"]=>
  int(65536)
  ["P"]=>
  int(65536)
}
000000000000000000000000000000000000000000000000000000000000000000000000000000000080000000000000008080000000000000000000000000000080
array(16) {
  ["c"]=>
  int(0)
  ["C"]=>
  int(0)
  ["s"]=>
  int(0)
  ["S"]=>
  int(0)
  ["i"]=>
  int(0)
  ["I"]=>
  int(0)
  ["l"]=>
  int(0)
  ["L"]=>
  int(0)
  ["n"]=>
  int(0)
  ["N"]=>
  int(0)
  ["v"]=>
  int(0)
  ["V"]=>
  int(0)
  ["q"]=>
  int(-9223372036854775808)
  ["Q"]=>
  int(-9223372036854775808)
  ["J"]=>
  int(-9223372036854775808)
  ["P"]=>
  int(-9223372036854775808)
}
ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff7fffffffffffffff7f7fffffffffffffffffffffffffffff7f
array(16) {
  ["c"]=>
  int(-1)
  ["C"]=>
  int(255)
  ["s"]=>
  int(-1)
  ["S"]=>
  int(65535)
  ["i"]=>
  int(-1)
  ["I"]=>
  int(4294967295)
  ["l"]=>
  int(-1)
  ["L"]=>
  int(4294967295)
  ["n"]=>
  int(65535)
  ["N"]=>
  int(4294967295)
  ["v"]=>
  int(65535)
  ["V"]=>
  int(4294967295)
  ["q"]=>
  int(9223372036854775807)
  ["Q"]=>
  int(9223372036854775807)
  ["J"]=>
  int(9223372036854775807)
  ["P"]=>
  int(9223372036854775807)
}
0000c0bf0000c0bfbfc00000000000000000f8bf000000000000f8bfbff8000000000000
array(6) {
  ["f"]=>
  float(-1.5)
  ["g"]=>
  float(-1.5)
  ["G"]=>
  float(-1.5)
  ["d"]=>
  float(-1.5)
  ["e"]=>
  float(-1.5)
  ["E"]=>
  float(-1.5)
}
000000000000000000000000000000000000000000000000000000000000000000000000
array(6) {
  ["f"]=>
  float(0)
  ["g"]=>
  float(0)
  ["G"]=>
  float(0)
  ["d"]=>
  float(0)
  ["e"]=>
  float(0)
  ["E"]=>
  float(0)
}
000000800000008080000000000000000000008000000000000000808000000000000000
array(6) {
  ["f"]=>
  float(-0)
  ["g"]=>
  float(-0)
  ["G"]=>
  float(-0)
  ["d"]=>
  float(-0)
  ["e"]=>
  float(-0)
  ["E"]=>
  float(-0)
}
0000a03f0000a03f3fa00000000000000000f43f000000000000f43f3ff4000000000000
array(6) {
  ["f"]=>
  float(1.25)
  ["g"]=>
  float(1.25)
  ["G"]=>
  float(1.25)
  ["d"]=>
  float(1.25)
  ["e"]=>
  float(1.25)
  ["E"]=>
  float(1.25)
}
0000807f0000807f7f800000000000000000f07f000000000000f07f7ff0000000000000
array(6) {
  ["f"]=>
  float(INF)
  ["g"]=>
  float(INF)
  ["G"]=>
  float(INF)
  ["d"]=>
  float(INF)
  ["e"]=>
  float(INF)
  ["E"]=>
  float(INF)
}
000080ff000080ffff800000000000000000f0ff000000000000f0fffff0000000000000
array(6) {
  ["f"]=>
  float(-INF)
  ["g"]=>
  float(-INF)
  ["G"]=>
  float(-INF)
  ["d"]=>
  float(-INF)
  ["e"]=>
  float(-INF)
  ["E"]=>
  float(-INF)
}
12345678ffffffff00626f6479
1234567843216100627856341263ff64
70726566697861006261006200737566666978
610062006100622061006200fa09af9061006261006200
0000001100000000
0000001100000021
410042
0000002a00002a42
0000000000000000
00000101000100000000000001
01
00000101
array(6) {
  ["n1"]=>
  int(1)
  ["n2"]=>
  int(2)
  ["c"]=>
  int(65)
  ["again"]=>
  int(65)
  ["afterZero"]=>
  int(66)
  ["first"]=>
  int(0)
}
array(5) {
  ["raw"]=>
  string(3) "ABC"
  ["trim"]=>
  string(1) "x"
  ["zero"]=>
  string(1) "a"
  ["hex"]=>
  string(3) "123"
  ["rest"]=>
  string(2) "ef"
}
array(3) {
  ["value1"]=>
  int(4660)
  ["value2"]=>
  int(43981)
  ["tail"]=>
  int(255)
}
array(5) {
  ["a"]=>
  string(0) ""
  ["b"]=>
  string(0) ""
  ["c"]=>
  string(0) ""
  ["d"]=>
  string(0) ""
  ["e"]=>
  string(0) ""
}
array(1) {
  ["value"]=>
  int(305419896)
}
array(2) {
  ["same"]=>
  int(2)
  [1]=>
  int(3)
}
2:unpack(): Type N: not enough input values, need 4 values but only 1 was provided
bool(false)
2:unpack(): Type x: not enough input values, need 1 values but only 0 were provided
bool(false)
2:unpack(): Type a: not enough input values, need 9 values but only 3 were provided
bool(false)
2:unpack(): Type a: integer overflow
bool(false)
2:pack(): Type H: not enough characters in string
a0ff
2:pack(): Type H: not enough characters in string
2:pack(): Type H: illegal hex digit ?
0120ff
2:unpack(): Type @: outside of string
array(1) {
  ["c"]=>
  int(97)
}
unpack(): Argument #3 ($offset) must be contained in argument #2 ($data)
unpack(): Argument #3 ($offset) must be contained in argument #2 ($data)
interrupted:unpack(): Type N: not enough input values, need 4 values but only 0 were provided
interrupted:pack(): Type H: not enough characters in string
