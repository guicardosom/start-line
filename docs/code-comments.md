# Code Comment Standards

These standards apply across the PHP/Symfony backend and React/TypeScript frontend.

The goal of comments is to explain information that cannot be easily understood from reading the code itself: why a decision was made, what assumptions exist, what could break if something changes, and what side effects or constraints must be respected.

## 1. General Principles

1. **Explain why, not what.** Explain reasoning, constraints, assumptions, and non-obvious behavior rather than translating code into English.
2. **Prefer self-documenting code.** Use descriptive names, appropriate types, and clear responsibilities instead of relying on comments.
3. **Document non-obvious behavior.** Explain unexpected implementation decisions, workarounds, business rules, and framework-specific behavior.
4. **Document important constraints.** Make security requirements, side effects, concurrency assumptions, and dependencies clear.
5. **Keep comments concise.** Include only the information necessary to understand the code.
6. **Keep comments accurate.** Update comments whenever the associated implementation changes.
7. **Avoid unnecessary documentation.** Do not add comments simply to increase documentation coverage.

The intended audience is comfortable with general software development and C#/.NET, but may be less familiar with PHP, Symfony, React, or the specific implementation. Use the same terms as `docs/`.

## 2. PHP and Symfony Documentation

Use PHPDoc (`/** */`) for structured documentation.

### 2.1 Classes

Add a PHPDoc block to a class when its responsibility, purpose, or architectural role is not immediately clear.

Document, where relevant:

- The class's primary responsibility, including anything it exclusively owns.
- Its role in the application or architecture.
- Important behavioral constraints or assumptions, and what it deliberately does not do.

```php
/**
 * The only application code that changes distances.spots_taken (NFR-1, D-6).
 */
final class SpotCounter
{
}
```

Avoid redundant documentation that simply repeats the class name:

```php
/**
 * Account repository.
 */
final class AccountRepository
{
}
```

### 2.2 Methods

Add PHPDoc when the method requires additional explanation beyond its name and signature. Skip constructors that only receive dependencies, migration boilerplate, obvious lookups, and tests whose names say what they check.

Write it as ordinary prose: a one-sentence summary, a blank line, then whatever else the caller needs. Cover, where relevant:

- What the method accomplishes, when that is not self-evident.
- Parameter meaning, accepted values and assumptions.
- What the result means, especially when the type doesn't say.
- Exceptions callers should expect.
- Database writes and other externally observable side effects.
- Preconditions, ordering requirements and limits.

Give requirement or decision IDs from `docs/` in brackets, such as `(RUN-9, D-16)`.

Start a paragraph with `Concurrency:` or `Security:` when it states a rule that must not be broken. Breaking these usually fails silently. Use no other labels.

```php
/**
 * Gives up the account's own active hold and returns its spot at once (RUN-9, D-16).
 *
 * An overdue hold is expired instead.
 *
 * Concurrency: Call outside a transaction. Only one of several releases, or an expiry,
 * can win.
 *
 * @see \App\Tests\Registration\HoldConcurrencyTest::testParallelReleasesReturnTheSpotOnce()
 */
public function release(int $accountId, int $holdId): ReleaseOutcome
{
}
```

A concurrency claim links, with `@see`, to the test that proves it. Where a constraint or index enforces the rule, name it.

Do not document information already expressed clearly by native types:

```php
// Avoid redundant PHPDoc.
/**
 * Finds an account by email.
 *
 * @param string $email The email.
 * @return AccountUser|null The account.
 */
public function findByEmail(string $email): ?AccountUser
{
}
```

Native PHP types should be preferred wherever possible. PHPDoc should supplement native types, not replace them.

### 2.3 PHPDoc Tags

Use standard PHPDoc tags rather than inventing custom tags.

| Tag | When to use |
| --- | --- |
| `@param` | Additional parameter information or more precise type information. |
| `@return` | Additional information about the returned value. |
| `@throws` | Relevant exceptions callers need to understand. |
| `@var` | Property or variable type information not adequately expressed in native PHP. |
| `@see` | A reference to related implementation, or the test that proves a claim. |
| `@deprecated` | Identifies functionality that should no longer be used and indicates its replacement where possible. |
| `@inheritDoc` | Inherits documentation from a parent or interface where appropriate. |
| `@implements` | The type a generic interface is implemented for. |

