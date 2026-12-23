#!/usr/bin/env bash
# Import a release from a local PHP-Parser repository without changing its checkout.
set -euo pipefail
if [[ $# != 2 || ! $2 =~ ^v5\.[0-9]+\.[0-9]+$ ]]; then
    echo "Usage: $0 /path/to/PHP-Parser v5.x.y" >&2
    exit 1
fi
repo=$(cd "$1" && pwd)
tag=$2
cd "$(dirname "$0")/.."
commit=$(git -C "$repo" rev-parse --verify "refs/tags/$tag^{commit}")
stage=$(mktemp -d "$PWD/.sync-XXXXXXXX")
trap 'rm -rf "$stage"' EXIT

# git archive omits grammar/ via export-ignore. Use a private index to extract
# just the selected paths with their original modes, including deleted-file handling.
(
    export GIT_INDEX_FILE="$stage/index"
    git -C "$repo" ls-tree -rz "$commit" -- lib grammar LICENSE |
        git -C "$repo" update-index -z --index-info
    git -C "$repo" -c core.autocrlf=false checkout-index --all --prefix="$stage/import/"
)
test -s "$stage/import/grammar/php.y"
test -s "$stage/import/lib/PhpParser/ParserAbstract.php"
test -s "$stage/import/LICENSE"

# Repeating the same import is safe even before the first import is committed.
if diff -qr upstream "$stage/import" >/dev/null; then
    replace=false
else
    [[ $? == 1 ]] || exit 1
    status=$(git status --porcelain --ignored -- upstream)
    if [[ -n $status ]]; then
        echo "Local changes under parser/upstream. Aborting import." >&2
        exit 1
    fi
    replace=true
fi

# Change only the version fields. Fail before installing the mirror if a
# source layout change makes either edit ambiguous.
version=${tag#v}
composer=../composer.json
cache=../src/Build/AstCache.php
sed -E "s|^([[:space:]]*\"nikic/php-parser\": \")5\.[0-9]+\.[0-9]+\"$|\1$version\"|" "$composer" > "$stage/composer.json"
sed -E "s|^([[:space:]]*public const string PARSER_VERSION = ')5\.[0-9]+\.[0-9]+';$|\1$version';|" "$cache" > "$stage/AstCache.php"
php -n -r '
    $composer = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    if (($composer["replace"]["nikic/php-parser"] ?? null) !== $argv[2]) {
        throw new RuntimeException("Check composer.json replace version");
    }
' "$stage/composer.json" "$version"
grep -Fq "public const string PARSER_VERSION = '$version';" "$stage/AstCache.php"
printf '%s %s\n' "$tag" "$commit" > "$stage/UPSTREAM_VERSION"

if $replace; then
    mv upstream "$stage/previous"
    mv "$stage/import" upstream || { mv "$stage/previous" upstream; exit 1; }
fi
for file in "$composer" "$cache" UPSTREAM_VERSION; do
    updated="$stage/${file##*/}"
    cmp -s "$updated" "$file" || mv "$updated" "$file"
done
echo "PHP-Parser $tag ($commit)"
