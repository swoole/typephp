#!/usr/bin/env bash
set -euo pipefail
dir=$(cd "$(dirname "$0")" && pwd)
out=$dir/artifacts
compiler=${TPC:-$dir/../../bin/tpc.php}
: "${PHPX_HOME:?Point PHPX_HOME to a matching PHPX SDK}"
python3 "$dir/generate.py"
if (($# == 0)); then
    set -- index-std index-swiss records-std records-swiss array std swiss std-reserved swiss-reserved
fi
for engine in "$@"; do
    case $engine in
        array) source=$out/array.php ;;
        std|swiss) source=$out/map.php ;;
        std-reserved|swiss-reserved) source=$out/reserved.php ;;
        index-std|index-swiss) source=$dir/index.php ;;
        records-std|records-swiss) source=$dir/records.php ;;
        *) echo "Unknown engine $engine" >&2; exit 2 ;;
    esac
    backend=1
    if [[ $engine == *std* ]]; then backend=0; fi
    php -n "$compiler" "$source" --compiler "${CXX:-g++}" -O3 -D NDEBUG -D PHPX_USE_SWISS_MAP="$backend" \
        --job 1 --no-progress --build-dir "$out/build-$engine" --output "$out/bench-$engine"
    if [[ $engine == index-* ]]; then
        "$out/bench-$engine" 1024 2
    elif [[ $engine == records-* ]]; then
        for kind in object native mixed; do
            "$out/bench-$engine" "$kind" 1024 2 1
        done
    else
        "$out/bench-$engine" sparse 1024 2
    fi
done
