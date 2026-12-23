#!/bin/sh
# Run every check:  sh tests/run.sh   (no WordPress, database or model needed)
cd "$(dirname "$0")/.." || exit 1
fail=0
echo "== PHP syntax"
find plugins tests -name '*.php' -print0 | xargs -0 -n1 -P4 php -l 2>&1 | grep -v '^No syntax errors' && fail=1
echo "== PHP tests"
php tests/php/run.php || fail=1
echo "== Python tests"
python3 -m unittest discover -s tests/python -q || fail=1
echo "== Python syntax"
python3 -m py_compile worker/*.py || fail=1
[ "$fail" = 0 ] && echo "ALL PASSED" || echo "FAILED"
exit "$fail"
