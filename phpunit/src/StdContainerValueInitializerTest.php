<?php

use PHPUnit\Framework\Attributes\DataProvider;
use TypePhp\CompilerTest;
use TypePhp\Exception\SyntaxError;
use TypePhp\Exception\TestError;

final class StdContainerValueInitializerTest extends BaseTest
{
    private function translate(string $source): string
    {
        global $translator;
        $directory = sys_get_temp_dir() . '/std-value-initializer-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $file = $directory . '/initializer.php';
        file_put_contents($file, '<?php function main(): void { ' . $source . ' }');
        try {
            $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
            $translator->addFiles([$file]);
            $translator->prepareFile($file);
            return file_get_contents($translator->convertFile($file));
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public function testEveryContainerAcceptsAnExplicitArrayInitializer(): void
    {
        $code = $this->translate(<<<'PHP'
$n = 2;
$a = std::array<int, [2, 2]>([[1, $n], [3, 4]]);
$v = std::vector<int>([1, $n]);
$m = std::map<string, int>(['a' => 1, 'b' => $n]);
$o = std::orderedMap<int, string>([1 => 'a', 2 => 'b']);
$l = std::list<int>([1, $n]);
$d = std::dict<string, int>(['a' => 1, 'b' => $n]);
PHP);
        self::assertStringContainsString('php::StdArray<php::StdArray<php::Int, 2>, 2>', $code);
        self::assertStringContainsString('a_ref.offsetGet(0).offsetSet(1, php::toInt(n))', $code);
        self::assertStringContainsString('v_ref.push_back(php::toInt(n))', $code);
        self::assertStringContainsString('m_ref.offsetSet(', $code);
        self::assertStringContainsString('m_ref.reserve(2)', $code);
        self::assertStringNotContainsString('o_ref.reserve(', $code);
        self::assertStringContainsString('o_ref.offsetSet(', $code);
        self::assertMatchesRegularExpression('/\bl = php::detail::arrayFromIntegers\(\{1LL?, n\}\);/', $code);
        self::assertStringContainsString('d = ([&]() -> php::Array {', $code);
    }

    public function testLocalMapImportKeepsScalarReadsNative(): void
    {
        $code = $this->translate(<<<'PHP'
$rows = ['a' => 2, 'b' => 4];
$index = std::map<string, int>($rows);
$total = count($index) + $index['a'] + $index['b'];
foreach ($index as $value) {
    $total += $value;
}
echo $total;
PHP);
        self::assertStringContainsString('index_ref = php::makeLocalStdMap<php::Str, php::Int>(rows)', $code);
        self::assertStringNotContainsString('php::Var index;', $code);
        self::assertSame(2, substr_count($code, 'php::toInt(index_ref.readValue('));
    }

    public function testMapImportRetainsOwnerWhenStoredOrCaptured(): void
    {
        foreach (['$boxes = [$index];', '$callback = fn(): int => $index["a"];'] as $use) {
            $code = $this->translate('$rows = ["a" => 1]; $index = std::map<string, int>($rows); ' . $use);
            self::assertStringContainsString('index = php::makeStdContainer<', $code);
            self::assertStringNotContainsString('makeLocalStdMap', $code);
        }
    }

    public function testMapCapacityAndDirectStringUpdates(): void
    {
        $code = $this->translate(<<<'PHP'
$input = ['a' => 3, 'b' => 4];
$map = std::map<string, int>();
foreach ($input as $key => $value) {
    $map[(string)$key] = (int)$value;
}
$ids = std::map<int, int>();
for ($i = 0; $i < 1024; ++$i) {
    $ids[$i] = $i + 1;
}
$k = 'a';
if (isset($map[$k])) {
    $map[$k] += 2;
} else {
    $map[$k] = 2;
}
PHP);
        self::assertStringContainsString('map_ref.reserveHint(input.count())', $code);
        self::assertStringContainsString('ids_ref.reserveHint(1024L)', $code);
        self::assertStringContainsString('map_ref.offsetGetForUpdate(k)', $code);
        self::assertStringNotContainsString('php::stdTestElement(', $code);
    }

    public function testMapCapacityTracksDerivedKeysAndRejectsRepeatedOrUnrelatedKeys(): void
    {
        $code = $this->translate(<<<'PHP'
$rows = ['one', 'two'];
$values = std::map<string, int>();
foreach ($rows as $i => $row) {
    $name = (string)$row;
    $key = 'row:' . $name;
    $value = (int)$i + 1;
    $values[$key] = $value;
}
$indexed = std::map<string, int>();
for ($j = 0; $j < 150; ++$j) {
    $indexed['number:' . $j] = $j;
}
$fixed = std::map<string, int>();
foreach ($rows as $item) {
    $constant = 'constant';
    $fixed[$constant] = 1;
}
$rewritten = std::map<string, int>();
foreach ($rows as $item) {
    $alias = (string)$item;
    $alias = 'constant';
    $rewritten[$alias] = 1;
}
PHP);
        self::assertStringContainsString('values_ref.reserveEstimate(rows.count())', $code);
        self::assertStringContainsString('indexed_ref.reserveHint(150L)', $code);
        self::assertStringNotContainsString('fixed_ref.reserve', $code);
        self::assertStringNotContainsString('rewritten_ref.reserve', $code);
    }

    public function testMapCapacityBoundsConditionalLoopsAndSkipsOverwrites(): void
    {
        $code = $this->translate(<<<'PHP'
$m = std::map<int, int>();
for ($i = 0; $i < 1024; ++$i) {
    $m[0] = $i;
}
$other = std::map<int, int>();
for ($j = 0; $j < 1024; ++$j) {
    if ($j > 64) {
        $other[$j] = $j;
    }
}
$huge = std::map<int, int>();
for ($i = 0; $i < 1048577; ++$i) {
    $huge[$i] = 0;
}
$key = 0;
if (isset($m[$key])) {
    $m[$key] += 2;
} else {
    $m[$key] = 1;
}
PHP);
        self::assertStringContainsString('other_ref.reserveEstimate(1024L)', $code);
        self::assertStringNotContainsString('m_ref.reserve', $code);
        self::assertStringNotContainsString('huge_ref.reserve', $code);
        self::assertStringContainsString('php::stdTestElement(', $code);
    }

    public function testMapCapacityUsesKnownSourceSizeWithoutReevaluatingAnExpression(): void
    {
        $code = $this->translate(<<<'PHP'
$rows = std::vector<int>([1, 2, 3]);
$index = std::map<int, int>();
foreach ($rows as $id) {
    $index[$id] = $id;
}
$n = count($index);
$copy = std::map<int, int>();
for ($i = 0; $i < $n; ++$i) {
    $copy[$i] = $i;
}
PHP);
        self::assertStringContainsString('index_ref.reserveEstimate(rows_ref.size())', $code);
        self::assertStringContainsString('copy_ref.reserveHint(n)', $code);
    }

    public function testCapacityUsesOnePassForCountersAndConditionalInserts(): void
    {
        $code = $this->translate(<<<'PHP'
$input = ['a', 'b', 'a'];
$index = std::map<string, int>();
$seq = 0;
foreach ($input as $raw) {
    $id = (string)$raw;
    $index[$id] = ++$seq;
}
$counts = std::map<string, int>();
for ($pass = 0; $pass < 4; ++$pass) {
    foreach ($input as $raw) {
        $id = (string)$raw;
        if (isset($counts[$id])) {
            $counts[$id] += 1;
        } else {
            $counts[$id] = 1;
        }
    }
}
$mixed = std::map<string, any>();
foreach ($input as $i => $raw) {
    if ((int)$i > 0) {
        $mixed[(string)$raw] = (int)$i;
    } else {
        $mixed[(string)$raw] = 'first';
    }
}
PHP);
        foreach (['index', 'counts', 'mixed'] as $map) {
            self::assertSame(1, substr_count($code, $map . '_ref.reserveEstimate(input.count())'));
        }
        self::assertSame(1, substr_count($code, '++seq'));
        self::assertStringContainsString('counts_ref.offsetGetForUpdate(id)', $code);
    }

    public function testCapacityDoesNotCrossInputChangesCallsOrManualReservation(): void
    {
        $code = $this->translate(<<<'PHP'
$rows = ['a', 'b'];
$n = 4096;
$changed = std::map<int, int>();
$n = 16;
for ($j = 0; $j < $n; ++$j) {
    $changed[$j] = $j;
}
$manual = std::map<string, int>();
$manual->reserve(32);
foreach ($rows as $row) {
    $manual[(string)$row] = 1;
}
$calls = std::map<string, int>();
$len = count($rows);
foreach ($rows as $row) {
    $calls[(string)$row] = $len;
}
$skip = std::map<string, int>();
for ($pass = 0; $pass < 0; ++$pass) {
    foreach ($rows as $row) {
        $skip[(string)$row] = 1;
    }
}
PHP);
        self::assertStringNotContainsString('reserveHint(', $code);
        self::assertStringNotContainsString('reserveEstimate(', $code);
        self::assertSame(1, substr_count($code, 'manual_ref.reserve('));
    }

    public function testRuntimeConstructionKeepsCopiesSeparateFromBoxRecovery(): void
    {
        $code = $this->translate(<<<'PHP'
$raw = [1, 2];
$v = std::vector<int>($raw);
$copy = std::vector<int>($v);
$boxes = ['v' => $v];
$shared = $boxes['v']->toStdVector<int>();
$fromBox = std::vector<int>($boxes['v']);
$map = std::map<int, int>([1, 2]);
$ordered = std::orderedMap<int, int>([1, 2]);
PHP);
        self::assertSame(2, substr_count($code, 'php::makeStdContainer<php::StdVector<php::Int>, php::Int>'));
        self::assertMatchesRegularExpression('/copy = php::copyStdContainer<php::StdVector<php::Int>>\(\d+, v_ref\)/', $code);
        self::assertStringContainsString('shared = php::copyValue(', $code);
        self::assertStringContainsString('map_ref.offsetSet(0,', $code);
        self::assertStringContainsString('ordered_ref.offsetSet(1,', $code);
    }

    #[DataProvider('invalidInitializers')]
    public function testInvalidInitializers(string $source, string $message): void
    {
        try {
            $this->translate($source);
            self::fail('Invalid std value initializer was accepted');
        } catch (TestError|SyntaxError $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }

    public static function invalidInitializers(): iterable
    {
        yield 'compound write keeps zero divisor check' => [
            '$m = std::map<int, int>(); $m[0] /= 0;', 'Cannot divide or modulo by zero',
        ];
        yield 'fixed size reserve' => ['$a = std::array<int, 3>(); $a->reserve(4);', 'requires std::map or std::vector'];
        yield 'tree reserve' => ['$o = std::orderedMap<int, int>(); $o->reserve(4);', 'requires std::map or std::vector'];
        yield 'wrong capacity type' => ['$v = std::vector<int>(); $v->reserve("1");', 'capacity must be int'];
        yield 'missing capacity' => ['$m = std::map<int, int>(); $m->reserve();', 'one positional integer'];
        yield 'iterator invalidation' => [
            '$m = std::map<int, int>(); foreach ($m as $v) { $m->reserve(32); }',
            'Cannot structurally modify',
        ];
        yield 'wrong length' => ['$v = std::array<int, 2>([]);', 'declared dimensions'];
        yield 'mixed values' => ['$v = std::vector<int>([1, "2"]);', 'declared element type'];
        yield 'mixed keys' => ['$m = std::map<int, int>([1 => 1, "2" => 2]);', 'declared key type'];
        yield 'float key' => ['$m = std::map<int, int>([1.5 => 1]);', 'statically known int or string type'];
        yield 'bool key' => ['$m = std::map<int, int>([true => 1]);', 'statically known int or string type'];
        yield 'null key' => ['$m = std::map<int, int>([null => 1]);', 'statically known int or string type'];
        yield 'string map missing key' => ['$m = std::map<string, int>([1, 2]);', 'requires an explicit key'];
        yield 'string ordered map missing key' => ['$m = std::orderedMap<string, int>([1, 2]);', 'requires an explicit key'];
        yield 'mixed positional map' => ['$m = std::map<int, int>([3, 7 => 4]);', 'requires positional'];
        yield 'cross-kind copy' => ['$m = std::map<int, int>(); $o = std::orderedMap<int, int>($m);', 'different type'];
        yield 'different shape copy' => ['$a = std::array<int, [2, 3]>(); $b = std::array<int, [3, 2]>($a);', 'different type'];
        yield 'different vector copy' => ['$a = std::vector<int>(); $v = std::vector<string>($a);', 'different type'];
        yield 'scalar source' => ['$a = std::vector<int>("123");', 'array or matching std container'];
        yield 'ragged array' => ['$a = std::array<int, [2, 2]>([[1], [2, 3]]);', 'declared dimensions'];
        yield 'list string key' => ['$l = std::list<int>(["a" => 1]);', 'keys must have type int'];
        yield 'dict missing key' => ['$d = std::dict<int, int>([1, 2]);', 'requires an explicit key'];
        yield 'dynamic key' => ['$key = std::any("a"); $d = std::dict<string, int>([$key => 1]);', 'statically known int or string type'];
        yield 'dynamic value' => ['$x = std::any(1); $l = std::list<int>([$x]);', 'requires a statically known element type'];
    }
}
