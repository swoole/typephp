--TEST--
Known array-returning runtime calls preserve named/unpacked arguments, strict callbacks and exceptions
--FILE--
<?php
declare(strict_types=1);
function resultFlags(): int { global $resultTrace;$resultTrace.='f';return SORT_STRING; }
function resultInput(): array { global $resultTrace;$resultTrace.='a';return ['a','b','a']; }
function captureNamedArray(): array { return array_unique(flags:resultFlags(),array:resultInput()); }
function strictArrayPredicate(int $v): bool { return $v>1; }
function captureStrictArray(array $a): array { return array_filter($a,'strictArrayPredicate'); }
function arrayResultThrow(mixed $v): bool { throw new RuntimeException('array-callback'); }
function captureThrowArray(array $a): array { return array_filter($a,'arrayResultThrow'); }
function captureUnpackedArray(array $packs): array { return array_merge(...$packs); }
function main(): void {
 global $resultTrace,$resultPublished;$resultTrace='';
 echo json_encode(captureNamedArray()),':',$resultTrace,"\n";
 echo json_encode(captureStrictArray(['a'=>1,'b'=>2])),"\n";
 try { captureStrictArray(['a'=>'1']); } catch (TypeError $e) { echo "strict-callback\n"; }
 echo json_encode(captureUnpackedArray([[1],[2,3]])),"\n";
 $resultPublished=std::any('before');
 try {$resultPublished=captureThrowArray([1]);}
 catch(Throwable $e){echo $e->getMessage(),':',$resultPublished,"\n";}
 echo count(array_unique([])),':',(int)(count(get_loaded_extensions())>0),"\n";
}
?>
--EXPECT--
["a","b"]:fa
{"b":2}
strict-callback
[1,2,3]
array-callback:before
0:1
