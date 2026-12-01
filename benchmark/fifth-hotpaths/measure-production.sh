#!/usr/bin/env bash
set -euo pipefail
typephp_before=$1
typephp_old_lib=$2
typephp_after=$3
typephp_new_lib=$4
typephp_zend=$5
typephp_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
typephp_iterations=${TYPEPHP_BENCH_ITERATIONS:-1000000}
typephp_affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then typephp_affinity=(taskset -c "$TYPEPHP_BENCH_CPU"); fi
for typephp_round in {0..9}; do
    case $((typephp_round % 3)) in
        0) typephp_order='before after zend';;
        1) typephp_order='after zend before';;
        2) typephp_order='zend before after';;
    esac
    for typephp_case in read_literal read_string read_integer read_mixed_payload store_integer store_float store_boolean mixed_add mixed_add_edge mixed_less mixed_less_edge array_less interpolation instanceof scalar_control; do
        for typephp_engine in $typephp_order; do
            printf '%s\t%s\t' "$typephp_round" "$typephp_engine"
            if [[ $typephp_engine == zend ]]; then
                "${typephp_affinity[@]}" "$typephp_zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_dir/run.php" "$typephp_case" "$typephp_iterations"
            elif [[ $typephp_engine == after ]]; then
                LD_LIBRARY_PATH="$typephp_new_lib:$LD_LIBRARY_PATH" "${typephp_affinity[@]}" "$typephp_after" "$typephp_case" "$typephp_iterations"
            else
                LD_LIBRARY_PATH="$typephp_old_lib:$LD_LIBRARY_PATH" "${typephp_affinity[@]}" "$typephp_before" "$typephp_case" "$typephp_iterations"
            fi
        done
    done
done
