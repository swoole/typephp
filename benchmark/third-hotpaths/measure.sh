#!/usr/bin/env bash
set -euo pipefail
typephp_binary=$1
typephp_zend=$2
typephp_prototype=${3:-}
typephp_script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
typephp_iterations=${TYPEPHP_BENCH_ITERATIONS:-1000000}
typephp_affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then
    typephp_affinity=(taskset -c "$TYPEPHP_BENCH_CPU")
fi
for typephp_round in {0..9}; do
    typephp_order='typephp zend'
    if (( typephp_round % 2 )); then typephp_order='zend typephp'; fi
    if [[ -n $typephp_prototype ]]; then
        case $((typephp_round % 3)) in
            0) typephp_order='before prototype zend';;
            1) typephp_order='prototype zend before';;
            2) typephp_order='zend before prototype';;
        esac
    fi
    for typephp_case in strict_string strict_string_control strict_empty strict_empty_control strict_mixed_int strict_mixed_int_control strict_mixed_string strict_mixed_string_control property_compare property_compare_control property_bool property_bool_control is_array is_array_control concat_three packed_dynamic ord_offset; do
        for typephp_engine in $typephp_order; do
            printf '%s\t%s\t' "$typephp_round" "$typephp_engine"
            if [[ $typephp_engine == zend ]]; then
                "${typephp_affinity[@]}" "$typephp_zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_script_dir/run.php" "$typephp_case" "$typephp_iterations"
            elif [[ $typephp_engine == prototype ]]; then
                "${typephp_affinity[@]}" "$typephp_prototype" "$typephp_case" "$typephp_iterations"
            else
                "${typephp_affinity[@]}" "$typephp_binary" "$typephp_case" "$typephp_iterations"
            fi
        done
    done
done
