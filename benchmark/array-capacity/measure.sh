#!/usr/bin/env bash
set -euo pipefail
before=$1
after=$2
zend=$3
source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
scale=${TYPEPHP_BENCH_SCALE:-16}
affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then affinity=(taskset -c "$TYPEPHP_BENCH_CPU"); fi
for round in {0..9}; do
    case $((round % 3)) in
        0) order='before after zend';;
        1) order='after zend before';;
        2) order='zend before after';;
    esac
    for spec in 'for 8 131072' 'for 16 65536' 'for 64 16384' 'for 256 4096' 'for 4096 256' 'for 65536 16' 'foreach 64 16384' 'foreach 4096 256' 'literal 12 65536' 'filtered 256 4096'; do
        read -r name size repeats <<< "$spec"
        repeats=$((repeats * scale))
        for engine in $order; do
            printf '%s\t%s\t' "$round" "$engine"
            if [[ $engine == zend ]]; then
                "${affinity[@]}" "$zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$source_dir/run.php" "$name" "$size" "$repeats"
            elif [[ $engine == before ]]; then
                "${affinity[@]}" "$before" "$name" "$size" "$repeats"
            else
                "${affinity[@]}" "$after" "$name" "$size" "$repeats"
            fi
        done
    done
done
