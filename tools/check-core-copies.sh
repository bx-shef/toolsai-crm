#!/usr/bin/env bash
# Сверка общих алгоритмов с локальным клоном bx-shef/toolsai.
set -eu
cd "$(dirname "$0")/.."
core=${1:?Укажите путь к клону bx-shef/toolsai}
for file in lib/analysis/timeline.php lib/stats/period.php lib/stats/scoreresult.php
do
	test -f "$file" && test -f "$core/$file" || exit 1
	diff -u --strip-trailing-cr "$core/$file" <(sed 's/ToolsAiCrm/ToolsAi/g' "$file")
done
