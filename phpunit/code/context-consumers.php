<?php
function contextPrefix(string $s,string $p):bool{return strpos($s,$p)===0;}
function contextInsensitive(string $s,string $p):bool{return stripos($s,$p)!==0;}
function contextSlicePrefix(string $s):bool{return substr($s,0,4)==='HEAD';}
function contextSliceSuffix(string $s):bool{return '.php'===substr($s,-4);}
function contextLoose(string $s):bool{return substr($s,0,3)=='0e0';}
function contextOffset(string $s):bool{return strpos($s,'HEAD',1)===0;}
function contextDelete(string $s):string{return str_replace(["\r","\n"],'',$s);}
function contextNotBytes(string $s):string{return str_replace(['abc','d'],'',$s);}
function contextCounted(string $s):string{$n=0;return str_replace(["\r","\n"],'',$s,$n);}
function contextReverse(string $s):string{return trim(strtolower($s));}
function contextReverseMethod(string $s):string{return $s->lower()->trim();}
function contextCustom(string $s):string{return trim(strtolower($s),'A');}
function contextToken(string $d,string $s,int $n,int $limit):mixed{return explode($d,$s,$limit)[$n];}
function contextKey(string $d,string $s,mixed $n):mixed{return explode($d,$s)[$n];}
function contextOverflowLimit(string $d,string $s,int $limit):mixed{return explode($d,$s,$limit+1)[0];}
function contextNegatedLimit(string $d,string $s,int $limit):mixed{return explode($d,$s,-$limit)[0];}
function contextFloatIndex(string $d,string $s):mixed{return explode($d,$s)[1.5];}
function contextIndex():int{return 1;}
function contextEffect(string $d,string $s):mixed{return explode($d,$s)[contextIndex()];}
function contextTokenSilent(string $d,string $s):bool{return isset(explode($d,$s)[99]);}
function contextMerge(array $chunk):array{$out=[];$out=array_merge($out,$chunk);return $out;}
function contextMergeArgument(array $out,array $chunk):array{$out=array_merge($out,$chunk);return $out;}
function contextMergeEffect(array $out):array{return $out;}
function contextMergeCall(array $chunk):array{$out=[];$out=array_merge($out,contextMergeEffect($chunk));return $out;}
function contextMergeExpression(array $chunk):array{$out=[];return $out=array_merge($out,$chunk);}
function contextMergeBatches(array $groups): array
{
    $out = [];
    foreach ($groups as $part) {
        $out = array_merge($out, $part);
    }
    return $out;
}
function contextMergeLoopCall(array $chunk, int $n): array
{
    $out = [];
    for ($i = 0; $i < $n; ++$i) {
        $out = array_merge($out, contextMergeEffect($chunk));
    }
    return $out;
}
function contextMergeOtherWrites(array $groups, array $out): array
{
    $list = [];
    foreach ($groups as $part) {
        $list = array_merge($list, $part);
        $list[] = 1;
    }
    foreach ($groups as $part) {
        $out = array_merge($out, $part);
    }
    foreach ($groups as $part) {
        $list = array_merge($list, contextMergeEffect($list));
    }
    return [$out, $list];
}
class ContextMembership {
 private const SHORT=['a','b',1];
 public static function small(mixed $v):bool{return in_array($v,self::SHORT,true);}
 public static function loose(mixed $v):bool{return in_array($v,self::SHORT);}
}
