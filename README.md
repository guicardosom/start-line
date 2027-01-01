# Start Line: race registration platform

Registration and event management for races, similar to Race Roster. Its main job
is to stay correct during a rush: 5,000 runners competing for 500 spots, without
overselling.

It's a learning project for practising system design, so the reasons behind each
choice are written down.

## Status

The registration core works: accounts and sign-in, browsing events, holding and
releasing a spot, hold expiry by a background worker, and a load test. So do paying
for a spot, with a payment stand-in, and the confirmation email.

Not built yet: the organizer API and the React front end. There is no API for creating
events yet, so a fresh install has none.

## How overselling is prevented

Each distance has a `spots_taken` counter. A hold request creates the order and the
hold, then raises the counter, all in one transaction:

```mermaid
%%{init: {"flowchart": {"wrappingWidth": 360, "nodeSpacing": 60, "rankSpacing": 35}}}%%
flowchart TD
    A(["POST /holds"]) --> B["Begin transaction,<br/>insert order and hold"]
    B --> C["Add 1 to spots_taken,<br/>only if below capacity"]
    C -->|Added| D(["Commit<br/>201: held for 10 minutes"])
    C -->|Sold out| E(["Roll back<br/>409: sold_out"])
```

Updates to the same row take turns, and each one checks the condition against the
latest count, so two runners can't both take the last spot. A check constraint in
the database also keeps the counter between 0 and the capacity.

## Key decisions

| Decision | What it gives | What it costs |
| --- | --- | --- |
| One counter per distance ([D-6](docs/decisions.md)) | Simple, and capacity is one number | Runners take turns on one row, and the count can drift, so the worker checks it |
| Hold a spot for 10 minutes, then pay ([D-5](docs/decisions.md)) | Nobody is charged for a sold-out spot | Abandoned checkouts block spots, and holds need expiry logic |
| Modular monolith ([D-1](docs/decisions.md)) | One transaction can span modules | Modules can't be scaled or deployed separately |
| No cache until a measurement calls for one ([D-13](docs/decisions.md)) | Less to build and keep correct | Every page view reaches the database |

## Load test results

5,000 runners competing for 500 spots, measured on Dec 29, 2026:

| Runners arrive over | p95 event page | p95 hold | Failed requests | Spots held |
| --- | --- | --- | --- | --- |
| 60 s (the requirement), one run | about 5 ms | about 14 ms | 0% | 500 |
| 5 s (stress), three runs | 2.2 to 2.5 s | 2.7 to 2.9 s | 0% | 500 |

The target is a p95 within 1 s, so the 5 s rush misses it: the machine runs out of
CPU. Keeping database connections between requests
([D-18](docs/decisions.md)) brought holds in that rush down from about 7.6 s.
Everything ran on one computer that also ran the load generator, with runners
signed in beforehand. The 60 s run used 20 PHP workers and the 5 s runs 60. These
numbers compare versions of this project and don't show production capacity.
Details are in
[the results](loadtest/results/2026-12-29-persistent-connections.md).

## Stack

PHP 8.5, Symfony 7.4, PostgreSQL 18 (Doctrine DBAL and Migrations, no ORM), nginx
with PHP-FPM, PHPUnit, k6 and Docker Compose.

## Running it

You need Docker with Compose, and `make`. PHP, Composer and k6 run in containers.

```
make up       # build, install, start and migrate
make test     # run the tests
make down     # stop
```

The app runs at http://localhost:8080; `GET /health` checks that it is up.
Emails go to a local catcher, Mailpit, which shows them at http://localhost:8025 and
delivers none.
`make loadtest` runs the rush, described in
[loadtest/results/README.md](loadtest/results/README.md).

## Documentation

- [Requirements](docs/requirements.md): what the system must do.
- [Design](docs/design.md): architecture, data model, flows, API and risks.
- [Decisions](docs/decisions.md): what was chosen, the alternatives and the costs.
- [Load test results](loadtest/results/): what was measured, and on which computer.

## Layout

| Path | Contents |
| --- | --- |
| `backend/src/<Module>/` | One folder per module: `Accounts`, `Events`, `Registration`, `Payments`, `Notifications` |
| `backend/src/Shared/` | Code that belongs to no module |
| `backend/migrations/` | Every schema change |
| `docker/`, `loadtest/` | Containers and load tests |
