# Verification record

24 December 2026 – isolated local fixture

| Check | Result |
| --- | --- |
| PHP 8.3.17 lint (service and both test runners) | 3/3 passed |
| PHP/SQLite in-memory functional checks | 17/17 passed |
| MariaDB 10.11.18 integration checks | 11/11 passed |
| MariaDB concurrent same-key requests | 1 decrement, 1 reservation, 1 event |
| Competing requests against scarce stock | 1 success, 1 out-of-stock |
| Conflicting request payloads | Rejected |
| Simulated outbox insertion failure | Transaction rolled back |
| Temporary MariaDB server shutdown | Confirmed; loopback port closed |

The original service and schema files were tested. The MariaDB test harness was
adapted only to use a dedicated local port (43316 instead of the CI port 3306);
the port was restored afterwards. The tests ran through the PHP CLI with two
independent processes. All stock and reservation data was fictional. No existing
website or database was used. This evidence covers the sample, not a production
deployment or a claim of exhaustive concurrency verification.

The provided GitHub Actions workflow is ready to run; a GitHub Actions result
has not yet been obtained.
