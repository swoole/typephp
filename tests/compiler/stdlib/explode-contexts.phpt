--TEST--
Explode count and join consumers preserve limits, binary matches, argument snapshots and cleanup
--FILE--
<?php
namespace {
function composedCount(string $sep,string $s,int $limit): int { return count(explode($sep,$s,$limit)); }
function referenceCount(string $sep,string $s,int $limit): int { $fn='explode'; return count($fn($sep,$s,$limit)); }
function composedJoin(string $glue,string $sep,string $s): string { return implode($glue,explode($sep,$s)); }
function referenceJoin(string $glue,string $sep,string $s): string { $fn='explode'; return implode($glue,$fn($sep,$s)); }
function aliasJoin(string $s): string { return join('|',explode('/',$s)); }
function limitedJoin(string $s): string { return implode('|',explode('/',$s,2)); }
function recursiveCount(string $s): int { return count(explode('/',$s),COUNT_RECURSIVE); }
function changeInputs(string &$sep,string &$s): int { $sep='';$s='changed';return 2; }
function snapshotCount(): int { $sep='/';$s='a/b/c';return count(explode($sep,$s,changeInputs($sep,$s))); }
function changeGlue(string &$glue): string { $glue='changed';return '/'; }
function snapshotJoin(): string { $glue=',';return implode($glue,explode(changeGlue($glue),'a/b')); }
class SplitMarker {
 public string $tag;
 public function __construct(string $tag){$this->tag=$tag;}
 public function __destruct(){echo 'drop:',$this->tag,"\n";}
}
function markerText(SplitMarker $p,string $value): string { echo 'eval:',$p->tag,"\n";return $value; }
function markerJoin(string $sep): string {
 return implode(markerText(new SplitMarker('glue'),','),explode(markerText(new SplitMarker('separator'),$sep),markerText(new SplitMarker('source'),'a/b')));
}
function literalMarkerJoin(string $sep): string {
 return implode(',',explode(markerText(new SplitMarker('separator'),$sep),markerText(new SplitMarker('source'),'a/b')));
}
function main(): void {
 $errors=0;
 foreach(['','a','a/b/','aaaaa',"a\0b\0",'é::é'] as $s){
  foreach(['/','aa','::',"\0",'é','absent',''] as $sep){
   foreach([-PHP_INT_MAX-1,-99,-3,-1,0,1,2,4,PHP_INT_MAX] as $limit){
    $a=null;$b=null;$ae='';$be='';
    try{$a=composedCount($sep,$s,$limit);}catch(\Throwable $e){$ae=get_class($e).':'.$e->getMessage();}
    try{$b=referenceCount($sep,$s,$limit);}catch(\Throwable $e){$be=get_class($e).':'.$e->getMessage();}
    if($a!==$b||$ae!==$be){++$errors;}
   }
   foreach(['',',','::',"\0",$sep] as $glue){
    $a=null;$b=null;$ae='';$be='';
    try{$a=composedJoin($glue,$sep,$s);}catch(\Throwable $e){$ae=get_class($e).':'.$e->getMessage();}
    try{$b=referenceJoin($glue,$sep,$s);}catch(\Throwable $e){$be=get_class($e).':'.$e->getMessage();}
    if($a!==$b||$ae!==$be){++$errors;}
   }
  }
 }
 echo 'mismatches:',$errors,"\n";
 echo snapshotCount(),':',snapshotJoin(),"\n";
 echo aliasJoin('a/b/c'),':',limitedJoin('a/b/c'),':',recursiveCount('a/b/c'),"\n";
 echo markerJoin('/'),"\n";
 try{markerJoin('');}catch(\ValueError $e){echo $e->getMessage(),"\n";}
 echo literalMarkerJoin('/'),"\n";
 try{literalMarkerJoin('');}catch(\ValueError $e){echo $e->getMessage(),"\n";}
 echo \SplitImported\size('a/b/c'),':',\SplitImported\replace('a/b/c'),"\n";
 echo \SplitShadow\size('a/b/c'),':',\SplitShadow\replace('a/b/c'),"\n";
}
}
namespace SplitImported {
 use function explode as split;
 use function count as total;
 use function implode as concat;
 function size(string $s): int { return total(split('/',$s)); }
 function replace(string $s): string { return concat('|',split('/',$s)); }
}
namespace SplitShadow {
 function explode(string $separator,string $string): array { return ['shadow']; }
 function size(string $s): int { return \count(explode('/',$s)); }
 function replace(string $s): string { return \implode('|',explode('/',$s)); }
}
?>
--EXPECT--
mismatches:0
2:achangedb
a|b|c:a|b/c:3
eval:glue
drop:glue
eval:separator
drop:separator
eval:source
drop:source
a,b
eval:glue
drop:glue
eval:separator
drop:separator
eval:source
drop:source
explode(): Argument #1 ($separator) must not be empty
eval:separator
drop:separator
eval:source
drop:source
a,b
eval:separator
drop:separator
eval:source
drop:source
explode(): Argument #1 ($separator) must not be empty
3:a|b|c
1:shadow
