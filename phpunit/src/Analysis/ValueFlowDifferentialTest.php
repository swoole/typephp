<?php

namespace TypePhp\Tests;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhp\Analysis\ValueFlow\Builder;
use TypePhp\Analysis\ValueFlow\LatticeValue;
use TypePhp\Analysis\ValueFlow\SparseConstantPropagation;

function valueFlowObserve(string $value, int $site): void
{
    ValueFlowDifferentialTest::$observed[$site][] = $value;
}

final class ValueFlowDifferentialTest extends TestCase
{
    public static array $observed = [];

    #[DataProvider('programs')]
    public function testEveryProvenStringMatchesNativePhpOnAllExecutions(string $body): void
    {
        $body = str_replace('observe(', '\\TypePhp\\Tests\\valueFlowObserve(', $body);
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $body);
        $graph = (new Builder(
            static fn (Expr\CallLike $call, Node\Arg $argument, int $index): bool => true,
            static fn (Expr\FuncCall $call): ?string => null,
        ))->build($statements);
        self::assertNotNull($graph);
        foreach ($graph->edges as $id => $edge) {
            self::assertContains($id, $graph->blocks[$edge['from']]->successors);
            self::assertContains($id, $graph->blocks[$edge['to']]->predecessors);
        }
        foreach ($graph->blocks as $block) {
            foreach ($block->entryValues as $phi) {
                if ($graph->instructions[$phi]->operation === 'phi') {
                    self::assertSame($block->predecessors, array_keys($graph->instructions[$phi]->operands));
                }
            }
        }
        $values = (new SparseConstantPropagation())->solve($graph);
        $expected = [];
        $lengths = [];
        $calls = (new NodeFinder())->find($statements, static fn (Node $node): bool =>
            $node instanceof Expr\FuncCall && $node->name instanceof Node\Name
            && $node->name->toString() === 'TypePhp\\Tests\\valueFlowObserve');
        foreach ($calls as $call) {
            $argument = $call->args[0]->value;
            if (isset($graph->expressions[$argument])) {
                $value = $values[$graph->expressions[$argument]];
                if ($value->stringLength() !== null) {
                    $lengths[$call->args[1]->value->value] = $value->stringLength();
                }
                if ($value->state === LatticeValue::CONSTANT) {
                    $expected[$call->args[1]->value->value] = $value->value;
                }
            }
        }
        self::$observed = [];
        $execute = eval('return static function(bool $flag, int $n): void {' . $body . '};');
        foreach ([false, true] as $flag) {
            foreach ([0, 1, 2, 4] as $count) {
                $execute($flag, $count);
            }
        }
        foreach ($expected as $site => $constant) {
            foreach (self::$observed[$site] ?? [] as $actual) {
                self::assertSame($constant, $actual, 'Incorrect constant at site ' . $site);
            }
        }
        foreach ($lengths as $site => $length) {
            foreach (self::$observed[$site] ?? [] as $actual) {
                self::assertSame($length, strlen($actual), 'Incorrect byte length at site ' . $site);
            }
        }
        self::assertNotEmpty($expected, 'The test must exercise a proven constant as well as unknown values.');
    }

    public static function programs(): array
    {
        return [
            ['$a="x";foreach(array_fill(0,$n,1) as $k=>$v){observe($a,1);$a="y";}observe($a,2);observe("fixed",3);'],
            ['$a="x";foreach(array_fill(0,$n,1) as $v){if ($flag) continue;$a="aa";break;}observe($a,1);observe("fixed",2);'],
            ['$a="x";for($i=0;$i<$n;$i++){foreach([1,2] as $v){if ($flag) continue 2;$a="z";}}observe($a,1);observe("fixed",2);'],
            ['$a="x";foreach(array_fill(0,$n,1) as $v){$out="{$a}:{$a}";observe($out,1);}observe($a,2);'],
            ['$a="0";for($i=0;$i<$n;$i++){if($a){$b="true";}else{$b="no";}observe($b,1);$a="x";}observe("fixed",2);'],
            ['$a="x";for($i=0;$i<$n;$i++){if($i===0){$a="y";}else{$a="long";}observe($a,1);}observe("fixed",2);'],
            ['$a="a";$b="b";$out=$a.$b;observe($out,1);'],
            ['$a="a";if($flag){$a="same";}else{$a="same";}observe($a,1);'],
            ['$a="a";if($flag){$a="b";}observe($a,1);observe("control",2);'],
            ['$a="a";if(false){$a="b";}observe($a,1);'],
            ['$a="a";if(true){$a="b";}observe($a,1);'],
            ['$a="a";for($i=0;$i<$n;++$i){$a="a";}observe($a,1);'],
            ['$a="a";for($i=0;$i<$n;++$i){observe($a,1);$a="b";}observe($a,2);observe("control",3);'],
            ['$a="a";do{$a="b";}while(false);observe($a,1);'],
            ['$a="a";while(true){$a="b";break;}observe($a,1);'],
            ['$a="a";for($i=0;$i<$n;++$i){continue;$a="b";}observe($a,1);'],
            ['$a="a";while(true){while(true){$a="b";break 2;}}observe($a,1);'],
            ['$a="a";for($i=0;$i<$n;++$i){if($flag){continue;}$a="b";}observe($a,1);observe("control",2);'],
            ['$a="a";do{if($flag){$a="b";break;}$a="c";}while(false);observe($a,1);observe("control",2);'],
            ['$a="a";if($flag){$a="same";}elseif($n){$a="same";}else{$a="same";}observe($a,1);'],
            ['$a="a";if($flag){return;}$a="b";observe($a,1);'],
            ['$a="a";for($i=0;$i<$n;++$i){$out=$a."!";observe($out,1);}observe($a,2);'],
        ];
    }
}
