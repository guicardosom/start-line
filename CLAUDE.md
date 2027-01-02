# Race registration platform

Registration and event management for races, similar to Race Roster.
A learning project: the goal is to practise system design for a technical
interview, so understanding the code matters as much as finishing it.

## Read before changing things

- `docs/requirements.md`: what the system must do, with requirement IDs.
- `docs/design.md`: architecture, data model and flows.
- `docs/decisions.md`: decisions and their reasons (D-1, D-2, ...).
- `docs/superpowers/plans/`: build plans.

## Stack

PHP 8.5, Symfony 7.4 LTS, Doctrine DBAL and Migrations (no ORM),
PostgreSQL 18, nginx with PHP-FPM, PHPUnit, k6, Docker Compose.
React with TypeScript comes later.

## Commands

Created by Task 1 of plan 1: `make up`, `make down`, `make test`, `make migrate`.
`make loadtest` runs the load test, `make crashtest` kills the app during one, and
`make abandontest` checks that abandoned spots can be taken again
(see `loadtest/results/README.md`).
The app runs at http://localhost:8080.
PHP, Composer and k6 run in containers. Don't install them on my machine.

## Layout

- `backend/src/<Module>/` and `backend/tests/<Module>/`: one folder per module.
- `backend/src/Shared/`: code that belongs to no module.
- `backend/migrations/`: every schema change is a migration.
- `stand-ins/`: small local programs that play outside services, such as the payment provider.
- `docker/` and `loadtest/`: containers and load tests.

## Rules

- Everything runs locally and costs nothing. No paid services.
- One modular monolith. A module (`App\Accounts`, `App\Events`,
  `App\Registration`, `App\Payments`, `App\Notifications`) queries only its
  own tables and uses other modules through their public classes.
- `spots_taken` never exceeds `capacity`. Only `SpotCounter` changes it.
- No external calls inside a database transaction.
- Web requests reuse their database connection (D-18): never leave a `SET`
  setting, advisory lock or temporary table on it.
- SQL uses bound parameters only.
- Never log emails, names or passwords.
- Database tests commit for real and truncate tables between tests.
- Prices are integer cents. Times are `timestamptz`, in UTC.
- Error responses are JSON: `{"error": "<code>"}`.
- A hold lasts 10 minutes, and an account has at most one active hold. A hold
  with a pending payment is kept until the payment is settled, 2 minutes at most
  (D-25).
- Enforce rules that must never break in the database (constraints, indexes),
  not only in PHP.
- Passwords are hashed. No secrets in git.
- Follow docs/code-comments.md for all code comments.

## SQL naming and layout

| Element | Convention | Example |
|---|---|---|
| Tables | plural, `snake_case` | `users`, `orders` |
| Columns | singular, `snake_case` | `first_name`, `created_at` |
| Primary key columns | `id` | `id` |
| Foreign key columns | `{referenced_table_singular}_id` | `user_id` |
| Indexes | `idx_{table}_{columns}` | `idx_users_email` |
| Unique constraints | `uq_{table}_{columns}` | `uq_users_email` |
| Foreign key constraints | `fk_{table}_{column}` | `fk_orders_user_id` |
| Check constraints | `ck_{table}_{description}` | `ck_users_age_positive` |
| Primary key constraints | `pk_{table}` | `pk_users` |
| Sequences | `{table}_{column}_seq` | `users_id_seq` |
| Enums | singular, `snake_case` | `order_status` |
| Views | descriptive, `snake_case` | `active_users` |

- Keywords uppercase. Constraints and indexes are always named.
- Query parameters are named (`:id`), not positional (`?`).
- Multi-line queries look like this:

  ```sql
  SELECT
      o.id,
      o.created_at,
      u.email
  FROM orders AS o
  INNER JOIN users AS u
      ON u.id = o.user_id
  WHERE o.status = 'completed';
  ```

  `SELECT` stands alone with one column per line. Clauses start at the left
  margin. `ON`, `AND` and `OR` are indented 4 spaces. Write `INNER JOIN` and
  `AS` out, and end with a semicolon.

- `sessions` and `cache_items` keep the table and column names Symfony expects.
- Exception: `events.organizer_id` references `accounts` but is named for the
  account's role.
- A query with only one clause, such as `SELECT current_database()`, stays on
  one line.

## Done means

- A test was written first, failed, and now passes.
- `make test` passes, and you showed me the output.
- If behaviour or design changed, the matching file in `docs/` is updated.

## Git

- Never commit to `main`. Work on a branch, in small commits.
- Ask before pushing, merging or rewriting history.

## Working with me

- I come from C#/.NET and I'm newer to PHP and Symfony. Explain PHP or
  Symfony behaviour that would surprise a .NET developer.
- Ask before changing a decision in `docs/decisions.md`. Once I agree,
  record it there.
- Prefer the simplest thing that meets the requirement. Don't add caching,
  queues or new services without a measurement that justifies it.
- I work inside WSL (Ubuntu), with the project under ~/.