Use PHPDoc for generics, array shapes, and complex types that PHP cannot express natively:

```php
/**
 * @return array<int, int> Distance ID => spots taken.
 */
public function allTaken(): array
{
}
```

### 2.4 Properties and Constants

Document properties and constants when their purpose, meaning, or constraints are not obvious.

Pay particular attention to:

- Configuration values.
- Business-related constants.
- Non-obvious defaults.
- Values with specific units or interpretations.
- Properties with lifecycle or mutation restrictions.

```php
// NFR-16 refuses more than 25 sign-ins at once from one address, so this stays below that.
private const AT_A_TIME = 20;
```

A `//` comment is enough for a property or constant.

Avoid comments that simply repeat the property or constant name.

### 2.5 PHP and Symfony-Specific Behavior

Document language or framework behavior when it would surprise a .NET developer, or introduces non-obvious execution or lifecycle considerations.

Examples include:

- Event subscribers, listeners and their priorities.
- Long-running processes, such as the worker, compared with one request under PHP-FPM.
- Dependency injection and service configuration.
- Doctrine DBAL behavior, such as `false` for a missing row, and transactions. There is no ORM (D-14).
- Security configuration and authorization rules.
- Request, response and session handling.

```php
// PHP ignores destroy() for a session that isn't started, so start it first.
$session->start();
```

Do not document framework behavior that is already obvious from standard Symfony conventions.

## 3. React and TypeScript Documentation

The frontend is not built yet, so the examples in this section are illustrations. Check them against the real code when it starts.

Use JSDoc-style comments (`/** */`) when structured documentation is useful.

The same principles apply to the frontend: document behavior and contracts, not straightforward implementation details.

### 3.1 Components

Document components when they have non-obvious responsibilities, usage requirements, or behavioral constraints.

Document, where relevant:

- The component's purpose.
- Important rendering behavior.
- Usage restrictions.
- Important dependencies or assumptions.

```tsx
/**
 * Counts down the time left on a runner's hold.
 *
 * The server decides when a hold expires (SYS-3); reaching zero here only changes what
 * is shown.
 */
function HoldCountdown({ expiresAt }: HoldCountdownProps) {
}
```

Avoid documenting simple components whose purpose is obvious from their names and props.

### 3.2 Props and Interfaces

Use descriptive names and TypeScript types as the primary source of documentation.

Add JSDoc to individual properties when their meaning, accepted values, or constraints are not obvious.

```tsx
interface HoldCountdownProps {
    /** When the hold ends: ISO 8601, in UTC. */
    expiresAt: string;

    /** Price locked when the hold began, in cents. */
    priceCents: number;
}
```

Do not repeat type information in comments.

### 3.3 Hooks and Functions

Document custom hooks and functions when their behavior or usage requires additional explanation.

Pay particular attention to:

- Side effects.
- State management assumptions.
- Data fetching and caching.
- Dependencies and lifecycle behavior.
- Error handling.
- Return values that are not self-explanatory.

```tsx
/**
 * Loads an event and the spots left in each distance.
 *
 * Cancels the outdated request when the event changes.
 */
function useEvent(eventId: number) {
}
```

Avoid comments that simply explain standard React functionality such as `useState`, `useEffect`, `useMemo`, or `useCallback`.

### 3.4 React-Specific Behavior

Add comments when React behavior is not immediately obvious.

Examples include:

- Why an effect has particular dependencies.
- Why a value is memoized.
- Why a component intentionally avoids re-rendering.
- Why state is derived or synchronized in a particular way.
- Why a callback must remain stable.
- Why a cleanup function is necessary.

```tsx
// Forget the chosen distance when the event changes, or a runner could try to hold a
// distance from the previous event.
useEffect(() => {
    setDistanceId(null);
}, [eventId]);
```

Do not comment on standard React behavior that is already clear from the code.

## 4. Inline Comments

Use regular comments (`//`) for explanations within an implementation.

