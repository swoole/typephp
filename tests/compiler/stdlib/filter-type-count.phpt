--TEST--
Static predicate counts preserve zero false NaN references holes method chains and callback modes
--FILE--
<?php
function integerTypeCount(array $a): int { return count(array_filter($a,'is_int')); }
function stringTypeCount(array $a): int { return count(array_filter($a,'is_string')); }
function arrayTypeCount(array $a): int { return count(array_filter($a,'is_array')); }
function nullTypeCount(array $a): int { return count(array_filter($a,'is_null')); }
function keyTypeCount(array $a): int { return count(array_filter(array_keys($a),'is_string')); }
function floatTypeCount(array $a): int { return count(array_filter($a,'IS_FLOAT')); }
function boolTypeCount(array $a): int { return count(array_filter($a,'\is_bool')); }
function methodTypeCount(array $a): int { return $a->filter('is_int')->count(); }
function namedTypeCount(array $a): int { return count(value:array_filter(callback:'is_int',array:$a)); }
function originalTypeCount(array $a,string $callback): int { $filter='array_filter';return count($filter($a,$callback)); }
function main(): void {
 $errors=0;$integer=std::any(0);$boolean=std::any(false);$float=std::any(NAN);
 foreach([[],[0,false,true,0.0,null,'0',[],[0],(object)[],NAN,INF],[-3=>0,'x'=>false,'y'=>0.0],['i'=>&$integer,'b'=>&$boolean,'f'=>&$float]] as $a){
  if(integerTypeCount($a)!==originalTypeCount($a,'is_int')){++$errors;}
  if(stringTypeCount($a)!==originalTypeCount($a,'is_string')){++$errors;}
  if(arrayTypeCount($a)!==originalTypeCount($a,'is_array')){++$errors;}
  if(nullTypeCount($a)!==originalTypeCount($a,'is_null')){++$errors;}
  if(keyTypeCount($a)!==originalTypeCount(array_keys($a),'is_string')){++$errors;}
  if(floatTypeCount($a)!==originalTypeCount($a,'is_float')){++$errors;}
  if(boolTypeCount($a)!==originalTypeCount($a,'is_bool')){++$errors;}
  if(methodTypeCount($a)!==integerTypeCount($a) || namedTypeCount($a)!==integerTypeCount($a)){++$errors;}
 }
 echo 'mismatches:',$errors,"\n";
 echo 'falsey:',integerTypeCount([0]),':',boolTypeCount([false]),':',floatTypeCount([0.0]),':',stringTypeCount(['','0']),':',arrayTypeCount([[]]),':',nullTypeCount([null]),"\n";
 $a=std::any([0,false,1,0.0]);unset($a[1]);echo 'holes:',integerTypeCount($a),':',json_encode($a),"\n";
 $a=['i'=>&$integer];$copy=$a;echo 'ref:',integerTypeCount($a),':';$integer=false;echo integerTypeCount($copy),"\n";
 $warnings=0;set_error_handler(function(int $s,string $m,string $f,int $l) use (&$warnings): bool {++$warnings;return true;});
 echo 'nan:',floatTypeCount([NAN,0.0,0]),':';restore_error_handler();echo $warnings,"\n";
 echo 'modes:',count(array_filter(['key'=>1],'is_int',ARRAY_FILTER_USE_KEY)),':',count(array_filter([1],'is_int'),COUNT_RECURSIVE),"\n";
 echo 'alias:',count(array_filter([0,false],'is_integer')),"\n";
 try{count(array_filter([1],'\\\\is_int'));}catch(TypeError $e){echo "invalid-callback\n";}
}
?>
--EXPECT--
mismatches:0
falsey:1:1:1:2:1:1
holes:2:{"0":0,"2":1,"3":0}
ref:1:0
nan:2:0
modes:0:1
alias:1
invalid-callback
