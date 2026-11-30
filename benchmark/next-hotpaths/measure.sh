#!/usr/bin/env bash
set -euo pipefail

if (( $# != 3 )); then
    echo "Usage: $0 BEFORE_BINARY AFTER_BINARY PHP_BINARY > samples.tsv" >&2
    exit 2
fi
typephp_before=$1
typephp_after=$2
typephp_php=$3
typephp_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
typephp_iterations=${TYPEPHP_BENCH_ITERATIONS:-1000000}
typephp_prefix=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then
    typephp_prefix=(taskset -c "$TYPEPHP_BENCH_CPU")
fi

for typephp_round in {0..9}; do
    case $((typephp_round % 3)) in
        0) typephp_order='before after zend' ;;
        1) typephp_order='after zend before' ;;
        2) typephp_order='zend before after' ;;
    esac
    for typephp_case in literal_construct literal_cached clamp_computed clamp_control nested_read property_arithmetic property_cast; do
        for typephp_build in $typephp_order; do
            printf '%s\t%s\t' "$typephp_round" "$typephp_build"
            case $typephp_build in
                before) "${typephp_prefix[@]}" "$typephp_before" "$typephp_case" "$typephp_iterations" ;;
                after) "${typephp_prefix[@]}" "$typephp_after" "$typephp_case" "$typephp_iterations" ;;
                zend) "${typephp_prefix[@]}" "$typephp_php" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_dir/run.php" "$typephp_case" "$typephp_iterations" ;;
            esac
        done
    done
done
