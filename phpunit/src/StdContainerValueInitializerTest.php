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
        self::assertStringContainsString('o_ref.offsetSet(', $code);
        self::assertStringContainsString('l = php::Array{', $code);
        self::assertStringContainsString('d = ([&]() -> php::Array {', $code);
    }

    public function testRuntimeConstructionKeepsCopiesSeparateFromBoxRecovery(): void
    {
        $code = $this->translate(<<<'PHP'
$raw = [1, 2];
$v = std::vector<int>($raw);
$copy = std::vector<int>($v);
$boxes = ['v' => $v];
$shared = $boxes['v']->toStdVector(Type::Int);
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
