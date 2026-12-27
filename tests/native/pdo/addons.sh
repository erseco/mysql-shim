#!/bin/sh
# Use a new directory outside the release. Omeka installs only these pinned modules.
set -eu
mkdir "$1"
cd "$1"
mkdir modules themes
fetch() {
  archive=$(basename "$2")
  curl -fsSL "$2" -o "$archive"
  echo "$3  $archive" | sha256sum --check
  unzip -q "$archive" -d "$1"
}
fetch modules https://github.com/Daniel-KM/Omeka-S-module-Common/releases/download/3.4.98/Common-3.4.98.zip \
  1a1b8de76f9ec42887732aa2d943df3ca83b24fc0d5ea83b107f0be532802caf
fetch modules https://github.com/Daniel-KM/Omeka-S-module-EasyAdmin/releases/download/3.4.55/EasyAdmin-3.4.55.zip \
  6ae2d644e7a7bdb993cbb2f24a5ffb7a30bcd884f8a3eea1bc6d3add15bdd66b
fetch modules https://github.com/omeka-s-modules/Mapping/releases/download/v2.4.2/Mapping-2.4.2.zip \
  57510234074ef56507ec17f30dbc34f0b8dd070a7c55aa0d67b37fd26b3bc4ac
fetch themes https://github.com/omeka-s-themes/foundation-s/releases/download/v1.5.4/foundation-1.5.4.zip \
  4118268a144550bd58aa7614de0ba454f896565a283a73e532fff32e704ec054
