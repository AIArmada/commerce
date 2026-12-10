---
title: Scalable ingestion and capacity verification
---

# Scalable ingestion and capacity verification

## Storage and operational design

PostgreSQL 19 is the durable source of truth. New tables have distinct responsibilities: inbox for acknowledgment and recoverable processing, hourly metrics for UTC-hour aggregates, projection work for transactional refresh obligations. The existing events table retains its global property/source/idempotency uniqueness and adds a property/received-time B-tree, a received-time BRIN, and a JSONB containment GIN index. The activity API uses keyset cursors ordered by occurrence time and event ID. No partitioning, new broker or database migration backfill is introduced. Partitioning requires measured benefit and a design preserving global deduplication.

The worker uses the same event normalization, consent and persistence as single-event ingestion; receipt status and raw event/identity/session/projection work commit together. Quarantine is retained only for the configured retention horizon and is scrubbed on consent changes. Batch requests validate each member, then durably commit accepted members in one database transaction with member savepoints. Valid event keys are processed in canonical key order to prevent reversed-batch lock cycles; the response retains original request order. Known member rejections remain independent; an unexpected database failure rolls back unacknowledged batch writes, allowing idempotent retry. Terminal receipts are operational records, not independent analytical contributions. The ready-inbox scans have status/availability/ID indexes for both global and owner-specific workers; projection scans have an owner/ID index alongside the primary key. Immediate and deferred producers share a transaction-scoped event-key advisory lock; an immediate request encountering a reserved pending or quarantined receipt returns a conflict rather than replacing the accepted payload. Projection rows are consumed atomically with refreshes. Advisory locks serialize refresh writers per property; one additional query per property batch is intentional. Retention and reports have separate horizons. Before raw pruning advances a property's monotonic pruning watermark, pending accepted receipts and projection obligations for affected buckets must drain. Monitor lag and run the inbox and projection workers regularly to keep retention on schedule. Daily and hourly buckets overlapping the watermark are finalized snapshots; late observations into finalized event buckets are explicitly rejected (HTTP 422 or a retention_expired batch receipt), and older session-start buckets are not reopened by later session activity. Range aggregation skips finalized buckets, while explicit refresh requests for a finalized bucket are rejected. This prevents partially retained raw data from silently replacing historical rollups.

Use signals:health for owner-scoped retained record counts, inbox status/backlog age, processing age and projection lag. Monitor the structured batch log for accepted/rejected/duplicate counts and response latency. Physical storage is a database-operator metric, not a tenant API metric; use pg_total_relation_size against the configured events/inbox/hourly/daily/projection table names, including indexes. Monitor WAL, I/O, dead tuples and autovacuum separately. The existing alert scheduler remains required.

## Reproducible capacity workload

The PostgreSQL engine suite includes SignalsEngineLoadProfileTest.php. It runs on the disposable sigeng_ engine database; never point it at production. From the repository root with PHP 8.6, dependencies installed and an available PostgreSQL 19 service:

```sh
SIGNALS_ENGINE_PGSQL_DATABASE=sigeng_load \
SIGNALS_ENGINE_PGSQL_HOST=127.0.0.1 \
SIGNALS_ENGINE_PGSQL_PORT=5432 \
SIGNALS_ENGINE_PGSQL_USER=postgres \
SIGNALS_ENGINE_PGSQL_PASSWORD=your-test-password \
SIGNALS_ENGINE_LOAD_SECONDS=60 \
vendor/bin/pest tests/src/Signals/Feature/Engine/SignalsEngineLoadProfileTest.php
```

| Model | Average arrivals | Default steady interval | Producers | Inbox consumers | Projection workers | Dashboard readers |
|---|---:|---:|---:|---:|---:|---:|
| 1M events/day | 11.574/s | 5 seconds | 4 | 2 | 1 | 1 |
| 10M events/day | 115.741/s | 5 seconds | 4 | 2 | 1 | 1 |

Each producer schedules arrivals at the model rate, then issues its share of a one-second arrival burst without pacing. All use real consent grants, unique event keys, repeat visitor/session IDs, the durable acceptance service and independent PostgreSQL connections. Workers and dashboard queries run concurrently. Measure service time and scheduled-to-commit latency (including producer backlog), separately reporting burst p95. The dashboard measures both uncached application reads inside a transaction and process-local warm cache reads. OS/PostgreSQL buffers are not flushed. The test reports machine, CPU/memory excerpts, PHP/PostgreSQL version/isolation, shared buffers, physical relation bytes, elapsed time, receipt/event/day/hour totals, latency quantiles and backlog drain. It asserts conservation of every acknowledged event, including projection obligations, verifies nonempty latency samples and enforces the 100 ms acceptance and 500 ms uncached-dashboard p95 targets. The profile also records total elapsed time through backlog drain; the separate inbox race tests exercise concurrent duplicate acceptance, competing consumers/projection workers and failure after the event write but before receipt commit.

The default run is a short arrival-rate profile, not a full-day soak, full-volume database, HTTP/network benchmark or production capacity certification. Set SIGNALS_ENGINE_LOAD_SECONDS from 5 to 300 for longer runs. For release certification run the two profiles on representative hardware and retained cardinality (including 1M/10M/100M actual event rows as applicable), record concurrency, property skew, event size, time range, network, cold and warm cache behavior, pruning/alert activity, and perform controlled worker termination/restart and database failure tests. Retain the raw output. Proposed gate is durable acceptance p95 <=100 ms and uncached dashboard p95 <=500 ms with no acknowledged loss; report misses rather than weakening the thresholds. Rate extrapolation alone does not prove the resident-volume gate. Do not advertise throughput until the corresponding workload has passed.

### Resident cardinality and hard process interruption

Set `SIGNALS_ENGINE_RESIDENT_EVENTS` (0–100,000,000) alongside `SIGNALS_ENGINE_LOAD_SECONDS` to populate a disposable benchmark property with synthetic, owner- and consent-scoped raw page views in one prior UTC hour. Fixture setup uses PostgreSQL `generate_series` in bounded transactions and establishes the reference day/hour totals before the concurrent workload starts. It is test-only data generation, not a production backfill or an ingestion throughput claim. New receipts and projection contributions must reconcile independently of the resident baseline. The profile records fixture cardinality and construction time separately. Run only on isolated capacity-test infrastructure with adequate disk space. The crash regression also kills a forked worker with SIGKILL after raw/session/identity/projection writes and immediately before the receipt status update, waits for PostgreSQL rollback and proves a replacement worker commits exactly one contribution.
