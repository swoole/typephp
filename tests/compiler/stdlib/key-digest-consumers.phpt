--TEST--
Key joining and segmented digests preserve order, source cleanup, binary output and dynamic fallbacks
--FILE--
<?php
namespace {
function joinedKeys(array $a): string { return implode('|',array_keys($a)); }
function joinedVariableKeys(string $g,array $a): string { return implode($g,array_keys($a)); }
function filteredKeys(array $a): string { return implode('|',array_keys($a,1,true)); }
function oneArgKeys(array $a): string { return implode(array_keys($a)); }
function digestMd5(string $a,string $b,string $c,bool $raw): string { return md5($a.$b.$c,$raw); }
function digestSha1(string $a,string $b,string $c,bool $raw): string { return sha1($a.$b.$c,$raw); }
function digestHash(string $a,string $b,string $c,bool $raw): string { return hash('sha256',$a.$b.$c,$raw); }
function literalDigest(string $a,string $b): string { return md5($a.'|'.$b); }
function literalHash(string $a,string $b): string { return hash('sha256',$a.'|'.$b); }
function digestUpper(string $a,string $b): string { return hash('SHA256',$a.$b); }
function dynamicDigest(string $algorithm,string $a,string $b): string { return hash($algorithm,$a.$b); }
class KeyDrop {
    public function __destruct() { global $keyPublished; echo 'drop:',$keyPublished,"\n"; }
}
class KeyThrow {
    public function __destruct() { throw new \RuntimeException('key-drop'); }
}
function keyProducer(): array { return ['key'=>new KeyDrop()]; }
function throwingKeyProducer(): array { return ['key'=>new KeyThrow()]; }
function keyCleanup(): void {
    global $keyPublished; $keyPublished='old';
    $keyPublished=implode('|',array_keys(keyProducer()));
    echo 'published:',$keyPublished,"\n";
    $keyPublished='before-throw';
    try { $keyPublished=implode('|',array_keys(throwingKeyProducer())); }
    catch (\Throwable $e) { echo $e->getMessage(),':',$keyPublished,"\n"; }
}
function main(): void {
    $errors=0; $getKeys='array_keys';
    foreach([[],[1,2,3],['x'=>0,'y'=>1],[-7=>1,PHP_INT_MIN=>2,PHP_INT_MAX=>3,'key'=>4]] as $a){
        if(joinedKeys($a)!==implode('|',$getKeys($a))){++$errors;}
        if(joinedVariableKeys("\0",$a)!==implode("\0",$getKeys($a))){++$errors;}
    }
    foreach(['',"A\0b",'prefix','é'] as $a){
        foreach(['','tail',"\0"] as $b){
            if(literalDigest($a,$b)!==md5($a.'|'.$b)){++$errors;}
            if(literalHash($a,$b)!==hash('sha256',$a.'|'.$b)){++$errors;}
            foreach([false,true] as $raw){
                $value=$a.$b.'end'; $md5='md5';$sha1='sha1';$hash='hash';
                if(digestMd5($a,$b,'end',$raw)!==$md5($value,$raw)){++$errors;}
                if(digestSha1($a,$b,'end',$raw)!==$sha1($value,$raw)){++$errors;}
                if(digestHash($a,$b,'end',$raw)!==$hash('sha256',$value,$raw)){++$errors;}
            }
        }
    }
    echo 'mismatches:',$errors,"\n";
    echo filteredKeys(['a'=>1,'b'=>0,'c'=>1]),':',oneArgKeys(['a'=>1,'b'=>2]),"\n";
    echo (int)(digestUpper('a','b')===hash('sha256','ab')),':',(int)(dynamicDigest('sha256','a','b')===hash('sha256','ab')),"\n";
    keyCleanup();
    echo \DigestImports\value('a','b'),':',\DigestShadow\value('a','b'),"\n";
}
}
namespace DigestImports {
use function md5 as checksum;
function value(string $a,string $b): string { return checksum($a.$b); }
}
namespace DigestShadow {
function md5(string $s): string { return 'shadow'; }
function value(string $a,string $b): string { return md5($a.$b); }
}
?>
--EXPECT--
mismatches:0
a|c:ab
1:1
drop:old
published:key
key-drop:before-throw
187ef4436122d1cc2f40dc2b92f0eba0:shadow
