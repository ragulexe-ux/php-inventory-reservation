# Inventory reservation and transactional outbox

**PHP 8.1+ · MariaDB/InnoDB · PDO · zero framework dependencies**

[![Inventory integrity](https://github.com/ragulexe-ux/php-inventory-reservation/actions/workflows/checks.yml/badge.svg)](https://github.com/ragulexe-ux/php-inventory-reservation/actions/workflows/checks.yml)

**Verified:** 17 SQLite checks, 11 MariaDB checks and an [independent successful CI run](https://github.com/ragulexe-ux/php-inventory-reservation/actions/runs/51465426191).

A small fictional-stock example prepared with AI assistance as a technical discussion
sample for Ragulan Jeganathan. No code, credentials or records from any business
system were reused.

## What this solves

Marketplace requests may arrive twice, and two orders can compete for the last
item. A retry must not decrement stock again; a failed reservation must not emit
an event. The service makes these rules explicit:

| Case | Expected behaviour |
| --- | --- |
| Same request key and payload | Return the original reservation |
| Same key, different quantity or SKU | Reject as a conflict |
| Two different requests for insufficient stock | At most one wins |
| Database error after stock update | Roll back the claim, stock and event |

```mermaid
flowchart LR
  A[Validate request] --> B[Claim unique request key]
  B --> C[Conditional stock update]
  C --> D[Record outbox event]
  D --> E[Commit once]
  B -->|Duplicate| F[Read committed request]
  C -->|Insufficient| G[Rollback]
  D -->|Write error| G
```

## Engineering choices

- Let the database enforce idempotency rather than an unsafe read-before-write check.
- Use a conditional UPDATE instead of selecting stock before decrementing.
- Write an outbox record inside the same transaction, without making a network call
  while inventory rows are locked.
- Parameterise every SQL statement and validate the input early.
- A constraint error is treated as a replay only if a committed record exists for
  the exact key; unrelated database failures are propagated.

## Senior engineering blueprint

The existing workflow chart above covers the request path. This logical data model
shows how the application and database enforce its invariants:

```mermaid
erDiagram
    INVENTORY ||..o{ RESERVATIONS : "SKU (logical)"
    RESERVATIONS ||--o| INVENTORY_OUTBOX : "request key FK"
    INVENTORY {
        string sku PK
        integer available
    }
    RESERVATIONS {
        string request_key PK
        string sku
        integer quantity
    }
    INVENTORY_OUTBOX {
        string request_key PK, FK
        string event_type
        string sku
        integer quantity
    }
```

The SKU association is a logical relationship, not a schema-level foreign key.
The conditional update rejects an unknown or short-stock SKU and the transaction
rolls back the attempted claim. The event's foreign key and primary key prevent
orphaned events and more than one event per reservation; the service transaction
ensures that a successful reservation and its outbox record commit together.

Use [PHP domain service](src/ReservationService.php),
[MariaDB schema](schema/mariadb.sql) and [SQLite schema](schema/sqlite.sql)
to inspect the as-built implementation.

### Risk-based acceptance and evidence

| ID | Acceptance criterion | Verification evidence |
| --- | --- | --- |
| INV-01 | A valid reservation decrements stock once and emits one event | SQLite success and event-count assertions |
| INV-02 | Same request returns original result without another decrement | SQLite replay and two-worker MariaDB replay |
| INV-03 | Same key with changed SKU/quantity must fail | SQLite changed-SKU/quantity checks and MariaDB conflicting parallel keys |
| INV-04 | Competing orders cannot oversell | Real MariaDB independent PHP workers: one reserves seven units, the other loses, three remain |
| INV-05 | Missing SKU, bad input or insufficient stock is rejected | SQLite validation, insufficient-stock and unknown-SKU cases |
| INV-06 | Failure after mutation must reverse claim, stock and event | SQLite event-failure trigger and real MariaDB forced outbox failure |
| INV-07 | Unrelated data or constraint errors must not be treated as successful replays | SQLite unrelated-SKU and unexpected-write-failure checks |
| INV-08 | Tests must not modify a nonempty or production database | MariaDB test requires explicit fixture opt-in, matching database/version and empty schema |

Read the tests directly: [17 SQLite checks](tests/run.php) and
[11 MariaDB checks](tests/integration.php). The
[verified application baseline run](https://github.com/ragulexe-ux/php-inventory-reservation/actions/runs/51465641303)
and [latest CI runs](https://github.com/ragulexe-ux/php-inventory-reservation/actions)
are the evidence, not a claim of production certification.

### Delivery methodology and design judgement

1. **Analyse:** express the business invariant (no overselling, no duplicate
   decrement, no event without a committed reservation) as acceptance criteria.
2. **Design:** claim the unique key inside the transaction, make stock decrement
   a conditional SQL update, and include the outbox in the same transaction.
   This avoids unsafe read-before-write and external network calls under locks.
   An asynchronous delivery worker is intentionally not implemented.
3. **Verify:** run fast isolated SQLite checks, then deliberately reproduce
   contention and injected write failure against actual MariaDB/InnoDB.
   Do not equate a successful in-memory test with production-engine behavior.
4. **Review:** inspect parameterized SQL, validation, transaction boundaries,
   rollback branches, code readability and exact-commit CI. In a team, attach
   the requirement, changed components, tests, known limitations and rollback
   plan to the pull request; require independent review for material risks.
   This sample does not claim a real PR approval or customer acceptance.

### Future deployment, rollback and operations

For a production integration, agree the idempotency-key scope/retention,
authorization, inventory reconciliation and dispatcher reliability first.
Use versioned artifacts and reviewed migrations on an isolated staging database;
validate concurrent requests, recovery paths, monitoring and rollback criteria.
Keep a recoverable database backup and rehearse restore before release.
A code rollback is not equivalent to rolling back already committed reservations.

Monitor reservation success/conflicts, out-of-stock frequency, transaction
errors/deadlocks, outbox delivery lag and inventory-to-reservation reconciliation.
Use bounded retries, redact credentials and avoid logging customer data.
These are proposed operating controls, **not implemented production services**.

## Run locally

Requires PHP with PDO SQLite. No external packages.

```sh
php -l src/ReservationService.php
php tests/run.php
```

The SQLite suite uses an in-memory fixture and has 17 assertions. For MariaDB,
the GitHub Actions workflow provisions a fresh disposable local database. Its
integration script refuses a nonempty database or non-MariaDB database and
starts two independent PHP processes at a shared barrier. It checks competing
requests, simultaneous replays, conflicts and an injected event-write failure.
The dummy CI credentials are fixture-only.

## Design boundaries

This isn't a production inventory service. Its API is a small PHP class, with
no public endpoint or real marketplace credentials. A production integration
needs authenticated callers, authorization, durable outbox dispatch and retry,
observability, request-key retention, per-tenant key scope, cancellation,
inventory reconciliation and deadlock handling with bounded retries. The sample
does not claim that SQLite testing certifies MariaDB behaviour; actual CI run
results are the evidence for MariaDB.
