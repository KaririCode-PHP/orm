# Study 10: PostgreSQL competitor rerun

## Result at 1,750 offered operations/s

All tested paths passed their latency, valid-in-window and integrity criteria in all six arms per revision. The campaign accounted for 672,000 arrivals across 48 arms, 168,000 committed reservations and 33,600 deliberate rollbacks, with zero unexpected errors or drops. All arms independently reconciled stock and outbox. PostgreSQL 17.12, ext4, fsync and synchronous_commit on, PHP 8.4.28, OPcache CLI enabled, JIT disabled.

| Adapter | Baseline P50 / P95 / P99, ms | Candidate-block P50 / P95 / P99, ms | SLO arms, baseline / candidate |
|---|---:|---:|---:|
| KaririCode | 0.747 / 2.370 / 4.420 | 0.679 / 2.137 / 4.154 | 6/6 / 6/6 |
| Doctrine ORM 3.8.0 + DBAL 4.6.0 | 0.776 / 2.070 / 3.388 | 0.791 / 2.209 / 5.459 | 6/6 / 6/6 |
| Illuminate Database 13.48.0 | 0.840 / 2.276 / 4.809 | 0.834 / 2.256 / 5.201 | 6/6 / 6/6 |
| PDO control, no ORM | 0.502 / 1.586 / 2.079 | 0.521 / 1.628 / 4.511 | 6/6 / 6/6 |

KaririCode had the lowest ORM P99 median in the candidate blocks, and the lowest ORM P99 in three of six individual candidate blocks. Doctrine led the baseline-block P99 medians. KaririCode P99 improved in five of six matched pairs. The median paired effects were −9.7% P50, −8.9% P95 and −11.0% P99. Service P99 fell 10.5% by the paired estimator. Reservation-only P99 medians were 5.750 → 5.893 ms; this lane did not show a lower median. The unchanged Doctrine and PDO controls also moved materially between blocks, especially in queueing. Do not interpret the ordering as a universal win, the paired estimate as a guarantee, or this single offered rate as the capacity ceiling. The competitor exercise is PostgreSQL-only and does not measure the DTO or large polymorphic lanes separately.

The integrated tree is [8a9a401](https://github.com/KaririCode-PHP/orm/commit/8a9a40138d8dbd60131257d5846f47648d4407fd). See the [published aggregate summary](competitor-summary.json) and the [archive inventory](../Evidence-Inventory.tsv). Protocol, exact candidate tree, per-arm results and raw observations are in the separate evidence ZIP, not in this repository.
