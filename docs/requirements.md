# Race registration platform: software requirements specification

Dec 27, 2026 · @Gui

## Purpose and scope

Version 1 lets organizers sell limited race spots online, and stays correct when thousands of runners try to register at once. It must never oversell a race, charge a runner twice, or keep money without giving a spot.

The project has a second purpose: practising system design. Every target below is therefore something a test can prove or disprove.

**In scope:** event setup, registration with a timed hold, simulated payment, confirmation email, participant management, cancellations and refunds.

**Out of scope:** real payments, race results and timing, and the items under Deferred features.

## Users and key terms

There are two kinds of user. An **organizer** creates events and manages the people in them. A **runner** finds an event, then registers and pays for themselves or someone else.

| Term | Meaning |
| --- | --- |
| Event | A race day run by one organizer, with one or more distances |
| Distance | One race within an event, such as 10 km, with its own price and capacity |
| Participant | The person who will run: the runner who holds the account, or someone they register, such as a child |
| Capacity | The most spots a distance can have taken at any moment |
| Hold | A spot reserved for one runner for 10 minutes while they check out |
| Order | The record of what a runner is buying and its payment |
| Registration | A participant’s place in a distance: pending while its payment is being settled, then confirmed, and cancelled if the organizer cancels it |
| Spots left | Capacity minus active holds minus confirmed registrations |
| Rush | The first minutes after registration opens, when demand far exceeds capacity |

## Registration flow

A spot is taken when checkout starts, not when payment succeeds. A runner who pays within 10 minutes is sure to get in. A runner who changes their mind can release the hold, and the spot returns at once (RUN-9).

*Diagram: Every successful payment ends in a confirmed spot or a refund (registration states · from hold to confirmed, cancelled, expired, released or refunded)*

Held · 10-minute timer\
Confirmed · spot taken, email sent\
Cancelled · full refund\
Expired · spot released\
Released · spot returned\
Spot left?\
Refunded · no registration\
payment fails, try again\
payment succeeds\
organizer cancels\
time runs out\
runner releases\
paid too late\
yes\
no

The hardest case is a payment that succeeds just after the hold expires, when someone else may already have the spot. SYS-4 covers it.

## Functional requirements

Version 1 is complete when every Must works. A Should can slip without blocking it.

### Organizer

| ID | Requirement | Priority |
| --- | --- | --- |
| ORG-1 | Create and edit an event with a name, date, location, time zone and description | Must |
| ORG-2 | Add distances, each with a price and a capacity. Capacity can’t be lowered below the spots already held or confirmed | Must |
| ORG-3 | Set when registration opens and closes, in the event’s time zone | Must |
| ORG-4 | Keep an event as a draft until it is published; runners see only published events | Must |
| ORG-5 | View and search the participants of their own events | Must |
| ORG-6 | Cancel a registration, which always refunds it in full and returns the spot | Must |
| ORG-7 | Export participants to CSV | Should |

### Runner

| ID | Requirement | Priority |
| --- | --- | --- |
| RUN-1 | Browse published events and see each distance’s price and whether spots are left | Must |
| RUN-2 | Hold a spot while registration is open, and see the time remaining | Must |
| RUN-3 | See a clear “sold out” message when no spot is left, not an error | Must |
| RUN-4 | Register themselves or someone else: enter the participant’s name, date of birth and emergency contact, and accept the event’s waiver | Must |
| RUN-5 | Pay the price shown when the hold began, and retry a failed payment within the hold’s 10 minutes | Must |
| RUN-6 | Receive a confirmation email | Must |
| RUN-7 | View every registration they made and its status | Must |
| RUN-8 | Refresh or reopen checkout during a hold and continue where they left off | Should |
| RUN-9 | Release their own active hold; its spot is returned at once | Must |

### System rules

| ID | Requirement | Priority |
| --- | --- | --- |
| SYS-1 | Users create an account and sign in as an organizer or a runner | Must |
| SYS-2 | An account has at most one active hold at a time. A participant, matched by name and date of birth, has at most one registration per distance | Must |
| SYS-3 | A hold expires after 10 minutes and its spot becomes available again. The exception: a hold with a pending payment is kept until the payment is settled, 2 minutes at most (D-25) | Must |
| SYS-4 | If a payment succeeds after its hold expired, the system confirms the runner when a spot is left and refunds them in full when none is | Must |
| SYS-5 | A hold made before registration closes stays valid until it expires | Must |

## Non-functional requirements

Correctness comes before speed: NFR-1 to NFR-3 allow no exceptions, while the performance targets are starting points to revise after the first load test.

