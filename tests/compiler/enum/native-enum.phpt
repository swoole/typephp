--TEST--
Native enum values, named cases, user methods and nullable backing lookup
--FILE--
<?php
#[Native]
enum Status: string {
    case Pending = 'pending';
    case Finished = 'finished';
    case Binary = "a\0b";

    public function isFinished(): bool {
        return $this === self::Finished;
    }

    public function label(): string {
        return match ($this) {
            self::Pending => 'waiting',
            self::Finished => 'done',
            self::Binary => 'binary',
        };
    }

    public function category(): string {
        return match ($this) {
            default => 'other',
            self::Pending, self::Finished => 'known',
        };
    }

    public function checked(): int {
        return match ($this) {
            self::Finished => 1,
            default => throw new InvalidArgumentException('invalid'),
        };
    }

    public function partial(): int {
        return match ($this) { self::Finished => 1 };
    }
}

#[Native]
enum Code: int {
    case Error = -1;
    case Success = 200;
}

#[Native]
enum Side { case Left; case Right; }

function findStatus(string $value): ?Status {
    return Status::tryFrom($value);
}

function describe(Status $status): string {
    return $status->label();
}

function main(): void {
    $s = Status::from('finished');
    echo describe($s), ' ', $s->name, ' ', $s->value, "\n";
    var_dump($s->isFinished());
    $s = Status::Pending;
    var_dump($s !== Status::Finished);
    $missing = findStatus('invalid');
    var_dump($missing === null);
    echo Status::from("a\0b")->name, "\n";
    $side = Side::Left;
    echo $side->name, "\n";
    if ($side && !$missing) {
        var_dump($side == Side::Left, $side != Side::Right);
    }
    switch ($side) {
        case Side::Left:
            echo "left\n";
            break;
        default:
            echo "wrong\n";
    }
    $code = Code::from(-1);
    echo $code->value, "\n";
    try {
        Code::from(0);
    } catch (ValueError $e) {
        echo "invalid\n";
    }
    echo Status::Pending->category(), ' ', Status::Binary->category(), ' ', Status::Finished->category(), "\n";
    echo Status::Finished->checked(), ' ', Status::Finished->partial(), "\n";
    try {
        Status::Pending->checked();
    } catch (InvalidArgumentException $e) {
        echo "explicit default\n";
    }
    try {
        Status::Pending->partial();
    } catch (UnhandledMatchError $e) {
        echo "unhandled\n";
    }
}
?>
--EXPECT--
done Finished finished
bool(true)
bool(true)
bool(true)
Binary
Left
bool(true)
bool(true)
left
-1
invalid
known other known
1 1
explicit default
unhandled
