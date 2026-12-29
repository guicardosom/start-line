# Code comment standards

Comments explain what the code cannot: why it is this way, what would break if it changed, and what the caller needs to know.

The intended reader knows C#/.NET well but is less familiar with PHP and Symfony. Comments should help bridge that gap without explaining basic programming concepts.

## Headers on classes and methods

Add a header only when it tells the reader something the name and signature don't. Headers use PHP's standard PHPDoc format (`/** */`), so editors show them on hover.

- **Classes:** when the name doesn't explain the class's responsibility or its limits.
- **Methods:** when a caller can't tell from the signature about side effects, transaction rules, access, the possible outcomes or the errors.
- **Skip:** constructors that only receive dependencies, migration boilerplate, obvious getters and lookups, and test classes and methods whose names say what they check.

**Class:**
```php
/**
 * Purpose: HTTP endpoints for creating accounts, signing in and signing out.
 */
```

**Method:**
```php
/**
 * Purpose: Create a runner or organizer account.
 *
 * @param Request $request JSON body with email, password and role.
 *
 * @return JsonResponse 201 with id, email and role, or 409 email_taken.
 *
 * @throws UnprocessableEntityHttpException If a field is missing or invalid.
 */
```

- `Purpose:` Says what it does for the caller, in one or two sentences. Leave it out if it would only repeat the name, and give just the lines below that apply.
- `@param`: Only when it adds meaning (units, allowed values) or a type PHP can't express, such as `list<string>`.
- `@return`: Only when the cases or status codes aren't clear from the type, or the type needs more detail than PHP can express.
- `@throws`: Documents exceptions that are part of the method's meaningful contract.

### Extra lines, only when they apply

Leave out any that would say "none".

| Line | What to say | Example |
|---|---|---|
| `Access:` | Who may call it and what others receive. | `Signed-in runner, own orders only; others get 404.` |
| `Security:` | Security requirements or invariants that must remain true. | `Never trust the account ID supplied in the request body.` |
| `Changes:` | Data written and other externally observable side effects. | `Adds a hold and takes one spot.` |
| `Concurrency:` | Transaction, locking, idempotency and retry behavior. | `One transaction. A repeat returns the same hold.` |
| `Requires:` | What the caller must do first or what conditions must be met. | `Call inside an open transaction.` |
| `Implements:` | Requirement or decision IDs from `docs/`. | `SYS-2, D-6` |

A class header may also explain what the class deliberately does not do, or what responsibility it exclusively owns.

Example:
```php
/**
 * Purpose: The only code that changes spots_taken.
 */
```

## Inline comments

Write an inline comment when:

1. **A reason isn't visible.** Explain why a particular implementation or condition is necessary.
   ```php
   // Longer than this and the hasher throws.
   ```

2. **PHP or framework behavior would surprise a .NET developer.** Explain differences in language or framework behavior.
   ```php
   // The validator accepts an empty value, so that is checked separately.
   ```

3. **A line looks unnecessary but isn't.** Explain what would go wrong without it.
   ```php
   // PHP ignores destroy() for a session that isn't started, so start it first.
   ```

4. **Logic happens somewhere else.** Identify where it happens and why this code relies on it.
   ```php
   // json_login in security.yaml checks the password for JSON requests before this runs.
   ```

5. **Concurrency or security rules must be preserved.** Explain important invariants, ordering requirements, or conditions that prevent incorrect behavior.
   ```php
   // Keep the lock until the transaction commits to prevent another request from taking this spot.
   ```

6. **A requirement or architectural decision explains a rule.** Include its ID, such as `(SYS-2)` or `(D-6)`. Verify the ID in `docs/` before referencing it.

### Inline formatting

- Use `//` above the line or block being explained.
- Keep comments to 1–3 lines.
- Use `//` for multi-line explanations rather than block comments.
- Longer explanations belong in `docs/design.md`, with a short pointer in the code.
- Don't repeat information already covered by the method's PHPDoc.

## Don't write

- What the code already says (`// Hash the password`).
- Commented-out code.
- History or task notes (`// Added in Task 4`, `// Fixed after review`). Git records that.
- A `TODO` without a corresponding requirement, decision, tracked issue, or documented risk.
- Header lines that only repeat the method or class name or type.
- Comments that describe every individual step of straightforward code.
- Comments that duplicate documentation elsewhere without adding useful context.

## Style

- Plain English, full sentences.
- Start sentences with an uppercase letter and end them with a period.
- Use one space after `//`.
- Place inline comments immediately above the code they explain.
- Use consistent terminology throughout the application.
- Say exactly what is true. Don't claim a language or framework can't do something when we chose not to use it.
- Avoid unnecessary abbreviations and unexplained technical terms.

## Keeping them true

A wrong comment is a bug.

- When code changes, update or delete its comments in the same commit.
- Comments must describe current behavior, not intended or previous behavior.
- Verify requirement and decision IDs before adding them.
- Code reviews must check that comments are accurate, necessary, and consistent with the implementation.