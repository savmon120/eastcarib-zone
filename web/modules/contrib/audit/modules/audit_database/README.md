# Audit Database

Analyzes database size, table sizes, primary keys, fragmentation, leftover
field tables, cache bin placement and logging configuration.

## Why This Matters

Large tables slow down queries and backups. Cache and log tables that stay in
the database add load, and tables without a primary key cause performance and
replication problems.

## What It Checks

Table statistics are only read on MySQL and MariaDB, for tables with this
site's prefix. On other databases the table checks say so and are left out of
the score.

- **Database Size** (weight 10): total size against the threshold, warning at
  50% (`DATABASE_SIZE_WARNING`) and error at 90% (`DATABASE_SIZE_CRITICAL`).
- **Table Sizes** (10): tables at 80% of the table threshold are warnings and
  at 100% errors (`TABLE_SIZE_WARNING`, `TABLE_SIZE_CRITICAL`).
- **Primary Keys** (16): tables without a primary key
  (`MISSING_PRIMARY_KEY`).
- **Cache Backend** (16): no Redis or Memcache while large cache bins live in
  MySQL (`NO_EXTERNAL_CACHE`).
- **Cache Configuration** (12): Redis or Memcache is installed but bins still
  hold data in MySQL (`CACHE_BINS_MISCONFIGURED`). `cache_form` is expected to
  stay in the database.
- **Logging Configuration** (10): database logging without syslog
  (`DBLOG_WITHOUT_SYSLOG`).
- **Table Fragmentation** (13): `TABLE_FRAGMENTED`. InnoDB tables count only
  with more than 10 MB of free space and more than 10 MB of data.
- **Deleted and Orphaned Field Tables** (13): `field_deleted_*` tables
  (`DELETED_FIELD_TABLE`) and field tables of content entity types that no
  installed field storage uses (`ORPHANED_FIELD_TABLE`). They are only
  reported; the audit never changes the database.
- **Table Inventory** (informational): all tables with size and row count.

## Configuration

- Table size threshold (`table_size_threshold`, default 100 MB).
- Total database size threshold (`database_size_threshold`, default 1000 MB).
- Ignore cache backend warnings (`ignore_cache_backend_warnings`, default off):
  no score penalty for missing Redis/Memcache. The Cache audit has its own
  setting.
- Ignore database logging warnings (`ignore_dblog_warnings`, default off): no
  score penalty for dblog without syslog.
