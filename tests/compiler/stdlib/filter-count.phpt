--TEST--
Default filter counts preserve scalar truth, array graphs, sources, imports and namespace shadows
--FILE--
<?php
namespace {
function filteredRowCount(array $a): int { return count(array_filter($a)); }
function nullRowCount(array $a): int { return count(array_filter($a,null)); }
function methodRowCount(array $a): int { return $a->filter()->count(); }
function ordinaryRowCount(array $a): int { $filter='array_filter';return count($filter($a)); }
class CountRowStore { public array $rows=[0,1,2]; }
function propertyRowCount(CountRowStore $store): int { return count(array_filter($store->rows)); }
function makeCountSource(): array { global $countSourceTrace;$countSourceTrace.='p';return ['0',1,2]; }
function generatedRowCount(): int { return count(array_filter(makeCountSource())); }
function &countReferenceSource(): array { global $countRefRows;return $countRefRows; }
function referencedRowCount(): int { return count(array_filter(countReferenceSource())); }
function main(): void {
 $mismatches=0;
 foreach([[],[null,false,0,0.0,'','0',true,1,-1,0.5,'00',"0\0"],[-2=>1,'x'=>0,'y'=>'ok'],[[],[0],(object)[]]] as $source){
  $expected=ordinaryRowCount($source);
  if(filteredRowCount($source)!==$expected || nullRowCount($source)!==$expected || methodRowCount($source)!==$expected){++$mismatches;}
 }
 echo 'mismatches:',$mismatches,"\n";
 $value=std::any(1);$source=['x'=>&$value,'z'=>0];$copy=$source;
 echo 'reference:',filteredRowCount($source),':';$value=0;echo filteredRowCount($copy),':',$source['x'],"\n";
 $source=std::any([]);$source[]=['back'=>&$source];
 echo 'cycle:',filteredRowCount($source),':',ordinaryRowCount($source),"\n";
 $store=new CountRowStore();echo 'property:',propertyRowCount($store),':',json_encode($store->rows),"\n";
 global $countSourceTrace;$countSourceTrace='';echo 'producer:',generatedRowCount(),':',$countSourceTrace,"\n";
 global $countRefRows;$countRefRows=[0,1,2];echo 'ref-source:',referencedRowCount(),':',json_encode($countRefRows),"\n";
 echo 'names:',\CountImported\rows([0,1]),':',\CountFilterShadow\rows([0,1]),':',\CountShadow\rows([0,1]),"\n";
 echo 'modes:',count(array_filter([[0],[],1]),COUNT_RECURSIVE),':',count(array_filter([0,1],null,ARRAY_FILTER_USE_KEY)),"\n";
 echo 'unpack:',count(...array_filter([[0,1]])),"\n";
 echo 'callback:',count(array_filter([0,false,1],'is_int')),"\n";
}
}
namespace CountImported { use function array_filter as clean;use function count as length;function rows(array $a): int { return length(clean($a)); } }
namespace CountFilterShadow { function array_filter(array $a): array { return $a; } function rows(array $a): int { return \count(array_filter($a)); } }
namespace CountShadow { function count(array $a): int { return 99; } function rows(array $a): int { return count(\array_filter($a)); } }
?>
--EXPECT--
mismatches:0
reference:1:0:0
cycle:1:1
property:2:[0,1,2]
producer:2:p
ref-source:2:[0,1,2]
names:1:2:99
modes:3:1
unpack:2
callback:2
