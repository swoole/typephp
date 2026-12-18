--TEST--
Generic returns account for nested loop exits and do-while executing at least once
--FILE--
<?php
function choose(int $n): std::list<int> {
    switch ($n) {
        case 1:
            for ($i = 0; $i < 3; $i++) {
                if ($i) break;
            }
            return std::list<int>([7]);
        default:
            return std::list<int>([9]);
    }
}
function once(bool $repeat): std::list<int> {
    do {
        return std::list<int>([2]);
    } while ($repeat);
}
function main(): void {
    var_dump(choose(1)[0], once(false)[0]);
}
?>
--EXPECT--
int(7)
int(2)
