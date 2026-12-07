--TEST--
Named builtin arguments and registry-proven universal chains reuse composition lowering without changing effects
--FILE--
<?php
namespace {
function namedBound(string $s,int $p,int $n): string { return strtolower(substr(length:$n,string:$s,offset:$p)); }
function allNamed(string $s,int $p,int $n): string { return strtolower(string:substr(string:$s,offset:$p,length:$n)); }
function chainLower(string $s,int $p,int $n): string { return $s->substr(offset:$p,length:$n)->LOWER(); }
function chainTrim(string $s,int $p,int $n): string { return $s->substr($p,$n)->trim('[]'); }
function chainUnique(array $a): array { return $a->unique(flags:SORT_STRING)->values(); }
function chainKeys(array $a): string { return $a->keys()->join(','); }
function namedDefault(string $s): string { return htmlspecialchars(string:$s,double_encode:false); }
function mutateName(string &$s): int { $s='NEW';return 1; }
function namedEffects(string $s): string { return strtolower(substr(string:$s,offset:mutateName($s),length:2)); }
class CustomSyntax {
    public function substr(int $p,int $n): CustomSyntax { return $this; }
    public function lower(): string { return 'custom'; }
}
function customSyntax(CustomSyntax $s): string { return $s->substr(1,2)->lower(); }
function main(): void {
 $errors=0;$sub='substr';$lower='strtolower';$trim='trim';$unique='array_unique';$values='array_values';
 foreach([''," \0AbC\r",'[AbC]',"éABC"] as $s){
  foreach([PHP_INT_MIN,-2,0,2,PHP_INT_MAX] as $p){
   foreach([PHP_INT_MIN,-1,0,2,PHP_INT_MAX] as $n){
    $part=$sub($s,$p,$n);$ref=$lower($part);
    if(namedBound($s,$p,$n)!==$ref||allNamed($s,$p,$n)!==$ref||chainLower($s,$p,$n)!==$ref){++$errors;}
    if(chainTrim($s,$p,$n)!==$trim($part,'[]')){++$errors;}
   }
  }
 }
 foreach([[],['a','b','a'],[0=>'a',7=>'a','k'=>'b']] as $a){
  if(chainUnique($a)!==$values($unique($a,SORT_STRING))){++$errors;}
  $keys='array_keys';if(chainKeys($a)!==implode(',',$keys($a))){++$errors;}
 }
 $escape='htmlspecialchars';if(namedDefault('&amp;<')!==$escape('&amp;<',ENT_QUOTES|ENT_SUBSTITUTE|ENT_HTML401,'UTF-8',false)){++$errors;}
 echo 'mismatches:',$errors,"\n";
 echo 'effects:',namedEffects('old'),"\n";
 echo customSyntax(new CustomSyntax()),':',\SyntaxProvider\probe('AbC'),"\n";
}
}
namespace SyntaxProvider {
#[\MethodsFor('*')]
class LowerProvider {
 public static function providerLower(mixed $value): string { return 'provider'; }
}
function probe(string $s): string { return $s->providerLower(); }
}
?>
--EXPECT--
mismatches:0
effects:ld
custom:provider
