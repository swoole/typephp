<?php

namespace TypePhp\Tests;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhp\Analysis\LocalStringConstantAnalyzer;

final class LocalStringConstantAnalyzerTest extends TestCase
{
    #[DataProvider('reads')]
    public function testStringFactsFollowWritesAndScope(string $source, ?string $expected): void
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $source);
        $facts = (new LocalStringConstantAnalyzer(static fn (Expr\CallLike $call, Node\Arg $argument, int $index): bool =>
            $call instanceof Expr\FuncCall && $call->name instanceof Node\Name
            && $call->name->toString() === 'probe'))->analyze($statements);
        $calls = (new NodeFinder())->find($statements, static fn (Node $node): bool =>
            $node instanceof Expr\FuncCall && $node->name instanceof Node\Name && $node->name->toString() === 'probe');
        $last = $calls[array_key_last($calls)];
        self::assertSame($expected, $facts->constant($last->args[0]->value));
    }

    #[DataProvider('lengths')]
    public function testLengthIsIndependentOfContent(string $source, ?int $expected): void
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $source);
        $facts = (new LocalStringConstantAnalyzer(
            static fn (Expr\CallLike $call, Node\Arg $argument, int $index): bool => true,
            static fn (Expr\FuncCall $call): ?string => $call->name instanceof Node\Name
                && $call->name->toString() === 'strlen' ? 'strlen' : null,
        ))->analyze($statements);
        $return = $statements[array_key_last($statements)];
        self::assertSame($expected, $facts->length($return->expr));
    }

    public static function lengths(): array
    {
        return [
            ['if ($flag) {$a="0";} else {$a="x";} return $a;', 1],
            ['if ($flag) {$a="é";} else {$a="x\0";} return "$a!";', 3],
            ['if ($flag) {$a="0";} else {$a="x";} return $a."ab";', 3],
            ['if ($flag) {$a="0";} else {$a="x";} if (strlen($a)===1) {$b="ok";} return $b;', 2],
            ['if ($flag) {$a="0";} else {$a="x";} if ($a) {$b="yes";} else {$b="no";} return $b;', null],
            ['if ($flag) {$a="0";} else {$a="x";} if (!$a) {$b="yes";} else {$b="no";} return $b;', null],
            ['if ($flag) {$a="0";} else {$a="x";} if ($a==="0") {$b="yes";} else {$b="no";} return $b;', null],
            ['if ($flag) {$a="a";} return $a;', null],
            ['$a="a";while ($flag) {$a="b";} return $a;', 1],
            ['$a="a";while ($flag) {$a="b";if ($other) {$a="long";}} return $a;', null],
            ['$a="a";foreach ($items as $v) {$a="b";} return $a;', 1],
            ['$a="a";foreach ($items as $v) {$a="bb";} return $a;', null],
            ['$a="a";return ($a="z");', null],
            ['$a="a";' . str_repeat('$a=$a.$a;', 32) . 'return $a;', null],
        ];
    }

    public static function reads(): array
    {
        return [
            [' $a="head\0"; $b=".tail"; $out=$a.$b; probe($out);', "head\0.tail"],
            [' $a="a"; $a=$a."b"; probe($a);', 'ab'],
            [' $a=""; probe($a);', ''],
            [' $a="x"; if($flag){$a="y";} probe($a);', null],
            [' $a="x"; for($i=0;$i<3;$i++){probe($a);$a="y";} probe($a);', null],
            [' $a="x"; for($i=0;$i<3;$i++){$out=$a."!"; probe($out);}', 'x!'],
            [' $a="x"; unset($a); probe($a);', null],
            [' $a="x"; $a[0]="y"; probe($a);', null],
            [' $a="x"; $alias=&$a; probe($a);', null],
            [' $a="x"; $f=function() use (&$a){}; probe($a);', null],
            [' $a="x"; global $a; probe($a);', null],
            [' static $a="x"; $a="y"; probe($a);', null],
            [' $a="x"; mutate($a); probe($a);', null],
            [' $a="x"; $ref=$a->toRef(); probe($a);', null],
            [' goto end; $a="x"; end: probe($a);', null],
            [' $a="x"; $$name="y"; probe($a);', null],
            [' $a="x"; try {$a="y";}catch(\Exception $e){} probe($a);', null],
            ['$a="x"; foreach($items as $k=>$v){probe($a."!");}', 'x!'],
            ['$a="x"; foreach($items as $k=>$v){$a="y";} probe($a);', null],
            ['$a="x"; foreach($items as $a=>$v){} probe($a);', null],
            ['$a="x"; foreach($items as &$v){} probe($a);', null],
            ['$a="x"; foreach($items as [$k,$v]){} probe($a);', null],
            ['$a="x"; foreach([$a="y"] as $v){} probe($a);', null],
            ['$a="x"; $b="y"; probe("{$a}:{$b}");', 'x:y'],
            ['$a="x"; $b="y"; probe("{$a}:{$b[0]}");', null],
            ['$http_response_header="x"; probe($http_response_header);', null],
            ['$a="x"; if(namespace\\false){$a="b";} probe($a);', null],
            [' $a="x"; foreach($items as $a){} probe($a);', null],
            [' $a="x"; [$a]=$items; probe($a);', null],
            [' $a="x"; probe($a.($a="y"));', null],
            [' if($flag){$a="same";}else{$a="same";} probe($a);', 'same'],
            [' $a="x"; if(false){$a="other";} probe($a);', 'x'],
            [' $a="x"; if(true){$a="other";} probe($a);', 'other'],
            [' if($flag){$a="same";}elseif($other){$a="same";}else{$a="same";} probe($a);', 'same'],
            [' $a="x"; for($i=0;$i<$n;$i++){$a="x";} probe($a);', 'x'],
            [' $a="x"; do{$a="y";}while(false); probe($a);', 'y'],
            [' $a="x"; while(true){$a="y";break;} probe($a);', 'y'],
            [' $a="x"; while($flag){continue;$a="y";} probe($a);', 'x'],
            [' $a="x"; while(true){while(true){$a="y";break 2;}} probe($a);', 'y'],
            [' if($flag){$a="x";} probe($a);', null],
            [' $a="x"; while($a==="x"){$a="y";} probe($a);', null],
            [' $a="x"; $alias=&$a; if($a="0.0"){$out="yes";}else{$out="no";} probe($out);', null],
            [' $number=0; if(($number=1)===1){$out="yes";}else{$out="no";} probe($out);', null],
        ];
    }
}
