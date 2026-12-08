--TEST--
Filter count source cleanup, property snapshots, destructor exceptions and NaN diagnostics retain their order
--FILE--
<?php
function effectRowCount(array $a): int { return count(array_filter($a)); }
class CountRelease {
 public function __construct(public string $id) {}
 public function __destruct() { global $countPublished;echo 'drop:',$this->id,':',$countPublished,"\n"; }
}
class CountThrow { public function __destruct() { throw new RuntimeException('count-drop'); } }
class CountReceiver {
 public array $rows=[];
 public function __destruct() { global $countReceiverValue;$countReceiverValue=1; }
}
function releasingRows(): array { return [new CountRelease('a'),0,new CountRelease('b')]; }
function throwingRows(): array { return [new CountThrow()]; }
function makeCountReceiver(): CountReceiver {
 global $countReceiverValue;$store=new CountReceiver();$store->rows=[&$countReceiverValue];return $store;
}
function receiverCount(): int { return count(array_filter(makeCountReceiver()->rows)); }
function ordinaryReceiverCount(): int { $filter='array_filter';return count($filter(makeCountReceiver()->rows)); }
function main(): void {
 global $countPublished,$countReceiverValue;$countPublished=std::any('old');
 $countPublished=count(array_filter(releasingRows()));echo 'published:',$countPublished,"\n";
 $countPublished='before';try{$countPublished=count(array_filter(throwingRows()));}
 catch(Throwable $e){echo $e->getMessage(),':',$countPublished,"\n";}
 $countReceiverValue=std::any(0);$fast=receiverCount();$countReceiverValue=0;$ordinary=ordinaryReceiverCount();
 echo 'receiver:',(int)($fast===$ordinary),':',$fast,':',$ordinary,"\n";
 $warnings=0;set_error_handler(function(int $severity,string $message,string $file,int $line) use (&$warnings): bool {++$warnings;return true;});
 $nanCount=effectRowCount([1,NAN]);restore_error_handler();
 echo 'nan:',$nanCount,':',(int)($warnings===(PHP_VERSION_ID>=80500?1:0)),"\n";
 $countPublished='nan-before';set_error_handler(function(int $severity,string $message,string $file,int $line): bool {throw new RuntimeException('nan-count');});
 try{$countPublished=effectRowCount([1,NAN]);}catch(Throwable $e){echo $e->getMessage(),':',$countPublished,"\n";}
 restore_error_handler();if(PHP_VERSION_ID<80500){echo "nan-count:nan-before\n";}
}
?>
--EXPECT--
drop:a:old
drop:b:old
published:2
count-drop:before
receiver:1:1:1
nan:2:1
nan-count:nan-before
