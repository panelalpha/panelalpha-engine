import sqlite3
import mysql.connector
import psutil
import time
import json
import logging
import os
from datetime import datetime

logging.basicConfig(level=logging.INFO, format='%(asctime)s - %(levelname)s - %(message)s')

# The host disk projects live on (every account's files and images are under
# /home), mounted read-only. Same path as core's DataDisk.
DATA_DISK = "/home"

# int-updater.sh sets DB_CONNECTION=mysql (docker-compose.yml's CORE_DB_*
# overrides) only for a host it found already running core-db -- everyone
# else, sqlite is the default. Both backends' drivers are always installed
# (Dockerfile-metrics), so which one runs is a runtime decision, not a build
# one.
def is_mysql():
    return os.getenv("DB_CONNECTION", "sqlite") == "mysql"

# Same tuning as core/config/database.php's sqlite connection: WAL lets core
# and this daemon write concurrently, busy_timeout makes SQLite retry a locked
# database internally before raising, instead of failing the write outright.
def connect_to_db_sqlite(path):
    try:
        connection = sqlite3.connect(path, timeout=5)
        connection.execute("PRAGMA journal_mode=WAL")
        connection.execute("PRAGMA synchronous=NORMAL")
        connection.execute("PRAGMA busy_timeout=5000")
        logging.info("Connected to database successfully.")
        return connection
    except sqlite3.Error as e:
        logging.error(f"Database connection error: {e}")
    return None

def connect_to_db_mysql(config):
    try:
        connection = mysql.connector.connect(**config)
        if connection.is_connected():
            logging.info("Connected to database successfully.")
            return connection
    except mysql.connector.Error as e:
        logging.error(f"Database connection error: {e}")
    return None

# Per-device deltas: psutil's totals sum every NIC, so an account's veth going
# away drops its lifetime traffic out of the total and the rate goes negative.
DISK_FIELDS = ("read_bytes", "write_bytes", "read_count", "write_count")
NET_FIELDS = ("bytes_recv", "bytes_sent", "packets_recv", "packets_sent")

def disk_snapshot():
    # perdisk=True also lists partitions; keep whole disks only, as the
    # perdisk=False total does, so sda1 is not counted again inside sda.
    disks = psutil.disk_io_counters(perdisk=True) or {}
    return {
        name: {f: getattr(c, f) for f in DISK_FIELDS}
        for name, c in disks.items()
        if os.path.exists("/sys/block/" + name.replace("/", "!"))
    }

def net_snapshot():
    nics = psutil.net_io_counters(pernic=True) or {}
    return {name: {f: getattr(c, f) for f in NET_FIELDS} for name, c in nics.items()}

def counter_rate(prev, cur, field, elapsed):
    # Devices that came or went between samples are skipped, and a counter
    # that went backwards (reset) counts as no traffic.
    total = 0
    for name, counters in cur.items():
        if name in prev:
            total += max(0, counters[field] - prev[name][field])
    return total / elapsed

# Share of the disk not available, as core's /metrics/current computes
# it: (total - available) / total. psutil's own percent leaves the root
# reserve out, like df, and would disagree with the live figure by ~2 points.
def data_disk_percent():
    try:
        usage = psutil.disk_usage(DATA_DISK)
        return round((usage.total - usage.free) / usage.total * 100, 2)
    except (OSError, ZeroDivisionError) as e:
        logging.error(f"Cannot read {DATA_DISK} usage: {e}")
        return None

def collect_metrics(prev_metrics):
    try:
        now = time.time()
        elapsed = now - prev_metrics.get("timestamp", now)
        if elapsed <= 0:
            elapsed = 1  # avoid division by zero

        cpu = psutil.cpu_percent(interval=None)
        load_avg = psutil.getloadavg()

        disk = disk_snapshot()
        net = net_snapshot()
        prev_disk = prev_metrics.get("disk", {})
        prev_net = prev_metrics.get("net", {})

        prev_metrics.update({"timestamp": now, "disk": disk, "net": net})

        return {
            "timestamp": datetime.fromtimestamp(now).strftime("%Y-%m-%d %H:%M:%S"),
            "cpu_percent": cpu,
            "cpu_load_avg_1": load_avg[0],
            "cpu_load_avg_5": load_avg[1],
            "cpu_load_avg_15": load_avg[2],
            "ram_percent": psutil.virtual_memory().percent,
            "swap_percent": psutil.swap_memory().percent,
            "disk_read_bps": counter_rate(prev_disk, disk, "read_bytes", elapsed),
            "disk_write_bps": counter_rate(prev_disk, disk, "write_bytes", elapsed),
            "disk_read_iops": counter_rate(prev_disk, disk, "read_count", elapsed),
            "disk_write_iops": counter_rate(prev_disk, disk, "write_count", elapsed),
            "net_in_bps": counter_rate(prev_net, net, "bytes_recv", elapsed),
            "net_out_bps": counter_rate(prev_net, net, "bytes_sent", elapsed),
            "net_in_pps": counter_rate(prev_net, net, "packets_recv", elapsed),
            "net_out_pps": counter_rate(prev_net, net, "packets_sent", elapsed),
            "disk_percent": data_disk_percent(),
        }

    except Exception as e:
        logging.error(f"Failed to collect system metrics: {e}")
        return None

def get_interval(default=3, min_value=3):
    interval = os.getenv("METRICS_SNAPSHOT_INTERVAL")
    if interval is not None:
        try:
            interval = int(interval)
            if interval < min_value:
                print(f"Warning: Interval is less than minimum value. Using default: {default}")
                return default
            return interval
        except ValueError:
            print("Warning: METRICS_SNAPSHOT_INTERVAL must be an integer. Using default value.")
    return default

