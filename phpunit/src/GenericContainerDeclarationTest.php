<?php

use PHPUnit\Framework\Attributes\DataProvider;
use TypePhp\CompilerTest;
use TypePhp\Exception\TestError;
use TypePhp\Type;

final class GenericContainerDeclarationTest extends BaseTest
{
    private function translate(string $source): array
    {
        global $translator;
        $directory = sys_get_temp_dir() . '/generic-declaration-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $file = $directory . '/declarations.php';
        file_put_contents($file, '<?php ' . $source);
        try {
            $translator = CompilerTest::create(TYPEPHP_ROOT_PATH);
            $translator->addFiles([$file]);
            $translator->prepareFile($file);
            return [file_get_contents($translator->convertFile($file)), $translator];
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    public function testMatchingParameterStorageTypes(): void
    {
        [$code, $compiler] = $this->translate(<<<'PHP'
function vector_arg(std::vector<int> $v): void { $v[] = 1; }
function array_arg(std::array<int, [2, 3]> $v): void { $v[1][2] = 1; }
function array_arg_scalar(std::array<int, 3> $v): void { $v[2] = 1; }
function array_arg_vector(std::array<int, [3]> $v): void { $v[2] = 1; }
function map_arg(std::map<string, int> $v): void { $v['a'] = 2; }
function ordered_arg(std::orderedMap<int, string> $v): void { $v[0] = 'a'; }
function list_arg(std::list<int> $v): void { $v[] = 3; }
function dict_arg(std::dict<string, int> &$v): void { $v['a'] = 4; }
PHP);
        self::assertStringContainsString('php_vector_arg(php::Var v)', $code);
        self::assertStringContainsString('php_array_arg(php::Var v)', $code);
        self::assertStringContainsString('php::StdArray<php::StdArray<php::Int, 3>, 2>', $code);
        self::assertStringContainsString('php_list_arg(php::Array v)', $code);
        self::assertStringContainsString('php_dict_arg(php::Array & v)', $code);
        $getFunction = new ReflectionMethod($compiler, 'getFunction');
        self::assertSame(Type::VAR, $getFunction->invoke($compiler, 'vector_arg')->argInfoList[0]->type);
        self::assertSame(
            $getFunction->invoke($compiler, 'array_arg_scalar')->argInfoList[0]->stdContainer,
            $getFunction->invoke($compiler, 'array_arg_vector')->argInfoList[0]->stdContainer,
        );
        self::assertSame(Type::ARRAY, $getFunction->invoke($compiler, 'list_arg')->argInfoList[0]->type);
        self::assertSame(Type::ARRAY_REF, $getFunction->invoke($compiler, 'dict_arg')->argInfoList[0]->type);
    }

    public function testGenericPropertiesAndSparseWrites(): void
    {
        [$code, $compiler] = $this->translate(<<<'PHP'
class User { public int $id = 1; }
class State {
    public std::list<int> $values = [];
    public std::dict<string, User> $users = [];
    public std::list<string> $inferred = [];
    public static std::dict<int, string> $labels = [];
    public std::vector<int> $vector;
    public std::array<int, [2, 3]> $matrix;
    public std::map<string, int> $map;
    public std::orderedMap<int, User> $ordered;
}
#[Native] class NativeState { public std::list<int> $values = []; }
function write_values(State $s, NativeState $n, $key): void {
    $s->values[-2] = 10;
    $s->values[100] = 20;
    $s->values[] = 30;
    $s->values[$key] = 40;
    $s->users['123'] = new User();
    $s->inferred[100] = 'sparse';
    State::$labels[-3] = 'negative';
    $n->values[-5] = 7;
}
PHP);
        self::assertStringNotContainsString('safeArrayIndex(', $code);
        self::assertStringContainsString('php::toIntExact(', $code);
        $class = (new ReflectionMethod($compiler, 'getClass'))->invoke($compiler, 'State');
        self::assertSame(Type::ARRAY, $class->getProperty('inferred')->type);
        self::assertSame('list', $class->getProperty('values')->typedArray['kind']);
        self::assertSame('dict', $class->getProperty('users')->typedArray['kind']);
        self::assertSame('User', $class->getProperty('users')->typedArray['class']);
        self::assertSame('vector', $class->getProperty('vector')->stdContainer['kind']);
        self::assertSame('array', $class->getProperty('matrix')->stdContainer['kind']);
        self::assertSame([2, 3], $class->getProperty('matrix')->stdContainer['dimensions']);
        self::assertSame('ordered_map', $class->getProperty('ordered')->stdContainer['kind']);
        self::assertSame(Type::BOX, $class->getProperty('ordered')->type);
    }

    #[DataProvider('conflictingDeclarations')]
    public function testConflictingDeclarations(string $source, string $message): void
    {
        try {
            $this->translate($source);
            self::fail('Conflicting container declaration was accepted');
        } catch (TestError|\TypePhp\Exception\SyntaxError $error) {
            self::assertStringContainsString($message, $error->getMessage());
        }
    }

    public static function conflictingDeclarations(): iterable
    {
        yield 'property wrong list key' => ['class A { public std::list<int> $v = []; } function f(A $a): void { $a->v["1"] = 1; }', 'Typed array key must have type'];
        yield 'property wrong list value' => ['class A { public std::list<int> $v = []; } function f(A $a): void { $a->v[] = "1"; }', 'Typed array value must have type'];
        yield 'property dict append' => ['class A { public std::dict<int, int> $v = []; } function f(A $a): void { $a->v[] = 1; }', 'std::dict properties do not support append'];
    }
}
