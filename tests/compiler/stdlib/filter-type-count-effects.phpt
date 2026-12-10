--TEST--
Static predicate counts retain accepted references and release rejected sources before publishing results
--FILE--
<?php
class TypeCountDrop {
 public function __construct(public string $name) {}
 public function __destruct(){global $typeCountPublished;echo 'drop:',$this->name,':',$typeCountPublished,"\n";}
}
class TypeCountThrow { public function __destruct(){throw new RuntimeException('type-count-drop');} }
class TypeCountInner { public function __destruct(){global $typeCountTrace;$typeCountTrace.='inner';} }
class TypeCountOuter {
 public function __destruct(){global $typeCountHolder,$typeCountTrace;$typeCountHolder['cell']=new TypeCountInner();unset($typeCountHolder['cell']);$typeCountTrace.='outer,';}
}
class TypeCountReceiver {
 public array $rows=[];
 public function __destruct(){global $typeCountCell;$typeCountCell='changed';}
}
function typeCountDroppedSource(): array { return [0,new TypeCountDrop('a'),new TypeCountDrop('b'),false]; }
function typeCountThrowingSource(): array { return [new TypeCountThrow(),0]; }
function typeCountReferenceSource(): array { global $typeCountHolder;return [new TypeCountOuter(),&$typeCountHolder['cell']]; }
function typeCountReceiver(): TypeCountReceiver { global $typeCountCell;$o=new TypeCountReceiver();$o->rows=[&$typeCountCell];return $o; }
function originalReceiverCount(): int { $filter='array_filter';return count($filter(typeCountReceiver()->rows,'is_int')); }
function main(): void {
 global $typeCountPublished,$typeCountTrace,$typeCountCell,$typeCountHolder;
 $typeCountPublished=std::any('old');$typeCountPublished=count(array_filter(typeCountDroppedSource(),'is_int'));
 echo 'published:',$typeCountPublished,"\n";
 $typeCountPublished='before';try{$typeCountPublished=count(array_filter(typeCountThrowingSource(),'is_int'));}
 catch(Throwable $e){echo $e->getMessage(),':',$typeCountPublished,"\n";}
 $typeCountCell=std::any(0);$typeCountHolder=std::any(['cell'=>0]);$typeCountTrace='';$count=count(array_filter(typeCountReferenceSource(),'is_int'));
 echo 'retained:',$count,':',$typeCountTrace,"\n";
 $typeCountPublished='nested';$nested=count(array_filter([[new TypeCountDrop('x')],new TypeCountDrop('y'),[new TypeCountDrop('z')]],'is_array'));
 echo 'nested:',$nested,"\n";
 $typeCountCell=0;$fast=count(array_filter(typeCountReceiver()->rows,'is_int'));
 $typeCountCell=0;$native=originalReceiverCount();echo 'receiver:',(int)($fast===$native),':',$fast,':',$native,"\n";
}
?>
--EXPECT--
drop:a:old
drop:b:old
published:1
type-count-drop:before
retained:1:outer,inner
drop:y:nested
drop:x:nested
drop:z:nested
nested:2
receiver:1:0:0
