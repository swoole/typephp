--TEST--
Explode integer item consumption supports arbitrary positions limits warnings and index evaluation order
--FILE--
<?php
function tokenValue(string $d,string $s,int $n): mixed { return explode($d,$s)[$n]; }
function tokenLimit(string $d,string $s,int $n,int $limit): mixed { return explode($d,$s,$limit)[$n]; }
function tokenKey(string $d,string $s,mixed $n): mixed { return explode($d,$s)[$n]; }
function literalFloatToken(string $d,string $s):mixed {return explode($d,$s)[1.5];}
function tokenIndex(): int {global $tokenTrace;$tokenTrace.='index,';return 1;}
function effectToken(string $d,string $s): mixed {return explode($d,$s)[tokenIndex()];}
class TokenIndexDrop { public int $index=1; public function __destruct(){global $tokenTrace;$tokenTrace.='drop,';} }
function indexReceiver(): TokenIndexDrop {global $tokenTrace;$tokenTrace.='receiver,';return new TokenIndexDrop();}
function receiverToken(string $d,string $s): mixed {return explode($d,$s)[indexReceiver()->index];}
function postToken(string $d,string $s,int $n): mixed {return explode($d,$s)[$n++];}
function main(): void {
 global $tokenTrace;
 set_error_handler(static function(int $type,string $message,string $file,int $line){if ($type===E_DEPRECATED && str_contains($message,'Using null as an array offset')) { return true; } echo 'warning:',$message,"\n";return true;});
 foreach([[':', 'a::b:',0],[':', 'a::b:',1],[':', 'a::b:',3],[':', 'a::b:',4],[':', '',0],[':', '',1],["\0", "a\0b\0c",2],['<>','a<>b<>c',1],[':', 'abc',0],[':', 'abc',-1],[':', 'abc',PHP_INT_MAX],[':', 'abc',PHP_INT_MIN]] as $r){
  $v=tokenValue((string)$r[0],(string)$r[1],(int)$r[2]);echo 'value:',gettype($v),':',bin2hex((string)$v),"\n";
 }
 foreach([0,1,2,-1,-2,PHP_INT_MIN] as $limit){$v=tokenLimit(':','a:b:c',1,$limit);echo 'limit:',$limit,':',gettype($v),':',bin2hex((string)$v),"\n";}
 foreach(['1','01','-1','',null,true,false,1.0,1.5,[],new stdClass()] as $key) {
  try {$v=tokenKey(':','a:b:c',$key);echo 'key:',gettype($key),':',gettype($v),':',(string)$v,"\n";}
  catch(TypeError $e){echo 'key-error:',gettype($key),':',$e->getMessage(),"\n";}
 }
 echo 'literal-float:',literalFloatToken(':','a:b'),"\n";
 $tokenTrace='';try{$v=effectToken('','a:b');}catch(ValueError $e){echo 'empty:',$e->getMessage(),':',$tokenTrace,"\n";}
 $tokenTrace='';$v=effectToken(':','a:b');echo 'effect:',$tokenTrace,':',$v,"\n";
 $tokenTrace='';$v=receiverToken(':','a:b');echo 'receiver:',$tokenTrace,':',$v,"\n";
 $tokenTrace='';try{$v=postToken('','a:b',0);}catch(ValueError $e){echo 'post-empty:',get_class($e),"\n";}
 $n=2;$d=':';$s='a:b:c';$v=explode($d,$s)[$n++];echo 'post:',$v,':',$n,"\n";
 $n=1;$v=explode($d,$s)[strlen($s='x')];echo 'snapshot:',$v,':',$s,"\n";
 echo 'silent:',(int)isset(explode($d,$s)[9]),':',(int)empty(explode($d,$s)[9]),':',explode($d,$s)[9]??'fallback',"\n";
 restore_error_handler();
}
?>
--EXPECT--
value:string:61
value:string:
value:string:
warning:Undefined array key 4
value:NULL:
value:string:
warning:Undefined array key 1
value:NULL:
value:string:63
value:string:62
value:string:616263
warning:Undefined array key -1
value:NULL:
warning:Undefined array key 9223372036854775807
value:NULL:
warning:Undefined array key -9223372036854775808
value:NULL:
warning:Undefined array key 1
limit:0:NULL:
warning:Undefined array key 1
limit:1:NULL:
limit:2:string:623a63
limit:-1:string:62
warning:Undefined array key 1
limit:-2:NULL:
warning:Undefined array key 1
limit:-9223372036854775808:NULL:
key:string:string:b
warning:Undefined array key "01"
key:string:NULL:
warning:Undefined array key -1
key:string:NULL:
warning:Undefined array key ""
key:string:NULL:
warning:Undefined array key ""
key:NULL:NULL:
key:boolean:string:b
key:boolean:string:a
key:double:string:b
warning:Implicit conversion from float 1.5 to int loses precision
key:double:string:b
key-error:array:Cannot access offset of type array on array
key-error:object:Cannot access offset of type stdClass on array
literal-float:warning:Implicit conversion from float 1.5 to int loses precision
b
empty:explode(): Argument #1 ($separator) must not be empty:
effect:index,:b
receiver:receiver,drop,:b
post-empty:ValueError
post:c:3
snapshot:b:x
silent:0:1:fallback
