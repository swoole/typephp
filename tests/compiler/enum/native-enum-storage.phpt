--TEST--
Native enum storage in native classes, cases vectors and iteration
--FILE--
<?php
#[Native]
enum State: int {
    case Fresh = 0;
    case Ready = 19;
    case Done = -2;
    const Initial = self::Fresh;
}

#[Native]
class Task {
    public State $state = State::Fresh;
    public ?State $old = null;
    public static State $last = State::Done;
    public State $empty;
    public std::vector<State> $states;
    public static std::orderedMap<string, State> $registry;
}

function selectState(?State $state = null): State {
    return $state ?? State::Initial;
}

function main(): void {
    $task = new Task();
    var_dump(isset($task->empty), isset($task->old), isset($task->state));
    echo $task->state->name, ' ', Task::$last->value, "\n";
    $task->old = $task->state;
    $task->state = State::Ready;
    Task::$last = $task->state;
    echo selectState()->name, ' ', selectState(Task::$last)->name, "\n";
    $task->old = null;
    foreach (State::cases() as $i => $item) {
        echo $i, ' ', $item->name, "\n";
    }
    $values = State::cases();
    $map = std::map<string, State>();
    $array = std::array<State, 3>();
    $vector = std::vector<State>();
    foreach ($values as $k => $v) {
        $map[$v->name] = $v;
        $array[$k] = $v;
        $vector[] = $v;
    }
    echo $map['Ready']->value, ' ', $array[2]->name, ' ', $vector[0]->name, "\n";
    $task->states[] = $array[2];
    Task::$registry['first'] = selectState($task->states[0]);
    echo Task::$registry['first']->name, "\n";
    $array->clear();
    var_dump(isset($array[0]));
    if (isset($task->state)) {
        $history = std::vector<State>([State::Ready]);
    }
    echo $history[0]->name, "\n";
    unset($history);
    var_dump(isset($history));
}
?>
--EXPECT--
bool(false)
bool(false)
bool(true)
Fresh -2
Fresh Ready
0 Fresh
1 Ready
2 Done
19 Done Fresh
Done
bool(false)
Ready
bool(false)
