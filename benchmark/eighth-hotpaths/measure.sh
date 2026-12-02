#!/usr/bin/env bash
set -euo pipefail
typephp_before=$1
typephp_prototype=$2
typephp_zend=$3
typephp_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
typephp_iterations=${TYPEPHP_BENCH_ITERATIONS:-1000000}
typephp_affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then typephp_affinity=(taskset -c "$TYPEPHP_BENCH_CPU"); fi
for typephp_round in {0..9}; do
    case $((typephp_round % 3)) in
        0) typephp_order='before prototype zend';;
        1) typephp_order='prototype zend before';;
        2) typephp_order='zend before prototype';;
    esac
    for typephp_case in local_packed empty_return empty_write fill_zero fill_eight fill_sixtyfour fill_256 substr_slice substr_tail substr_whole hex_sixteen hex_128 scalar_control; do
        for typephp_engine in $typephp_order; do
            printf '%s\t%s\t' "$typephp_round" "$typephp_engine"
            if [[ $typephp_engine == zend ]]; then
                "${typephp_affinity[@]}" "$typephp_zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_dir/run.php" "$typephp_case" "$typephp_iterations"
            elif [[ $typephp_engine == prototype ]]; then
                "${typephp_affinity[@]}" "$typephp_prototype" "$typephp_case" "$typephp_iterations"
            else
                "${typephp_affinity[@]}" "$typephp_before" "$typephp_case" "$typephp_iterations"
            fi
        done
    done
done
