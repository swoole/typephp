#!/usr/bin/env bash
set -euo pipefail
typephp_before=$1
typephp_before_library=$2
typephp_after=$3
typephp_after_library=$4
typephp_zend=$5
typephp_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
typephp_script="$typephp_dir/run.php"
typephp_cases='coalesce_string coalesce_integer isset_string key_exists_string associative_three associative_eight append_sixteen fill_sixteen_control overwrite_string overwrite_integer scalar_control'
if [[ ${6:-} == write-edge ]]; then
    typephp_script="$typephp_dir/run-write-edge.php"
    typephp_cases='insert_integer insert_string'
elif [[ ${6:-} == presence-edge ]]; then
    typephp_script="$typephp_dir/run-presence-edge.php"
    typephp_cases='mixed_string mixed_integer variable_isset numeric_string_isset'
fi
typephp_iterations=${TYPEPHP_BENCH_ITERATIONS:-1000000}
typephp_affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then typephp_affinity=(taskset -c "$TYPEPHP_BENCH_CPU"); fi
for typephp_round in {0..9}; do
    case $((typephp_round % 3)) in
        0) typephp_order='before after zend';;
        1) typephp_order='after zend before';;
        2) typephp_order='zend before after';;
    esac
    for typephp_case in $typephp_cases; do
        for typephp_engine in $typephp_order; do
            printf '%s\t%s\t' "$typephp_round" "$typephp_engine"
            if [[ $typephp_engine == zend ]]; then
                "${typephp_affinity[@]}" "$typephp_zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_script" "$typephp_case" "$typephp_iterations"
            elif [[ $typephp_engine == before ]]; then
                LD_LIBRARY_PATH="$typephp_before_library:${LD_LIBRARY_PATH:-}" "${typephp_affinity[@]}" "$typephp_before" "$typephp_case" "$typephp_iterations"
            else
                LD_LIBRARY_PATH="$typephp_after_library:${LD_LIBRARY_PATH:-}" "${typephp_affinity[@]}" "$typephp_after" "$typephp_case" "$typephp_iterations"
            fi
        done
    done
done
