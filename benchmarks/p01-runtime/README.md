# Swoole release qualification

This evidence-only branch does not modify main or PR #16. The workflow checks out the exact baseline and candidate separately. It runs Swoole 6.3.2 and a disposable loopback PostgreSQL 16 service. Results are compared only within the same runner; numbers are not compared with the FrankenPHP and RoadRunner host. See [PROTOCOL.md](PROTOCOL.md) for the frozen workload and acceptance criteria.
