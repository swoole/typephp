--TEST--
Static type predicate filtering preserves false and zero values, references, cleanup and dynamic callbacks
--FILE--
<?php
namespace {
function intValues(array $a): array { return array_values(array_filter($a,'is_int')); }
function floatValues(array $a): array { return array_values(array_filter($a,'IS_FLOAT')); }
function boolValues(array $a): array { return array_values(array_filter($a,'\is_bool')); }
function invalidPredicate(array $a): array { return array_values(array_filter($a, '\\\\is_int')); }
function callbackValues(array $a,string $f): array { return array_values(array_filter($a,$f)); }
function keyedValues(array $a): array { return array_values(array_filter($a,'is_int',ARRAY_FILTER_USE_KEY)); }
function userValues(array $a): array { return array_values(array_filter($a,'TypePredicateShadow\is_int')); }
class PredicateDrop {
 public function __destruct(){global $predicatePublished;echo 'drop:',$predicatePublished,"\n";}
}
class PredicateThrow { public function __destruct(){throw new \RuntimeException('predicate-drop');} }
function droppedSource(): array { return [new PredicateDrop(),1]; }
function throwingSource(): array { return [new PredicateThrow()]; }
function main(): void {
 $errors=0;$filter='array_filter';$values='array_values';$x=\std::any(0);$b=\std::any(false);
 foreach([[],[0,1,false,true,0.0,null,'1',[],(object)[]],[-2=>1,'x'=>false,'y'=>1.5],['x'=>&$x,'b'=>&$b]] as $a){
  if(intValues($a)!==$values($filter($a,'is_int'))){++$errors;}
  if(floatValues($a)!==$values($filter($a,'is_float'))){++$errors;}
  if(boolValues($a)!==$values($filter($a,'is_bool'))){++$errors;}
  if(callbackValues($a,'is_int')!==intValues($a)){++$errors;}
  if(keyedValues($a)!==$values($filter($a,'is_int',ARRAY_FILTER_USE_KEY))){++$errors;}
  if(userValues($a)!==[]){++$errors;}
 }
 try { invalidPredicate([1]); } catch (\TypeError $e) { echo "invalid-callback\n"; }
 echo 'mismatches:',$errors,"\n";
 $external=\std::any(2);$a=['x'=>&$external];$result=intValues($a);unset($a);$result[0]=9;
 echo 'reference:',$external,"\n";
 global $predicatePublished;$predicatePublished=\std::any('old');
 $predicatePublished=array_values(array_filter(droppedSource(),'is_int'));
 echo 'published:',json_encode($predicatePublished),"\n";
 $predicatePublished='before-throw';
 try{$predicatePublished=array_values(array_filter(throwingSource(),'is_int'));}
 catch(\Throwable $e){echo $e->getMessage(),':',$predicatePublished,"\n";}
}
}
namespace TypePredicateShadow { function is_int(mixed $v): bool { return false; } }
?>
--EXPECT--
invalid-callback
mismatches:0
reference:9
drop:old
published:[1]
predicate-drop:before-throw
