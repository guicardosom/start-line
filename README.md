# Start Line: race registration platform

Registration and event management for races, similar to Race Roster. Its main job
is to stay correct during a rush: 5,000 runners competing for 500 spots, without
overselling.

It's a learning project for practising system design, so the reasons behind each
choice are written down.

## Status

The registration core works: accounts and sign-in, browsing events, holding and
releasing a spot, hold expiry by a background worker, and a load test.

Not built yet: payments, registrations, emails, the organizer API and the React
front end. There is no API for creating events yet, so a fresh install has none.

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
| `backend/src/<Module>/` | One folder per module: `Accounts`, `Events`, `Registration` |
| `backend/src/Shared/` | Code that belongs to no module |
| `backend/migrations/` | Every schema change |
| `docker/`, `loadtest/` | Containers and load tests |