Inline comments should explain something that cannot reasonably be understood from the surrounding code.

### 4.1 When to Use Inline Comments

Use inline comments to explain:

- Non-obvious business logic or business rules.
- Unexpected implementation decisions.
- Workarounds for framework or third-party limitations.
- Security-sensitive behavior.
- Concurrency, ordering, or transaction requirements.
- Performance considerations that justify an unusual implementation.
- Code that might otherwise appear unnecessary or safe to remove, especially code a future developer might simplify away.
- Important assumptions that are not represented in types or method signatures.
- Logic that happens somewhere else and that this code relies on.
- A requirement or decision that explains a rule. Give its ID.

```php
// Its own transaction, finished before the next one starts. In one transaction
// we could lock two distance rows (release one, take another) and deadlock.
$this->expirer->expireOverdueForAccount($accountId);
```

```php
// ON CONFLICT instead of catching the unique violation: PostgreSQL writes
// every error to its own log, and that error quotes the email.
```

### 4.2 Comment Placement and Formatting

- Place comments immediately above the relevant code.
- Use one to three lines whenever possible. Longer explanations belong in `docs/design.md`, with a short pointer in the code.
- Use full sentences with proper capitalization and punctuation.
- Separate comments from unrelated code.
- For complex logic, explain the reasoning before the relevant block.

Preferred:

```php
// A repeat of a successful request gets the same hold while it lasts, even after
// registration closes (SYS-5).
if (null !== $existing && $existing->distanceId === $distanceId) {
    return new HoldResult(HoldOutcome::Existing, $existing);
}
```

Avoid:

```php
if (null !== $existing && $existing->distanceId === $distanceId) {
    // Return the existing hold.
    return new HoldResult(HoldOutcome::Existing, $existing);
}
```

The second comment adds no useful information.

### 4.3 Other File Types

The same principles apply to SQL, YAML, shell, Docker and nginx files, using their comment syntax.

## 5. Security, Concurrency, and Side Effects

These areas deserve special attention because incorrect modifications can introduce difficult-to-detect bugs.

### 5.1 Security

Document security-related decisions and restrictions when they are not self-evident.

Examples include:

- Authorization requirements.
- Data ownership restrictions.
- Input validation and sanitization.
- Trust boundaries.
- Sensitive data handling.
- CORS and authentication considerations.
- Protection against injection and unauthorized access.

```php
// The account always comes from the session, never from the request body.
```

### 5.2 Concurrency and Asynchronous Processing

Document important assumptions about concurrent execution and asynchronous operations.

Examples include:

- Idempotency requirements.
- Retry behavior.
- Race conditions.
- Transaction boundaries.
- Locking requirements.
- Order of locks and writes.
- Repeated requests and repeated worker rounds.

```php
// Last, so the busy distance row is locked as briefly as possible.
$this->spots->releaseSpot($hold['distance_id']);
```

### 5.3 Side Effects

Document side effects when they are not obvious from the method's purpose or contract.

Examples include:

- Database writes.
- External API requests.
- Event dispatching.
- File creation or deletion.
- Cache invalidation.

A method that expires an old hold before creating a new one should make that behavior clear in its PHPDoc.

**General rule:** If changing or removing a line could introduce a security vulnerability, data inconsistency, duplicate processing, or unexpected external behavior, consider documenting the reason.

## 6. TODOs, FIXMEs, and Technical Debt

Use standardized markers to identify incomplete work or known problems.

| Marker | Purpose |
| --- | --- |
| `TODO` | Planned improvement or unfinished implementation. |
| `FIXME` | Known defect or incorrect behavior that needs fixing. |
| `HACK` | Temporary workaround or implementation that violates normal design expectations. |
| `NOTE` | Important information that deserves attention but is not necessarily an issue. |

### 6.1 Formatting

```php
// TODO: Count confirmed registrations as well as active holds (NFR-1).
```

For issues requiring additional context:

```php
// FIXME: An unknown email is answered faster than a wrong password, which shows whether
// an account exists. See "Risks" in docs/design.md.
```

### 6.2 Rules

