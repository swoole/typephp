--TEST--
Packed unpack layouts preserve keys, append indices, COW, zero counts, cursor operations and warning cleanup
--FILE--
<?php
function fixedBytes(string $s): array|false { return unpack('C4',$s); }
function fixedLongs(string $s): array|false { return unpack('N8',$s); }
function fixedFloats(string $s): array|false { return unpack('g4',$s); }
function fixedText(string $s): array|false { return unpack('a*',$s); }
function fixedHex(string $s): array|false { return unpack('H*',$s); }
function fixedCursor(string $s): array|false { return unpack('x/C0/@1/C4/X2',$s); }
function overlapping(string $s): array|false { return unpack('C4/C2',$s); }
function zeroCounts(string $s): array|false { return unpack('C0',$s); }
function maximumBytes(string $s): array|false { return unpack('C256',$s); }
function referenceDecode(string $f,string $s): array|false { return unpack($f,$s); }
function main(): void {
    $warnings=[]; $errors=0;
    set_error_handler(function(int $level,string $message,string $file,int $line) use (&$warnings): bool {
        $warnings[]=[$level,str_replace('PHP Request Startup: ', 'unpack(): ', $message)]; return true;
    });
    foreach (['',"\x01",'ABC','ABCD','ABCDEFGH',str_repeat("\x00\x01\x02\x03",8)] as $s) {
        $warnings=[]; $a=fixedBytes($s); $aw=$warnings;
        $warnings=[]; $b=referenceDecode('C4',$s);
        if($a!==$b || $aw!==$warnings){++$errors;}
        $warnings=[]; $a=fixedLongs($s); $aw=$warnings;
        $warnings=[]; $b=referenceDecode('N8',$s);
        if($a!==$b || $aw!==$warnings){++$errors;}
        $warnings=[]; $a=fixedCursor($s); $aw=$warnings;
        $warnings=[]; $b=referenceDecode('x/C0/@1/C4/X2',$s);
        if($a!==$b || $aw!==$warnings){++$errors;}
        if(fixedText($s)!==referenceDecode('a*',$s) || fixedHex($s)!==referenceDecode('H*',$s)
            || overlapping($s)!==referenceDecode('C4/C2',$s) || zeroCounts($s)!==[]){++$errors;}
    }
    restore_error_handler();
    $float=pack('g4',1.5,-2.5,3.25,-4.75);
    if(fixedFloats($float)!==referenceDecode('g4',$float)){++$errors;}
    $a=fixedBytes('ABCD'); $copy=$a;
    $copy[2]=99; unset($copy[3]); $copy[]=100; $copy['mixed']='value';
    echo json_encode(array_keys($a)),':',array_is_list($a)?'list':'map',"\n";
    echo json_encode($a),"\n",json_encode($copy),"\n";
    echo current($a),':',key($a),':',end($a),':',key($a),"\n";
    $full=maximumBytes(str_repeat('A',256));
    $full[]=99;
    if(count($full)!==257 || $full[256]!==65 || $full[257]!==99 || isset($full[0])){++$errors;}
    set_error_handler(function(int $level,string $message,string $file,int $line): bool { throw new RuntimeException('packed short'); });
    try { fixedBytes('ABC'); } catch(RuntimeException $e){echo $e->getMessage(),"\n";}
    restore_error_handler();
    echo 'mismatches:',$errors,"\n";
}
?>
--EXPECT--
[1,2,3,4]:map
{"1":65,"2":66,"3":67,"4":68}
{"1":65,"2":99,"4":68,"5":100,"mixed":"value"}
65:1:68:4
packed short
mismatches:0
