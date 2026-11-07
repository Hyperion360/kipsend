# Performance: what was measured, and what it means

These numbers come from `bin/loadtest`, run on one machine with temporary data. Treat them as a way to size a server, not as a promise. Rerun the tool on your own hardware before you rely on any figure here.

## What was and was not measured

Measured: the Kipsend application code and its SQLite database, driven over HTTP, from the command line, and by cron.

Not measured: Postfix, the network, DNS, and sender reputation. Mail in these tests goes to a fake sendmail (`bin/fake-sendmail`) that writes the message to a spool directory. No message left the machine and nothing used the network. How fast Postfix accepts mail, how fast remote servers take it, and whether Gmail or Outlook place it in the inbox are all outside these tests. In practice those limits arrive long before the application limits below.

## The machine and the method

- Apple M3 Max, 16 cores, 64 GB memory, macOS 26 (Darwin 25.5), local SSD.
- PHP 8.4.8 with opcache on, SQLite 3.53.4.
- The web side ran under `php -S` (PHP's built-in server, with a pool of worker processes), not php-fpm behind a web server. Expect a real deployment to land in the same range, not the same number.
- Load came from `curl_multi` in a separate process, keeping a fixed number of requests in flight ("concurrency").
- Each API case used a fresh database, 60 warm-up requests, then 2,000 timed requests.
- One caveat that matters: fsync (forcing data to disk) is cheap on a Mac. On a Linux server with a cloud disk it usually costs more, so the settings advice below matters more there, not less.

Rerun everything with `php bin/loadtest all` (about 15 minutes, needs about 4 GB of free disk). `--quick` runs small sizes in about a minute to check the tool itself. Single parts: `api`, `ingest`, `scale`, `webhooks`, `pragma`. Use `--json=file` to keep the raw numbers and `--port=` to move the test servers (default 8100). The test code lives in `tests/Load/` and is not part of the normal test run.

## Sending through the API

`POST /v1/send`, one recipient, 2,000 requests per case. Latency is end to end, in milliseconds.

| Case | Concurrency | Requests per second | p50 | p95 | p99 |
|---|---|---|---|---|---|
| Content scorer off | 1 | 48.4 | 20.6 | 22.1 | 22.9 |
| Content scorer off | 4 | 171.0 | 18.1 | 21.1 | 23.0 |
| Content scorer off | 16 | 476.4 | 26.9 | 52.9 | 118.4 |
| Scorer on, 884 phrases | 1 | 49.3 | 20.1 | 22.0 | 23.0 |
| Scorer on, 884 phrases | 4 | 157.0 | 19.7 | 22.7 | 24.9 |
| Scorer on, 884 phrases | 16 | 464.9 | 28.7 | 58.3 | 105.9 |
| Scorer off, 8 workers (the shipped pool size) | 16 | 444.4 | 38.3 | 46.3 | 53.6 |
| Scorer off, instant sendmail | 1 | 94.7 | 10.4 | 12.1 | 13.1 |
| Scorer off, instant sendmail | 16 | 617.0 | 15.0 | 70.1 | 154.4 |

Every request in every case returned 202. There were zero SQLite "busy" errors, zero PHP errors and zero connection errors.

What this says:

- A single sender gets about 50 sends per second, and about 450 to 480 with 16 in flight. At 8 workers the ceiling was about 444. Even half of that is roughly 1.5 million messages a day of application capacity, far above what a new sending IP may send.
- The content scorer is cheap. With an invented list of 884 phrases the difference was within run-to-run noise (49.3 against 48.4 at concurrency 1, 157 against 171 at concurrency 4).
- The biggest single cost is starting the sendmail process. Swapping in an instant one almost doubled throughput at concurrency 1 (94.7 against 48.4). Real Postfix submission (`sendmail -t` handing off to `postdrop`) will cost about the same kind of process start, so measure it on your server.
- Latency at concurrency 16 has a long tail (p99 118 ms against a 27 ms median) because all 16 requests queue behind one database writer.

Two experiments that did not give a clear answer. I made patched copies of the code to test `synchronous=NORMAL` and a version with the per-request log row removed. At concurrency 4 they matched the baseline (162 req/s against 171). At concurrency 16 both came out slower than baseline (330 and 295 against 476). That is not a plausible result for removing work, so I treat those two cells as unreliable and draw no conclusion from them. The database settings evidence below comes from a cleaner test.

## Log ingest

A synthetic Postfix log of 200,004 lines (31 MB; 46,951 messages; sent, deferred, bounced and expired outcomes, plus unrelated noise) was read by `bin/kipsend-logd --once` against matching message rows.

- Time: 3.2 seconds, about 62,000 lines per second.
- Peak memory: 40 MB.
- Database growth: 69 MB (about 1.5 KB per message, mostly the events and queue links).
- Outcome: 39,916 delivered, 4,690 bounced, 1,407 expired, 938 still deferred; 55,393 events; 4,690 suppressions created. Exit code 0.

So a mail server sending a million messages a day (about 4 million log lines) needs about a minute of follower work a day. Ingest is not a limit.

### Sending while the follower runs

This is the real contention test. The follower takes the database write lock for each batch, and API sends need the same lock. Sends ran at the same time as the ingest above.

| Concurrency | Follower | Requests per second | p50 | p95 | p99 | max | Busy errors |
|---|---|---|---|---|---|---|---|
| 1 | off | 32.9 | 29 ms | 38 ms | 43 ms | 55 ms | 0 |
| 1 | running | 9.4 | 90 ms | 246 ms | 490 ms | 490 ms | 0 |
| 4 | off | 71.3 | 42 ms | 57 ms | 65 ms | 93 ms | 0 |
| 4 | running | 20.1 | 100 ms | 661 ms | 1,078 ms | 1,078 ms | 0 |
| 16 | running | 51.5 | 106 ms | 1,205 ms | 2,628 ms | 3,140 ms | 0 |

(The "off" baselines are lower than the table above because they used a shorter run of 600 requests with a cold start.)

Nothing failed: no busy errors in the web server log or in the follower's output, and the follower exited 0. But sends slow down badly while a large backlog is being ingested: three to four times lower throughput, and a slowest request of 3.1 seconds at concurrency 16. SQLite's wait limit is 5 seconds, so that leaves a margin under two seconds. A one-off 200,000-line backlog is the worst case. In steady state the follower handles a few lines at a time and the effect is small. After a long outage of the follower, expect a few seconds of slow sends.

## The dashboard at scale

Database: 1,000,000 messages over 90 days, 950,000 events, 1,000,000 queue links, 200,000 suppressions, 100,000 webhook records, 872 MB on disk. Served over HTTP after login. Times are the median of 15 requests, in milliseconds.

| Page | p50 |
|---|---|
| Overview | 14.1 |
| Messages, newest page | 2.1 |
| Messages, offset 10,000 | 2.3 |
| Messages, last allowed page (10,000) | 7.8 |
| Messages, one status, or one recipient, or one domain | 1.5 to 2.3 |
| Messages, recipient prefix search | 1.5 |
| Messages, a rare status, first page | 3.2 |
| **Messages, a rare status, deep page** | **252** |
| Message detail | 1.9 |
| Suppressions, first page / page 8,000 | 2.0 / 7.5 |
| Suppressions, any search | 1.6 to 2.0 |
| **Settings** | **29.5** |
| API keys / Domains / Webhooks | 3.4 / 1.6 / 1.5 |
| **Suppressions CSV export (200,000 rows, 20 MB)** | **545** |

Every page ran exactly one query against the main database, which is the budget the framework sets.

Query plan flags (from `EXPLAIN QUERY PLAN`):

- **Settings, a bare full scan of `messages`.** The "messages used today" count is a full table scan on this plan, which is why settings costs 30 ms and grows with the table (28 ms even at 5,000 rows in an earlier trial, so part of that cost is elsewhere). The one page where I would act.
- **Overview, full walk of the suppressions index** (`idx_suppressions_expires`) for the active-suppression count, plus a correlated scan of `messages` per key. 14 ms, grows slowly.
- **Messages with a rare status on a deep page.** The planner walks `idx_messages_created` in order and filters, so a filter that matches few rows has to read many to fill a page. 252 ms with a status that covers 1 percent of rows. Common statuses are fast because a page fills quickly.
- **Recipient prefix search** adds a temporary sort. Cheap in practice (1.5 ms).
- Everything else uses an index with no scan and no sort.

The CSV export streams: under a 128 MB memory limit it finished in 0.6 seconds with a 54 MB peak, so it does not need more memory as the list grows.

## Cron jobs at that scale

| Job | Time | Notes |
|---|---|---|
| Hourly, all tasks | 1.2 s (with no memory limit) | suppression map rewrite 0.15 s, circuit breaker 1.0 s. **Dies at PHP's stock 128 MB limit, see below.** |
| Six-hourly | 0.1 s | Skipped its DNS work because no server IP was configured here. Real DNS lookups are not measured. |
| Daily, including retention | 5.2 to 7.0 s | Retention deleted 666,671 messages, 633,337 events, 66,667 webhook events and 66,667 deliveries (the oldest two thirds) in one transaction. |

Retention's three delete statements all use indexes. After the daily run the database file stayed at 1,398 MB and the write-ahead log was 524 MB: the app never runs VACUUM, so the file does not shrink. Space is reused, so it stops growing once you reach a steady state. Plan disk for the high-water mark, and run a checkpoint (`PRAGMA wal_checkpoint(TRUNCATE)`) or VACUUM yourself during a quiet moment if you want the space back.

Retention holds the write lock for its whole run (about 5 to 7 seconds at this size, when two thirds of the table goes at once). A daily run that deletes one day of rows is far shorter. A long first run after a long gap can reach the 5 second wait limit for any sender trying to write; run the first one at a quiet time.

## Webhooks

The shipped URL guard refuses loopback addresses and plain http, unless `kipsend.webhooks_allow_http` is set. The existing tests never call a real listener: they use a fake name resolver and a fake HTTP client. The load test does the same, but its client forwards the request through the stock HTTP client to a real local listener that answers 200.

| Case | Deliveries per second |
|---|---|
| Fake client, no HTTP at all (application cost only) | 13,096 |
| Real local listener, 1 webhook per event | 1,537 |
| Real local listener, 5 webhooks per event | 1,473 |
| Listener that takes 50 ms to answer | 18.7 |

Fan-out (turning an event into delivery rows) ran at 19,600 to 81,000 events per second and is never the limit. Delivery is sequential, so the rate is one divided by the receiver's response time. A slow receiver is the whole story: at 50 ms each, one dispatcher process moves about 19 deliveries per second, and a backlog of 100,000 would take about an hour and a half. Real receivers across the internet usually take 50 to 300 ms.

## Database settings: what the evidence says

Kipsend's database layer uses WAL mode and a 5 second busy timeout. The test `php bin/loadtest pragma` compares settings with child processes that each commit small transactions. All numbers are commits per second on this machine.

| Journal | Synchronous | Writers | Transaction | Commits per second | Failures |
|---|---|---|---|---|---|
| Rollback journal | FULL | 1 | single statement | 1,273 | 0 |
| WAL | FULL | 1 | single statement | 3,214 | 0 |
| WAL | NORMAL | 1 | single statement | 5,472 | 0 |
| WAL | FULL, busy timeout 0 | 4 | single statement | 984 | 1,844 of 2,000 |
| WAL | FULL, busy timeout 5 s | 4 | single statement | 1,808 | 0 |
| WAL | FULL | 4 | read, then write, plain BEGIN | 389 | 1,930 of 2,000 |
| WAL | FULL | 4 | read, then write, BEGIN IMMEDIATE | 2,417 | 0 |
| WAL | NORMAL | 4 | read, then write, plain BEGIN | 1,463 | 1,502 of 2,000 |
| WAL | NORMAL | 4 | read, then write, BEGIN IMMEDIATE | 7,480 | 0 |

Recommendations:

1. **Keep WAL.** It is 2.5 times faster for a single writer here, and readers (the dashboard) never block the writer.
2. **Keep the 5 second busy timeout.** Without it, 92 percent of concurrent writes failed.
3. **Start any transaction that reads and then writes with the write lock already taken.** With a plain BEGIN, most transactions fail immediately with "database is locked" even with the timeout set, because SQLite refuses to upgrade a read into a write once someone else wrote in between, and never waits. This is what `App\Support\Tx::beginWrite` does, and it is why the API runs without a single busy error above. The remaining places that open a transaction directly (`Mail/Retry`, `Ops/Retention`, `Webhooks/Dispatcher`, `Webhooks/Registry`, `Dns/Rotation`, `Dns/DkimKeys`, `Dns/CheckRunner`, `Dashboard/SuppressionList`) are worth checking for a read before the first write.
4. **`synchronous=NORMAL` is the one real tuning knob.** In the micro-test it adds 70 percent for one writer and about three times for four writers. In the end-to-end API test it made no measurable difference, because process start dominates. The cost is durability: after a power cut (not an application crash) the last few commits can be lost, though the database is never corrupted. For a sender that means a message could be delivered but have no record, and a retry could send it twice. The default (FULL) is the safe choice. Turn on NORMAL only if you measure a write bottleneck on your own disk. Fsync is far cheaper here than on most servers, so run `php bin/loadtest pragma` on yours.

## Bottlenecks found, and the exact change proposed

These are proposals. No existing file was changed.

1. **The hourly cron fails at 200,000 suppressions under PHP's stock 128 MB limit.** `SuppressMap::write()` loads every row into one array, then builds a second keyed array and a joined string. It died allocating 13 MB at the first `$this->db->all(...)` call and the whole hourly run stopped (exit 255), so the circuit breaker and throttle jobs after it never ran. With the limit off it needed 172 MB. The php-fpm pool sets 128 MB too, though cron uses the command-line PHP, whose limit depends on the distribution. Proposed change: read rows one at a time from a prepared statement and write lines straight to the temporary file, comparing to the old file by hash instead of holding both texts. The smallest stopgap is one line near the top of `bin/kipsend-cron`, `ini_set('memory_limit', '512M');`, as `bin/ingest-bounce` already does for its own job.
2. **Settings page scans the whole `messages` table** (30 ms at a million rows, linear in size). The query is the "used today" count in `Dashboard/SendingHealth.php`, `COUNT(*) FROM messages WHERE created_at >= ? AND status NOT IN (...)`. Proposed change: add `INDEXED BY idx_messages_created`, or a covering index on `(created_at, status)`. I did not test this change.
3. **Rare-status filter on deep pages** (252 ms) comes from walking the date index and filtering. Proposed change: an index on `(status, created_at)` if operators filter on rare statuses often. Not worth it otherwise.
4. **Large ingest backlogs make sends slow** (throughput down three to four times, worst request 3.1 s of the 5 s wait). If the follower can fall far behind, give each of its transactions a smaller batch so it releases the write lock more often.
5. **Retention in one transaction.** A first run after a long gap holds the write lock for several seconds. Proposed change: delete in chunks of 50,000 rows per transaction.

Lower priority, not shown to matter in these numbers: the framework writes one row to its request log for every request, including each send (an extra write on the hot path), and `public/index.php` builds the content scorer, and so compiles its phrase patterns, on each request. The scorer cost was not measurable in the API test above, so I would leave both alone unless your own measurements say otherwise.