| ID | Area | Target |
| --- | --- | --- |
| NFR-1 | Capacity | Active holds plus confirmed registrations never exceed a distance’s capacity |
| NFR-2 | Payments | Repeating a payment request never creates a second charge or registration |
| NFR-3 | Payments | Every successful payment ends in a confirmed registration or a full refund within 5 minutes |
| NFR-4 | Load | 5,000 runners arrive within 60 seconds and compete for 500 spots in one distance |
| NFR-5 | Latency | During the rush, 95% of browse and hold requests finish within 1 second |
| NFR-6 | Errors | During the rush, fewer than 1% of requests fail; “sold out” is not a failure |
| NFR-7 | Holds | An expired hold’s spot is available again within 30 seconds. A hold with a pending payment is kept until the payment is settled, 2 minutes at most, and expires only then (D-25) |
| NFR-8 | Reliability | Restarting the app or its background worker loses no paid registration or pending email |
| NFR-9 | Email | Email failures never block a registration, and unsent emails are retried |
| NFR-10 | Access | Organizers reach only their own events, and runners only the registrations they made |
| NFR-11 | Privacy | No card data is accepted or stored, passwords are hashed, and personal details stay out of logs |
| NFR-12 | Observability | One request can be traced through the logs. Metrics cover latency, errors, holds, payments, database waits and queue length |
| NFR-13 | Accessibility | Checkout works by keyboard and meets WCAG 2.2 AA |
| NFR-14 | Maintainability | Each module owns its tables, and other modules use its interface rather than querying them |
| NFR-15 | Setup | The whole system starts locally with one command |
| NFR-16 | Sign-in abuse | In a 1-minute window, at most 5 attempts for one email from one address and 25 for one address across all emails; further attempts get 429 `too_many_attempts`. Attempts refused by the email limit still count against the address, so 5 wrong passwords and 20 retries block the whole address. A successful sign-in clears the email’s count and gives back its own place in the address count, but counts while it is in progress: more than 5 at once for one account, or more at once than 25 minus the attempts already counted for the address, and the extra ones are refused. The windows are fixed, so up to twice a limit can pass around the edge between two |
| NFR-17 | Payment time | During the rush in NFR-4, when runners take up to 30 seconds to fill in the form and the provider answers in 2 seconds, every payment request is answered within 10 seconds |

Speed results describe the computer they ran on. They are useful for comparing one version with the next, not for claiming production capacity.

## Constraints and assumptions

**Constraints**

- The app is a modular monolith: one application with separate modules.
- The backend is PHP with Symfony; the frontend is React with TypeScript.
- Building and testing it costs nothing, so load tests run on a local machine.
- Payments and email use local stand-ins that can be made slow, fail or respond twice.

**Assumptions**

- Data is stored in PostgreSQL.
- One checkout registers one participant.
- Runners sign in before holding a spot.
- All prices are in Canadian dollars, with no taxes or fees.
- All names, emails and registrations are made-up test data.

## Acceptance tests

Version 1 passes when all seven scenarios give the expected result.

| ID | Scenario | Expected result | Proves |
| --- | --- | --- | --- |
| AT-1 | 5,000 runners compete for 500 spots, and everyone who gets a hold pays | Exactly 500 confirmed; everyone else sees “sold out”; latency and error targets met | RUN-3, NFR-1, NFR-4 to NFR-6, NFR-17 |
| AT-2 | The same payment request is sent 5 times at once | One charge and one registration | NFR-2 |
| AT-3 | 200 of 500 holders abandon checkout | Their 200 spots return on time and other runners can take them | SYS-3, NFR-7 |
| AT-4 | A payment succeeds after its hold expired, once with a spot left and once without | Confirmed in the first case, refunded in the second | SYS-4, NFR-3 |
| AT-5 | The app and the worker are killed during the rush, then restarted | Every successful payment still ends in a registration or a refund | NFR-3, NFR-8 |
| AT-6 | The email service is down for 10 minutes | Registrations continue, and the emails go out after it recovers | NFR-9 |
| AT-7 | An organizer requests another organizer’s participant list | Access denied, with no data returned | NFR-10 |

## Deferred features

| Feature | Why it waits | When to reconsider |
| --- | --- | --- |
| Waiting room | Adds a queue and admission control before there is evidence they are needed | Load tests miss NFR-5 or NFR-6 after simpler fixes |
| Group checkout | Needs several holds and partial refunds in one order | After plan 2, as plan 2b |
| Registration transfer | Adds identity and waiver rules without testing the rush | Version 1 passes its acceptance tests |
| Switch distance | Move to another distance while keeping the current hold until the new one succeeds. It needs two holds at once, against SYS-2 | Version 1 passes its acceptance tests |
| Waitlist | When expired holds free spots, offer them to people who were turned away, in order. It needs a queue, offers that expire and emails | Version 1 passes its acceptance tests |
| Refund policies | Only organizers can cancel in version 1, so a full refund is a fair default | Runners can cancel for themselves |
| Requeue a refused email | A command or screen to send it again. Until then, one SQL statement does it (D-27) | Later, after plan 2 |
| Tell a runner their email was refused | Show it on the website, so they know they were never told (D-27) | Later, with the frontend |
| Organizer view of runners never emailed | Lets an organizer contact them another way (D-27) | With participant management |
| Results and timing | A separate problem: bulk uploads and heavy reading | Registration is stable |
| Fundraising, marketing and discount codes | Not needed to register a runner | No plan yet |
