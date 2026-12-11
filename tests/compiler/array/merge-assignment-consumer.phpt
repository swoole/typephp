--TEST--
Local array merge assignment preserves canonical keys COW references iterators and reentrant RHS
--FILE--
<?php
function mergeScalars(array $rows): array {$out=[];foreach($rows as $r){$out=array_merge($out,[$r]);}return $out;}
function mergeCanonical(): array {$out=[0=>'a','x'=>'b',1=>'c'];$chunk=['x'=>'d',9=>'e'];$out=array_merge($out,$chunk);$out[]='f';return $out;}
function mergeNoncanonical(): array {$out=[9=>'a','x'=>'b',-1=>'c'];$chunk=['x'=>'d',9=>'e'];$out=array_merge($out,$chunk);$out[]='f';return $out;}
function mergeHoles(): array {$out=['gone'=>1,'kept'=>2];unset($out['gone']);$chunk=['more'=>3];$out=array_merge($out,$chunk);echo 'cursor:',key($out),':',current($out),"\n";return $out;}
function mergeAliased(): array {$out=[1,2];$alias=$out;$chunk=[3];$out=array_merge($out,$chunk);return [$out,$alias];}
function mergeIterated(): array {$out=[1,2];$chunk=[3];foreach($out as $v){$out=array_merge($out,$chunk);}return $out;}
function mergeEffect(array &$out): array {$out=[9];return [8];}
function mergeRhs(): array {$out=std::any([1]);$out=array_merge($out,mergeEffect($out));return $out;}
function main(): void {
 echo json_encode(mergeScalars([0,'0',false,null,0.5,'x'])),"\n";
 echo json_encode(mergeCanonical()),"\n",json_encode(mergeNoncanonical()),"\n",json_encode(mergeHoles()),"\n";
 echo json_encode(mergeAliased()),"\n",json_encode(mergeIterated()),"\n",json_encode(mergeRhs()),"\n";
 $cell=std::any(1);$chunk=[&$cell];$out=[];$out=array_merge($out,$chunk);unset($chunk);$out=array_merge($out,[2]);$cell=3;echo 'refs:',json_encode($out),"\n";
 $out=[1,2,3];unset($out[2]);$chunk=[4];$out=array_merge($out,$chunk);$out[]=5;echo 'tail:',json_encode($out),"\n";
}
?>
--EXPECT--
[0,"0",false,null,0.5,"x"]
{"0":"a","x":"d","1":"c","2":"e","3":"f"}
{"0":"a","x":"d","1":"c","2":"e","3":"f"}
cursor:kept:2
{"kept":2,"more":3}
[[1,2,3],[1,2]]
[1,2,3,3]
[1,8]
refs:[3,2]
tail:[1,2,4,5]
