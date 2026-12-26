#!/bin/sh

set -eu

project_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
source_icon="$project_dir/ios-assets/AppIcon.svg"
output_dir="$project_dir/ios-assets"
master_icon="$output_dir/AppIcon-1024.png"

if ! command -v ffmpeg >/dev/null 2>&1; then
    echo "FFmpeg is required to render the SVG app icon." >&2
    exit 1
fi

ffmpeg -hide_banner -loglevel error -y \
    -i "$source_icon" \
    -frames:v 1 -pix_fmt rgb24 \
    "$master_icon"

for size in 40 58 60 80 87 120 180; do
    ffmpeg -hide_banner -loglevel error -y \
        -i "$master_icon" \
        -vf "scale=${size}:${size}:flags=lanczos" \
        -frames:v 1 -pix_fmt rgb24 \
        "$output_dir/AppIcon-${size}.png"
done

cp "$output_dir/AppIcon-120.png" "$output_dir/AppIcon60x60@2x.png"
cp "$output_dir/AppIcon-180.png" "$output_dir/AppIcon60x60@3x.png"

echo "Generated iOS icons in $output_dir"