1. Explain what needs to be done, not simply that something needs improvement.
2. Include a reason or context when it is not obvious.
3. Reference a requirement, decision, GitHub issue or documented risk.
4. Do not create TODOs for vague future improvements.
5. Remove or update markers when the associated work is completed.
6. Never use TODOs as a substitute for implementing required functionality.

Example referring to a documented risk:

```php
// TODO: Rate limit signup before any public demo. See "Risks" in docs/design.md.
```

## 7. Comments That Should Be Avoided

The following practices should be avoided.

### 7.1 Obvious Comments

Do not explain what the code already communicates.

```php
// Get the account.
$user = $this->accounts->findById($id);
```

### 7.2 Redundant Documentation

Do not repeat method signatures, variable names, or types without adding useful context.

```tsx
/** Sets the loading state to true. */
setIsLoading(true);
```

### 7.3 Commented-Out Code

Do not leave old or unused code commented out.

```php
// $hold = $this->activeHold($accountId);
// $this->expirer->expire($hold->holdId);
```

Use Git history to retrieve previous implementations.

### 7.4 Historical Explanations

Do not document who introduced something, when it was introduced, or what a previous implementation looked like.

Avoid:

```php
// Changed this implementation in December 2026.
```

Use commit history and pull requests for that information.

### 7.5 Unnecessary Section Headers

Avoid comments that divide a method into obvious sections.

```php
// Validate input.

// Process data.

// Return response.
```

Prefer smaller methods with clear responsibilities.

### 7.6 Unsupported Claims

Never write comments that describe intended behavior when the implementation does not actually guarantee it.

For example, do not claim that a request is secure, atomic, or thread-safe unless the implementation supports that claim.

## 8. Maintenance and Code Review

Comments are part of the codebase and must be maintained accordingly.

- Update comments in the same commit as the associated implementation changes.
- Remove comments that are no longer relevant.
- Review comments during pull requests just like code.
- Check that every requirement ID, decision ID, constraint name and test you cite exists. `CommentReferenceTest` fails in `make test` when one in `backend/` doesn't.
- Prefer correcting unclear code over adding more comments.
- Do not introduce comments solely to satisfy a coverage requirement.
- Ensure comments accurately describe actual behavior, not intended behavior.

**Pull request review question:**

> Does this comment provide information that a developer would otherwise have difficulty understanding from the code?

If the answer is no, the comment probably is not necessary.

## 9. Formatting Conventions

Apply these formatting rules consistently across the backend and frontend.

| Convention | Standard |
| --- | --- |
| PHP documentation | PHPDoc (`/** */`) |
| TypeScript documentation | JSDoc (`/** */`) |
| Inline comments | `//` |
| Language | Plain, professional English |
| Writing style | Full sentences |
| Capitalization | Sentence case |
| Punctuation | Period at the end of sentences |
| Placement | Immediately above the relevant code |
| Length | Concise; avoid unnecessary explanations |
| Custom tags | Avoid; use standard PHPDoc/JSDoc tags |
| Labels | Only `Concurrency:` and `Security:` |

Additional rules:

- Use one blank line between descriptive text and PHPDoc tags.
- Keep documentation blocks readable and consistently formatted.
- Do not put comments between a PHPDoc block and the declaration it documents.
- Avoid excessive multi-line comments when a short explanation is sufficient.
- Use the same terminology as the application domain.

## 10. Engineering References

Use these references for language-specific documentation syntax and conventions:

- [Symfony Coding Standards](https://symfony.com/doc/current/contributing/code/standards.html) — Symfony and PHP coding conventions, including documentation practices.
- [phpDocumentor](https://docs.phpdoc.org/) — PHPDoc syntax, documentation structure, and tags.
- [PHP-FIG PSR-5](https://github.com/php-fig/fig-standards/blob/master/proposed/phpdoc.md) — Proposed PHPDoc specification. This is a proposal, not a ratified PSR.
- [PHP-CS-Fixer](https://cs.symfony.com/) — Automated PHP formatting and PHPDoc-related rules.

---

## Final Principle

**A good comment explains something the code cannot.**

Prefer clear code first. Add comments when they preserve important reasoning, expose hidden constraints, or help another developer safely understand and modify the implementation.
