<?php

use Gui\Button;
use Gui\Label;
use Gui\Window;

function main(int $argc, array $argv): void
{
    $events = $argc > 1 ? $argv[1] : '++-+++';
    $counter = new Counter();
    $plus = new Button('Add', 1);
    $minus = new Button('Subtract', -1);
    $label = new Label('Count');
    $window = new Window('Counter', 240);
    echo $window->draw($label, $plus, $minus);
    for ($i = 0; $i < strlen($events); ++$i) {
        $event = $events[$i];
        if ($event === '+') {
            $plus->click($counter);
        } elseif ($event === '-') {
            $minus->click($counter);
        } elseif ($event === 'R') {
            $counter->reset();
        } else {
            continue;
        }
        $label->setValue($counter->value());
        echo 'event ', $event, ' => ', $counter->value(), "\n";
    }
    echo $window->draw($label, $plus, $minus);
}
