<?php

namespace TypePhp\Tests;

use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhp\Analysis\ArrayCapacityAnalyzer;

final class ArrayCapacityAnalyzerTest extends TestCase
{
    #[DataProvider('loops')]
    public function testPredictionsExcludeUnboundedOrConditionalWrites(string $source, bool $eligible): void
    {
        $nodes = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $source);
        (new ArrayCapacityAnalyzer())->annotate($nodes);
        self::assertSame($eligible, $nodes[0]->expr->expr->getAttribute('aotArrayCapacityHint') !== null);
    }

    public static function loops(): array
    {
        return [
            ['$out=[]; for($i=0;$i<$n;++$i){$out[]=$i*2;}', true],
            ['$out=[]; for($i=0;$i<64;$i++){$out[]=$i;}', true],
            ['$out=[]; foreach($input as $v){$out[]=$v;}', true],
            ['$out=[]; foreach($input as $k=>$v){$out[]=transform($v);}', true],
            ['$out=[]; foreach($input as $k=>$v){$out[$k]=$v->id;}', true],
            ['$out=[]; foreach($input as $k=>$v){$out[$k]=$v[0];}', true],
            ['$out=[]; foreach($input as $k=>$v){$out[$v]=$k;}', false],
            ['$out=[]; foreach($input as $k=>$v){$out[$k % 2]=$v;}', false],
            ['$out=[]; foreach($input as $k=>$k){$out[$k]=1;}', false],
            ['$out=[]; foreach($input as $k=>$v){$k=0; $out[$k]=$v;}', false],
            ['$out=[]; foreach($input as $k=>$v){$out[$k]=$out;}', false],
            ['$out=[]; foreach($input as $k=>&$v){$out[$k]=$v;}', false],
            ['$out=[]; foreach($input as $v){$out[$k]=$v;}', false],
            ['$out=[]; foreach($input as &$v){$out[]=$v;}', false],
            ['$out=[]; foreach($input as $v){if($v){$out[]=$v;}}', false],
            ['$out=[]; foreach($input as $v){$out[]=$v; break;}', false],
            ['$out=[]; foreach($input as $out){$out[]=$out;}', false],
            ['$out=[]; foreach($out as $v){$out[]=$v;}', false],
            ['$out=[]; foreach(source() as $v){$out[]=$v;}', false],
            ['$out=[]; foreach($input as $v){$out[]=$out;}', false],
            ['$out=[]; for($i=1;$i<$n;++$i){$out[]=$i;}', false],
            ['$out=[]; for($i=0;$i<=$n;++$i){$out[]=$i;}', false],
            ['$out=[]; for($i=0;$i<$n;$i+=2){$out[]=$i;}', false],
            ['$out=[]; for($i=0;$i<$n;++$i){$out[]=--$n;}', false],
            ['$out=[]; for($i=0;$i<$n;++$i){$out[]=adjust($n);}', false],
            ['$out=[]; for($i=0;$i<$n;++$i){$out[0]=$i;}', false],
            ['$out=[]; for($i=0;$i<$i;++$i){$out[]=$i;}', false],
            ['$out=[]; while($test){$out[]=1;}', false],
            ['$out=[]; observe(); for($i=0;$i<$n;++$i){$out[]=$i;}', false],
        ];
    }
}
