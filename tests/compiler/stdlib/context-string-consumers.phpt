--TEST--
Byte deletion and reverse trim case composition preserve binary strings masks and no-change inputs
--FILE--
<?php
function deleteHeader(string $s): string { return str_replace(["\r","\n"], '', $s); }
function deleteBinary(string $s): string { return str_replace(["\0","\xff",'.','.'], '', $s); }
function reverseLower(string $s): string { return trim(strtolower($s)); }
function reverseUpper(string $s): string { return trim(strtoupper($s)); }
function reverseMethod(string $s): string { return $s->lower()->trim(); }
function customMask(string $s): string { return trim(strtolower($s),'A'); }
function main(): void {
 foreach(['',"\r\n",'normal'," H\rE\nAD\0\xff. "," \tAbC\n ","\x80\0Ab.\xff"] as $s){
  echo bin2hex(deleteHeader($s)),':',bin2hex(deleteBinary($s)),':',bin2hex(reverseLower($s)),':',bin2hex(reverseUpper($s)),':',bin2hex(reverseMethod($s)),"\n";
 }
 echo 'custom:',bin2hex(customMask('A')),"\n";
 $s="A\rB\n";$alias=$s;$out=deleteHeader($s);echo 'cow:',bin2hex($s),':',bin2hex($alias),':',bin2hex($out),"\n";
 $s="a\r\nb";$count=0;$out=str_replace(["\r","\n"],'',$s,$count);echo 'count:',$count,':',$out,"\n";
}
?>
--EXPECT--
::::
:0d0a:::
6e6f726d616c:6e6f726d616c:6e6f726d616c:4e4f524d414c:6e6f726d616c
204845414400ff2e20:20480d450a414420:680d650a616400ff2e:480d450a414400ff2e:680d650a616400ff2e
200941624320:20094162430a20:616263:414243:616263
800041622eff:804162:800061622eff:800041422eff:800061622eff
custom:61
cow:410d420a:410d420a:4142
count:2:ab
