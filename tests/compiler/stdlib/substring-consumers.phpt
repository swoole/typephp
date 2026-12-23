--TEST--
Bounded substring consumers preserve signed bounds, masks, bytes, imports and fallbacks
--FILE--
<?php
namespace {
function sliceTrim(string $s,int $o,int $n): string { return trim(substr($s,$o,$n)); }
function sliceLeft(string $s,int $o,int $n): string { return ltrim(substr($s,$o,$n)); }
function sliceRight(string $s,int $o,int $n): string { return rtrim(substr($s,$o,$n)); }
function sliceMask(string $s,int $o,int $n): string { return trim(substr($s,$o,$n),'a..z'); }
function sliceEmptyMask(string $s,int $o,int $n): string { return trim(substr($s,$o,$n),''); }
function sliceLower(string $s,int $o,int $n): string { return strtolower(substr($s,$o,$n)); }
function sliceUpper(string $s,int $o,int $n): string { return strtoupper(substr($s,$o,$n)); }
function sliceReplace(string $a,string $b,string $s,int $o,int $n): string { return str_replace($a,$b,substr($s,$o,$n)); }
function tailSlice(string $s,int $o): string { return trim(substr($s,$o)); }
function nullSlice(string $s,int $o): string { return strtolower(substr($s,$o,null)); }
function dynamicMask(string $s,string $mask): string { return trim(substr($s,1,-1),$mask); }
function nullableSlice(string $s,?int $n): string { return strtoupper(substr($s,1,$n)); }
function namedSlice(string $s): string { return strtolower(substr(string:$s,offset:1,length:2)); }
function changeOffset(string &$s): int { $s='NEW'; return 1; }
function lateSource(string $s): string { return strtolower(substr($s,changeOffset($s),2)); }
function main(): void {
    $errors=0; $slice='substr';
    $consumers=['trim','ltrim','rtrim','trim','trim','strtolower','strtoupper'];
    $composed=['sliceTrim','sliceLeft','sliceRight','sliceMask','sliceEmptyMask','sliceLower','sliceUpper'];
    foreach([''," \tAbC\0z \r",'abXYZba',"é\0ABC"] as $s){
        foreach([PHP_INT_MIN,-7,-1,0,1,7,PHP_INT_MAX] as $o){
            foreach([PHP_INT_MIN,-2,0,1,7,PHP_INT_MAX] as $n){
                $part=$slice($s,$o,$n);
                foreach($composed as $index=>$fn){
                    $consumer=$consumers[$index];
                    $reference=$index===3?$consumer($part,'a..z'):($index===4?$consumer($part,''):$consumer($part));
                    if($fn($s,$o,$n)!==$reference){++$errors;}
                }
                if(sliceReplace('A','xx',$s,$o,$n)!==str_replace('A','xx',$part)){++$errors;}
            }
            if(tailSlice($s,$o)!==trim($slice($s,$o))){++$errors;}
            if(nullSlice($s,$o)!==strtolower($slice($s,$o,null))){++$errors;}
        }
    }
    echo 'mismatches:',$errors,"\n";
    $s='[AbC]'; $result=sliceLower($s,1,-1); $result = substr_replace($result, 'x', 0, 1);
    echo $s,':',$result,"\n";
    echo dynamicMask('[AbC]','[]'),':',nullableSlice('[AbC]',null),':',namedSlice('[AbC]'),"\n";
    echo 'late:',lateSource('old'),"\n";
    echo \SliceImports\value('[ AbC ]'),':',\SliceShadow\value('ignored'),"\n";
}
}
namespace SliceImports {
use function substr as section;
use function trim as clean;
function value(string $s): string { return clean(section($s,1,-1)); }
}
namespace SliceShadow {
function substr(string $s,int $o,int $n): string { return 'shadow'; }
function value(string $s): string { return \strtolower(substr($s,1,2)); }
}
?>
--EXPECT--
mismatches:0
[AbC]:xbc
AbC:ABC]:ab
late:ew
AbC:shadow
