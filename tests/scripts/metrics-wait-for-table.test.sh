#!/bin/bash
#
# The metrics service starts beside core, whose migrations create server_metrics. Until the migration has run it
# waits for the table, says so once, and keeps tolerating it in the insert loop, without an
# "ERROR - Failed to insert metrics: no such table: server_metrics" line.
#
#   bash tests/scripts/metrics-wait-for-table.test.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")/../../scripts" && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# The script is Python; its dependencies (psutil, mysql-connector-python) are the metrics image's, not the host's.
command -v python3 >/dev/null 2>&1 || {
    echo "  skip  python3 is not installed"
    echo
    echo "0 passed, 0 failed (skipped)"
    exit 0
}

python3 - "$SCRIPT_DIR/server_metrics.py" "$TMP" >"$TMP/out" 2>&1 <<'PY'
import importlib.util
import io
import logging
import os
import sqlite3
import sys
import threading
import time
import types

path, tmp = sys.argv[1], sys.argv[2]

# The script imports these at the top; the metrics image has them, this host may not.
psutil = types.ModuleType("psutil")
psutil.cpu_percent = lambda interval=None: 1.0
psutil.getloadavg = lambda: (0.1, 0.2, 0.3)
psutil.disk_io_counters = lambda perdisk=False: {}
psutil.net_io_counters = lambda pernic=False: {}
psutil.virtual_memory = lambda: types.SimpleNamespace(percent=1.0)
psutil.swap_memory = lambda: types.SimpleNamespace(percent=0.0)
psutil.disk_usage = lambda path: types.SimpleNamespace(total=100, free=50)
mysql = types.ModuleType("mysql")
connector = types.ModuleType("mysql.connector")


class MySQLError(Exception):
    def __init__(self, message, errno=None):
        super().__init__(message)
        self.errno = errno


connector.Error = MySQLError
mysql.connector = connector
sys.modules.update({"psutil": psutil, "mysql": mysql, "mysql.connector": connector})

spec = importlib.util.spec_from_file_location("server_metrics", path)
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)

# What the service logs, collected here instead of on stderr.
stream = io.StringIO()
root = logging.getLogger()
root.handlers = [logging.StreamHandler(stream)]
root.setLevel(logging.INFO)

failures = []


def say(ok, what):
    print(("ok|" if ok else "fail|") + what)
    if not ok:
        failures.append(what)


COLUMNS = """CREATE TABLE server_metrics (timestamp TEXT, cpu_percent REAL, cpu_load_avg_1 REAL,
    cpu_load_avg_5 REAL, cpu_load_avg_15 REAL, ram_percent REAL, swap_percent REAL, disk_read_bps REAL,
    disk_write_bps REAL, disk_read_iops REAL, disk_write_iops REAL, net_in_bps REAL, net_out_bps REAL,
    net_in_pps REAL, net_out_pps REAL, disk_percent REAL)"""

# Both backends' wording, and nothing else, is the table being absent.
say(mod.missing_table(sqlite3.OperationalError("no such table: server_metrics")),
    "sqlite's 'no such table' is a missing table")
say(mod.missing_table(MySQLError("Table 'core.server_metrics' doesn't exist", errno=1146)),
    "MySQL's 1146 is a missing table")
say(not mod.missing_table(sqlite3.OperationalError("database is locked")),
    "a locked database is not a missing table")
say(not mod.missing_table(MySQLError("Can't connect to MySQL server", errno=2003)),
    "an unreachable server is not a missing table")

# No table at all: the wait gives up quietly rather than raising or logging an ERROR.
no_table = sqlite3.connect(os.path.join(tmp, "no-table.sqlite"))
started = time.monotonic()
waited = mod.wait_for_metrics_table(no_table, timeout=2)
elapsed = time.monotonic() - started
say(waited is False, "with no table the wait returns instead of raising")
say(elapsed >= 2, "it waited its timeout (%.1fs)" % elapsed)
log = stream.getvalue()
say("ERROR" not in log, "giving up on a missing table logs no ERROR")
say("Waiting for core's migrations" in log, "it says once what it is waiting for")

# The migration creates the table a second later: the wait picks it up and says nothing more.
stream.truncate(0)
stream.seek(0)
appears = os.path.join(tmp, "appears.sqlite")
sqlite3.connect(appears).close()
connection = sqlite3.connect(appears, timeout=5)


def migrate():
    time.sleep(1)
    c = sqlite3.connect(appears)
    c.execute("CREATE TABLE server_metrics (timestamp TEXT)")
    c.commit()
    c.close()


threading.Thread(target=migrate, daemon=True).start()
started = time.monotonic()
waited = mod.wait_for_metrics_table(connection, timeout=30)
say(waited is True, "a table the migration creates while waiting is picked up")
say(time.monotonic() - started < 30, "as soon as it appears")

# main() with the wait timed out (as on a slow migration): the insert loop tolerates the missing table with an INFO,
# and the metrics land once it is there.
stream.truncate(0)
stream.seek(0)
db = os.path.join(tmp, "loop.sqlite")
sqlite3.connect(db).close()
os.environ["DB_CONNECTION"] = "sqlite"
os.environ["DB_DATABASE"] = db
os.environ["METRICS_SNAPSHOT_INTERVAL"] = "3"
mod.wait_for_metrics_table = lambda connection, timeout=0: False
threading.Thread(target=mod.main, daemon=True).start()
time.sleep(4)
c = sqlite3.connect(db)
c.execute(COLUMNS)
c.commit()
time.sleep(4.5)
rows = c.execute("SELECT COUNT(*) FROM server_metrics").fetchone()[0]
c.close()
log = stream.getvalue()
say("recording server metrics every 3s" not in log, "a wait that gave up does not say metrics are recorded")
say("ERROR" not in log, "an insert before the migration logs no ERROR")
say("not there yet" in log, "the loop says the table is not there yet and tries again")
say(rows >= 1, "and the metrics land once it exists (%d rows)" % rows)

# The table is there from the start: the last line of a healthy service's log says it records, not that it waits.
stream.truncate(0)
stream.seek(0)
ready = os.path.join(tmp, "ready.sqlite")
c = sqlite3.connect(ready)
c.execute(COLUMNS)
c.commit()
c.close()
os.environ["DB_DATABASE"] = ready
spec2 = importlib.util.spec_from_file_location("server_metrics_ready", path)
fresh = importlib.util.module_from_spec(spec2)
spec2.loader.exec_module(fresh)
threading.Thread(target=fresh.main, daemon=True).start()
time.sleep(1)
log = stream.getvalue()
say("recording server metrics every 3s" in log, "once the table is there it says metrics are being recorded")
say(log.strip().splitlines()[-1:] != [] and "Waiting for core's migrations" not in log.strip().splitlines()[-1],
    "the log does not end on the wait")
sys.exit(1 if failures else 0)
PY
PY_RC=$?

PASS=0
FAIL=0
while IFS='|' read -r status what; do
    case "$status" in
    ok)
        printf '  ok    %s\n' "$what"
        PASS=$((PASS + 1))
        ;;
    fail)
        printf '  FAIL  %s\n' "$what"
        FAIL=$((FAIL + 1))
        ;;
    *) printf '        %s\n' "$status$what" ;;
    esac
done <"$TMP/out"

# A crashed check is a failure, not an empty green run.
if [ "$PY_RC" -ne 0 ] && [ "$FAIL" -eq 0 ]; then
    printf '  FAIL  the checks ran (python3 exited %s)\n' "$PY_RC"
    FAIL=$((FAIL + 1))
fi

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
