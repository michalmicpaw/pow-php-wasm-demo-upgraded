#!/usr/bin/env bash
# Uruchamia wszystkie testy. Użycie: bash tests/run-all.sh
set -u
cd "$(dirname "$0")/.."

status=0
for t in tests/GuardTest.php tests/WasmCompatTest.php tests/HttpTest.php; do
    echo
    echo "################ $t"
    php "$t" || status=1
done

echo
if [ "$status" -eq 0 ]; then
    echo "WSZYSTKIE TESTY PRZESZŁY"
else
    echo "SĄ BŁĘDY W TESTACH" >&2
fi
exit "$status"
