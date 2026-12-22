--TEST--
Native enums stay out of Zend registration and retain exact values at explicit scalar boundaries
--FILE--
<?php
#[Native]
enum Mode: string {
    case A = '0';
    case B = '00';
    public static function first(): self { return self::A; }
    public function next(): self {
        return match ($this) {
            self::A => self::B,
            self::B => self::A,
        };
    }
}

enum Other { case A; }

class ModeHost {
    public function read(Mode $value): string { return $value->name; }
    public function result(): Mode { return Mode::B; }
}

function readMode(Mode $m = Mode::A): string {
    return $m->value;
}

function requireMode(Mode $m): Mode { return $m; }

function main(): void {
    var_dump(enum_exists('Mode', false), enum_exists('Other', false));
    var_dump(function_exists('readMode'));
    $host = new ModeHost();
    echo $host->read($host->result()), "\n";
    var_dump(method_exists($host, 'read'), method_exists($host, 'result'));
    echo readMode(), "\n";
    $values = ['00', 0, ''];
    $mode = Mode::from($values[0]);
    echo $mode->name, ' ', $mode->next()->name, "\n";
    $copy = Mode::first();
    var_dump($copy === Mode::A, $copy instanceof Mode);
    $data = ['value' => $copy->value];
    echo Mode::from($data['value'])->name, "\n";
    try {
        Mode::tryFrom($values[1]);
    } catch (TypeError $e) {
        echo "wrong type\n";
    }
    $none = Mode::tryFrom($values[2]);
    var_dump(isset($none), $none instanceof Mode);
    var_dump($none?->value, $mode?->next()?->name, count(Mode::cases()));
    echo strlen($mode->value), ' ', strlen(Mode::from('0')->name), "\n";
    try {
        requireMode($none);
    } catch (TypeError $e) {
        echo "null rejected\n";
    }
    try {
        echo $none->value;
    } catch (Error $e) {
        echo "empty\n";
    }
}
?>
--EXPECT--
bool(false)
bool(true)
bool(false)
B
bool(false)
bool(false)
0
B A
bool(true)
bool(true)
A
wrong type
bool(false)
bool(false)
NULL
string(1) "A"
int(2)
2 1
null rejected
empty
