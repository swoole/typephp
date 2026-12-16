--TEST--
Native class static properties resolve to AOT storage for PHP values, scalars and Native object roots
--FILE--
<?php
#[Native]
class Record
{
    public int $id;
}

#[Native]
class State
{
    public static int $n = 2;
    public static float $weight = 1.5;
    public static bool $ready;
    public static string $label = 'start';
    public static array $values = ['init' => 1];
    public static mixed $data;
    public static ?int $maybe = null;
    public static int|string $code = 'ok';
    public static $other;
    public static ?Record $record = null;
    public static ?stdClass $object = null;
    #[StdMap(Type::String, Type::Int)]
    public static $counts;
    private static int $secret = 10;

    public function next(): int
    {
        self::$n++;
        return self::$secret + self::$n;
    }
}

#[Native]
class SubState extends State
{
    public static string $label = 'child';
}

function update(): void
{
    State::$record = new Record();
    State::$record->id = 123;
    SubState::$weight += 0.5;
    State::$label .= '!';
    State::$ready = true;
    State::$data = ['abc'];
    State::$maybe = 17;
    State::$code = 200;
    State::$other = 4;
    State::$values['count'] = State::$n;
    State::$values[] = State::$other;
    State::$object = new stdClass();
    State::$object->flag = 42;
    State::$counts['x'] = 9;
}

function main(): void
{
    var_dump(State::$ready, isset(State::$record), State::$label, SubState::$label);
    $state = new SubState();
    var_dump($state->next(), State::$n);
    $snapshot = State::$values;
    var_dump(State::$maybe, State::$code);
    update();
    var_dump(count($snapshot), State::$maybe, State::$code);
    var_dump(SubState::$record->id, State::$weight, State::$label, State::$ready);
    var_dump(State::$data[0], State::$values['init'], State::$values['count'], State::$values[0]);
    var_dump(State::$object->flag, SubState::$counts['x']);
    State::$record = null;
    var_dump(isset(SubState::$record));
}
?>
--EXPECT--
bool(false)
bool(false)
string(5) "start"
string(5) "child"
int(13)
int(3)
NULL
string(2) "ok"
int(1)
int(17)
int(200)
int(123)
float(2)
string(6) "start!"
bool(true)
string(3) "abc"
int(1)
int(3)
int(4)
int(42)
int(9)
bool(false)
