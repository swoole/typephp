<?php
enum GuardLabel: string { case A = 'first'; case B = 'b'; }
readonly class GuardRecord {
    public function __construct(public int $id) {}
}
class GuardOperation {
    public function __invoke($id) { return $id * 2; }
}
function loopGuards(array $numbers, string $label): void {
    $sum = 0;
    $fn = new GuardOperation();
    for ($i = 0; $i < 5; ++$i) {
        $row = new GuardRecord($i);
        $sum += $row->id;
        $case = $i === 1 ? GuardLabel::A : GuardLabel::B;
        $sum += strlen($case->value);
        $sum += strlen(GuardLabel::from($label)->value);
        [, $second] = $numbers;
        $sum += $fn($second);
    }
    echo $sum;
}
function readLoopConstant(string $class): void {
    for ($i = 0; $i < 3; ++$i) {
        echo $class::CODE;
    }
}
function main(): void {}