# core's entrypoint creates the file before chowning storage, but this
# container has no entrypoint of its own and may start first -- wait rather
# than crash-loop on a path that appears moments later.
def wait_for_db_file(path, timeout=60):
    waited = 0
    while not os.path.exists(path):
        if waited >= timeout:
            return False
        logging.info(f"Waiting for {path} to exist...")
        time.sleep(2)
        waited += 2
    return True

# core's migrations create server_metrics, and this service starts beside core:
# on a fresh install the first INSERT can come before the table exists, an
# error nobody can act on. Both backends say it differently.
def missing_table(error):
    if isinstance(error, sqlite3.OperationalError):
        return "no such table" in str(error).lower()
    return getattr(error, "errno", None) == 1146 or "doesn't exist" in str(error).lower()

# Wait, quietly, for core to finish migrating. A timeout is not an error either:
# main() goes on and the insert loop below keeps tolerating the table, so the
# service starts collecting as soon as the table appears.
def wait_for_metrics_table(connection, timeout=120):
    waited = 0
    announced = False
    while True:
        cursor = connection.cursor()
        try:
            cursor.execute("SELECT 1 FROM server_metrics LIMIT 1")
            return True
        except (sqlite3.OperationalError, mysql.connector.Error) as e:
            if not missing_table(e):
                logging.warning(f"Cannot read the server_metrics table: {e}")
                return False
            if not announced:
                logging.info("Waiting for core's migrations to create the server_metrics table...")
                announced = True
        finally:
            cursor.close()
        if waited >= timeout:
            logging.warning(
                f"The server_metrics table is still missing after {timeout}s; metrics start when core has migrated."
            )
            return False
        time.sleep(2)
        waited += 2

def main():
    mysql_mode = is_mysql()

    if mysql_mode:
        db_config = {
            "user": os.getenv("DB_USERNAME"),
            "password": os.getenv("DB_PASSWORD"),
            "host": "127.0.0.1",
            "database": os.getenv("DB_DATABASE"),
            "port": 3306,
        }
        if not all(db_config.values()):
            logging.error("One or more required environment variables are missing.")
            return
        connection = connect_to_db_mysql(db_config)
    else:
        db_path = os.getenv("DB_DATABASE")
        if not db_path:
            logging.error("DB_DATABASE environment variable is missing.")
            return
        if not wait_for_db_file(db_path):
            logging.error(f"{db_path} never appeared; giving up.")
            return
        connection = connect_to_db_sqlite(db_path)

    if not connection:
        return

    cursor = connection.cursor()

    interval = get_interval()

    # Before anything is collected: core may still be migrating. A successful insert logs nothing, so without this line
    # the log of a healthy service ended on "Waiting for core's migrations..." for good, and read as a service stuck there.
    if wait_for_metrics_table(connection):
        logging.info(f"The server_metrics table is there; recording server metrics every {interval}s.")

    prev_metrics = {
        "timestamp": time.time(),
        "disk": disk_snapshot(),
        "net": net_snapshot(),
    }

    placeholder = "%s" if mysql_mode else "?"
    values_clause = ", ".join([placeholder] * 16)

    try:
        while True:
            time.sleep(interval)
            metrics = collect_metrics(prev_metrics)
            if not metrics:
                logging.error("Skipping insertion due to failed metrics collection.")
                time.sleep(1)
                continue
            query = f"""
                INSERT INTO server_metrics (
                    timestamp,
                    cpu_percent,
                    cpu_load_avg_1,
                    cpu_load_avg_5,
                    cpu_load_avg_15,
                    ram_percent,
                    swap_percent,
                    disk_read_bps,
                    disk_write_bps,
                    disk_read_iops,
                    disk_write_iops,
                    net_in_bps,
                    net_out_bps,
                    net_in_pps,
                    net_out_pps,
                    disk_percent
                )
                VALUES ({values_clause})
            """
            params = (
                metrics["timestamp"],
                metrics["cpu_percent"],
                metrics["cpu_load_avg_1"],
                metrics["cpu_load_avg_5"],
                metrics["cpu_load_avg_15"],
                metrics["ram_percent"],
                metrics["swap_percent"],
                metrics["disk_read_bps"],
                metrics["disk_write_bps"],
                metrics["disk_read_iops"],
                metrics["disk_write_iops"],
                metrics["net_in_bps"],
                metrics["net_out_bps"],
                metrics["net_in_pps"],
                metrics["net_out_pps"],
                metrics["disk_percent"],
            )

            # A locked database (core mid-write under WAL) is transient --
            # busy_timeout already waits inside sqlite3, so a retry here only
            # covers the rare case that outlasts it. mysql.connector has no
            # equivalent lock here (InnoDB queues writers itself), so it
            # keeps the original one-shot behavior.
            attempts = 0
            while True:
                try:
                    cursor.execute(query, params)
                    connection.commit()
                    # logging.info("Metrics inserted successfully.")
                    break
                except (sqlite3.OperationalError, mysql.connector.Error) as e:
                    attempts += 1
                    if isinstance(e, sqlite3.OperationalError) and "locked" in str(e).lower() and attempts < 3:
                        time.sleep(1)
                        continue
                    if missing_table(e):
                        # The table came and went (a migration retried, or this started first): nothing an
                        # operator can act on, and the next interval tries again.
                        logging.info("The server_metrics table is not there yet; retrying at the next interval.")
                        break
                    logging.error(f"Failed to insert metrics: {e}")
                    break

    except KeyboardInterrupt:
        logging.info("Terminating script.")
    except Exception as e:
        logging.error(f"Unexpected error: {e}")
    finally:
        cursor.close()
        if mysql_mode:
            if connection.is_connected():
                connection.close()
        else:
            connection.close()
        logging.info("Database connection closed.")

if __name__ == "__main__":
    main()
