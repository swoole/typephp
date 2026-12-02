#!/usr/bin/env bash
set -euo pipefail
work=$1
variant=${2:-after}
root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
for batch in a b; do
    for round in {0..9}; do
        case $((round % 3)) in
            0) order='before prototype zend';;
            1) order='prototype zend before';;
            2) order='zend before prototype';;
        esac
        for case in fill_zero fill_eight fill_sixtyfour fill_256; do
            for engine in $order; do
                printf '%s\t%s\t' "$round" "$engine"
                if [[ $engine == zend ]]; then
                    taskset -c 2 php -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$root/run.php" "$case" 1000000
                elif [[ $engine == before ]]; then
                    LD_PRELOAD="$work/fill-before.so" taskset -c 2 "$work/before" "$case" 1000000
                else
                    LD_PRELOAD="$work/fill-$variant.so" taskset -c 2 "$work/before" "$case" 1000000
                fi
            done
        done
    done > "$work/factory-$variant-$batch.tsv"
    echo "Isolated factory batch $batch complete"
done
