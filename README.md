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
