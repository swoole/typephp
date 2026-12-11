--TEST--
Strict prefix suffix and compiled constant membership consumers preserve PHP comparisons
--FILE--
<?php
function predPrefix(string $s,string $p): bool { return strpos($s,$p)===0; }
function predNotPrefix(string $s,string $p): bool { return strpos($s,$p)!==0; }
function predIPrefix(string $s,string $p): bool { return stripos($s,$p)===0; }
function predSlice(string $s): bool { return substr($s,0,4)==='HEAD'; }
function predSuffix(string $s): bool { return substr($s,-4)==='.php'; }
function predLoose(string $s): bool { return substr($s,0,3)=='0e1'; }
function predLoosePosition(string $s,string $p): bool { return strpos($s,$p)==0; }
final class PredicateSet {
 private const VALUES=[0,'0','HEAD',"\0",false];
 private const SHORT=[0,'0','HEAD',"\0"];
 public static function has(mixed $v): bool { return in_array($v,self::SHORT,true); }
 public static function fallback(mixed $v): bool { return in_array($v,self::VALUES,true); }
}
class PredicateLate {
 public const VALUES=['base'];
 public static function has(string $v): bool { return in_array($v,static::VALUES,true); }
}
class PredicateChild extends PredicateLate { public const VALUES=['child']; }
function main(): void {
 $rows=[['',''],['HEAD/body','HEAD'],['xHEAD','HEAD'],['HtTp/foo','http/'],["\0Ab","\0a"],["\xffX","\xffx"]];
 foreach($rows as $r){$s=(string)$r[0];$p=(string)$r[1];echo (int)predPrefix($s,$p),(int)predNotPrefix($s,$p),(int)predIPrefix($s,$p),"\n";}
 foreach(['HEAD','HEAD.php','xHEAD.php','','a.phpX'] as $s){echo (int)predSlice($s),':',(int)predSuffix($s),"\n";}
 foreach([0,'0',false,null,'HEAD',"\0",1,0.0] as $v){echo (int)PredicateSet::has($v),':',(int)PredicateSet::fallback($v),"\n";}
 echo 'late:',(int)PredicateChild::has('child'),':',(int)PredicateChild::has('base'),"\n";
 echo 'loose:',(int)predLoose('0e2'),':',(int)predLoosePosition('abc','z'),"\n";
}
?>
--EXPECT--
101
101
010
011
011
011
1:0
1:1
0:1
0:0
0:0
1:1
1:1
0:1
0:0
1:1
1:1
0:0
0:0
late:1:0
loose:1:1
