<?php

namespace TypePhp\Tests;

use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TypePhp\Analysis\LiteralArrayAnalyzer;
use TypePhp\Syntax\ParserFactory as TypePhpParserFactory;

final class LiteralArrayAnalyzerTest extends TestCase
{
    #[DataProvider('arrayUses')]
    public function testOnlyProvenUnchangedBindingsAreEligible(string $source, bool $eligible): void
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $source);
        $candidates = (new LiteralArrayAnalyzer())->analyze($statements);
        self::assertSame($eligible, isset($candidates['array']));
    }

    public function testAsyncBlocksCaptureLiteralArraysByValue(): void
    {
        $parser = (new TypePhpParserFactory(true))->createForHostVersion();
        $statements = $parser->parse('<?php $array = [1]; $p = async { return $array[0]; };');
        self::assertArrayNotHasKey('array', (new LiteralArrayAnalyzer())->analyze($statements));
    }

    public static function arrayUses(): array
    {
        return [
            [' $array = [new stdClass()]; return $array[0];', true],
            [' $array = [1]; while (false) { echo $array[0]; }', true],
            [' echo $array[0]; $array = [1];', false],
            [' $array = [1]; $array[0] = 2;', false],
            [' $array = [1]; unset($array[0]);', false],
            [' $array = [1]; $array[0]++;', false],
            [' $array = [1]; replace($array[0]);', false],
            [' $array = [1]; $alias =& $array[0];', false],
            [' $array = [1]; $copy = $array;', false],
            [' $array = [1]; $read = function () use ($array) { return $array; };', false],
            [' $array = [1]; $read = fn() => $array[0];', false],
            [' $array = [1]; foreach ($array as &$item) {}', false],
            [' $array = [1]; $array = [2];', false],
            [' goto done; $array = [1]; done: return $array[0];', false],
            [' $array = [1]; $$name = [];', false],
        ];
    }

    #[DataProvider('constantUses')]
    public function testConstantBindingsExcludeVariableNameReadersAndSpecialAccesses(string $source, bool $eligible): void
    {
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse('<?php ' . $source);
        $analyzer = new LiteralArrayAnalyzer();
        $candidates = $analyzer->analyze($statements);
        $constants = $analyzer->constantBindings($statements, $candidates, ['compact', 'pack']);
        self::assertSame($eligible, isset($constants['array']));
    }

    public static function constantUses(): array
    {
        return [
            ['$array = ["a" => [1]]; return $array["a"][$index];', true],
            ['$array = ["a" => [1]]; return $array[$key][0];', false],
            ['$array = ["a" => [1]]; return compact("array");', false],
            ['$array = ["a" => [1]]; return pack("array");', false],
            ['$array = ["a" => [1]]; static $count = 0; return $array["a"];', false],
            ['$array = ["a" => [1]]; return isset($array["a"]);', false],
            ['$array = ["a" => [1]]; return empty($array["a"]);', false],
            ['$array = ["a" => [1]]; return $array["missing"] ?? 2;', false],
            ['$array = ["a" => [1]]; return $array["a"] ?: [];', false],
            ['$array = ["a" => [1]]; [&$value] = $array["a"]; return $array["a"];', false],
            ['$array = ["a" => [1]]; $f = fn() => 2; return $array["a"];', false],
            ['$array = ["a" => [1]]; $copy = $array["a"]; $copy[0] = 2; return $array["a"];', true],
        ];
    }
}
