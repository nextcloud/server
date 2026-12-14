#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Measures where the time of a database test job goes. Only for the measurement pull request, not meant to be merged.
#
# Usage: bash .github/measure-database.sh before|after mysql|mariadb|pgsql|oci|sqlite
#   before: records the CPU counters, starts vmstat and prints the database's own statistics
#   after:  prints the CPU used during the tests, the vmstat samples and the database's statistics again
# DB_CONTAINER names the database container; it is empty for SQLite.

export LC_ALL=C
phase=$1
kind=$2
dir=${RUNNER_TEMP:-/tmp}/measure-database
mkdir -p "$dir"

db_cpu() {
	if [ -n "${DB_CONTAINER:-}" ]; then
		docker exec "$DB_CONTAINER" cat /sys/fs/cgroup/cpu.stat
	fi
}

db_stats() {
	case "$kind" in
	mysql)
		docker exec -i "$DB_CONTAINER" mysql -uroot -prootpassword --table --force 2>&1 <<'SQL' | grep -v 'Using a password'
SELECT @@version, @@log_bin, @@sync_binlog, @@performance_schema, @@innodb_flush_log_at_trx_commit;
SHOW GLOBAL STATUS WHERE Variable_name IN ('Uptime', 'Questions', 'Com_commit', 'Handler_commit', 'Handler_prepare', 'Innodb_os_log_fsyncs', 'Innodb_data_fsyncs', 'Innodb_log_waits', 'Innodb_os_log_written', 'Binlog_cache_use', 'Created_tmp_tables', 'Created_tmp_disk_tables');
SELECT event_name, count_star, ROUND(sum_timer_wait / 1e12, 2) AS seconds FROM performance_schema.events_waits_summary_global_by_event_name WHERE count_star > 0 AND event_name <> 'idle' ORDER BY sum_timer_wait DESC LIMIT 15;
SELECT LEFT(digest_text, 120) AS statement, count_star, ROUND(sum_timer_wait / 1e12, 2) AS seconds FROM performance_schema.events_statements_summary_by_digest ORDER BY sum_timer_wait DESC LIMIT 20;
SQL
		;;
	mariadb)
		docker exec -i "$DB_CONTAINER" mariadb -uroot -prootpassword --table --force 2>&1 <<'SQL'
SELECT @@version, @@log_bin, @@sync_binlog, @@performance_schema, @@innodb_flush_log_at_trx_commit;
SHOW GLOBAL STATUS WHERE Variable_name IN ('Uptime', 'Questions', 'Com_commit', 'Handler_commit', 'Handler_prepare', 'Innodb_os_log_fsyncs', 'Innodb_data_fsyncs', 'Innodb_log_waits', 'Innodb_os_log_written', 'Created_tmp_tables', 'Created_tmp_disk_tables');
SQL
		;;
	pgsql)
		docker exec -i "$DB_CONTAINER" psql -U root -d nextcloud -X -P pager=off 2>&1 <<'SQL'
SELECT version();
SELECT name, setting FROM pg_settings WHERE name IN ('autovacuum', 'synchronous_commit', 'fsync', 'full_page_writes', 'shared_buffers', 'data_directory');
SELECT xact_commit, xact_rollback, blks_read, blks_hit, tup_returned, tup_fetched, tup_inserted, tup_updated, tup_deleted, temp_files, temp_bytes FROM pg_stat_database WHERE datname = 'nextcloud';
SELECT sum(autovacuum_count) AS autovacuums, sum(autoanalyze_count) AS autoanalyzes, sum(vacuum_count) AS vacuums, sum(analyze_count) AS analyzes FROM pg_stat_all_tables;
\x on
SELECT * FROM pg_stat_wal;
SELECT * FROM pg_stat_bgwriter;
SELECT * FROM pg_stat_checkpointer;
\x off
SELECT backend_type, object, context, writes, fsyncs, fsync_time FROM pg_stat_io WHERE writes > 0 OR fsyncs > 0 ORDER BY backend_type, object, context;
SQL
		;;
	oci)
		docker exec -i "$DB_CONTAINER" sqlplus -s / as sysdba 2>&1 <<'SQL'
set linesize 200 pagesize 200 feedback off
column name format a45
column event format a50
column stat_name format a45
column job_name format a40
column value format a40
select name, value from v$parameter where name in ('cpu_count', 'commit_wait', 'commit_logging', 'sga_target', 'pga_aggregate_target');
column value format 999999999999999
select event, total_waits, round(time_waited_micro / 1e6, 2) seconds, round(time_waited_micro / nullif(total_waits, 0)) avg_us from v$system_event where wait_class <> 'Idle' order by time_waited_micro desc fetch first 20 rows only;
select stat_name, round(value / 1e6, 2) seconds from v$sys_time_model where stat_name in ('DB time', 'DB CPU', 'background cpu time', 'background elapsed time', 'parse time elapsed', 'hard parse elapsed time', 'sql execute elapsed time', 'connection management call elapsed time');
select name, value from v$sysstat where name in ('user commits', 'user rollbacks', 'redo synch writes', 'redo synch polls', 'redo synch time (usec)', 'redo writes', 'redo size', 'parse count (total)', 'parse count (hard)', 'execute count', 'user calls', 'recursive calls', 'CPU used by this session');
select job_name, to_char(actual_start_date, 'HH24:MI:SS') started, run_duration from dba_scheduler_job_run_details where actual_start_date > systimestamp - interval '3' hour order by actual_start_date;
SQL
		;;
	esac
}

case "$phase" in
before)
	head -1 /proc/stat > "$dir/cpu-before"
	db_cpu > "$dir/db-cpu-before"
	nohup vmstat -n -t 10 > "$dir/vmstat.log" 2>&1 &
	echo $! > "$dir/vmstat.pid"
	echo "CPUs: $(nproc) × $(lscpu | sed -n 's/^Model name: *//p')"
	echo "== Database statistics before the tests"
	db_stats
	;;
after)
	head -1 /proc/stat > "$dir/cpu-after"
	db_cpu > "$dir/db-cpu-after"
	kill "$(cat "$dir/vmstat.pid")" 2>/dev/null
	echo "CPUs: $(nproc) × $(lscpu | sed -n 's/^Model name: *//p')"
	# /proc/stat counts in clock ticks: user nice system idle iowait irq softirq steal
	paste -d' ' "$dir/cpu-before" "$dir/cpu-after" | awk -v hz="$(getconf CLK_TCK)" '{
		split("user nice system idle iowait irq softirq steal", names, " ")
		total = 0
		for (i = 1; i <= 8; i++) { d[i] = ($(i + 12) - $(i + 1)) / hz; total += d[i] }
		printf "== CPU time of the whole runner during the tests (seconds, all CPUs together):"
		for (i = 1; i <= 8; i++) printf " %s=%.1f", names[i], d[i]
		printf " | steal %.1f %% of all\n", (total > 0 ? 100 * d[8] / total : 0)
	}'
	if [ -s "$dir/db-cpu-before" ]; then
		echo "== CPU of the database container during the tests (cgroup cpu.stat, after minus before)"
		awk 'NR == FNR { before[$1] = $2; next } { printf "%s=%d\n", $1, $2 - before[$1] }' "$dir/db-cpu-before" "$dir/db-cpu-after"
	fi
	echo "== vmstat every 10 s during the tests (r = runnable processes, st = steal %)"
	cat "$dir/vmstat.log"
	echo "== Database statistics after the tests"
	db_stats
	;;
esac
exit 0
