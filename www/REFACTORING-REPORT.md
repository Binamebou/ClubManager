# ClubManager: maintainability, security, and REST/React migration report

Date: 2026-11-28

## Executive recommendation

Refactor toward a **modular PHP monolith with a versioned REST API and a separate
React UI**, rather than replacing each PHP page with an equivalent JSON script.
First harden shared authentication, authorization, file handling, and write
operations. Then extract business services that both the existing pages and new
API can call. Migrate one feature at a time with a single authoritative write
path. React is not a security boundary: every permission and validation rule
must remain enforced by PHP.

This report is an analysis deliverable, not an implementation of the proposed
fixes. Existing application files have intentionally not been changed.

## Scope and limitations

The review covers first-party PHP pages, shared page fragments, frontend asset
organization, and bundled dependency manifests under `www`. The repository's
`myclub.sql` was also read to understand relationships and migration constraints;
it was not modified. Source references below describe the reviewed snapshot.

This is a static review. No live database, HTTP deployment, browser session, or
exploit was exercised. PHP, Composer, Node, and Git were not discoverable in the
shell used for the review. Production PHP settings, web-server rules, database
constraints, and deployed dependency versions must be checked separately.
Bundled libraries were not exhaustively audited; old version metadata is not,
by itself, proof that a specific vulnerability is reachable.

The pages depend on `..\includes\dbconnection.php` and
`..\includes\dbconstants.php`, outside the requested change scope. Any new
bootstrap must explicitly account for those dependencies and deployment rules.

## Current structure and useful foundations

There are 35 PHP files directly in `www`, four shared page fragments in
`www\includes`, 42 JavaScript assets, and bundled PDF/XLSX library trees.
The application is primarily page-oriented procedural PHP: each page starts a
session, checks roles, reads request variables, queries PDO, and renders HTML
with inline JavaScript. Examples include `manage-members.php`,
`add-member-training.php`, and `edit-member-details.php`.

The existing feature boundaries are suitable starting points:

| Module | Existing entry points | Responsibility to extract |
|---|---|---|
| Identity and access | `index.php`, password pages, `manage-rights.php` | Authentication, account lifecycle, permission policies |
| Members | Member create/edit/profile/archive/restore/delete pages | Member records, lifecycle, consent preferences |
| Memberships | `manage-membership.php`, `edit-membership-details.php` | Annual membership and payment-related rules |
| Documents and certificates | Upload pages, `my-documents.php`, `my-certificates.php`, `download.php`, `photo.php` | Private storage, metadata, validity, access-controlled delivery |
| Training | Training pages and actions | Assignment, activity history, payment state, archival |
| Reporting | Dashboard, PDF/XLSX lists | Shared read models and authorized exports |
| Communications | `send-email.php` and account emails | Templates, recipient selection, delivery and retry tracking |

Useful foundations to retain include the widespread use of PDO bound parameters,
existing role distinctions, active/archived states, training action history,
and the unique `(MemberId, Year)` membership constraint in the SQL script.
These reduce migration work but do not replace object-level access checks or
input validation.

## Maintainability findings and specific refactoring suggestions

| Finding and evidence | Consequence | Recommended change |
|---|---|---|
| Request processing, SQL, HTML, and JavaScript coexist in most pages; `edit-member-details.php` is a representative example. | Business rules cannot be exercised without the page/request environment; a REST rewrite would duplicate them. | Extract controllers, validated input objects, application services, repositories, and view models. Keep controllers thin and services independent of HTML and superglobals. |
| Session initialization, role conditions, and `error_reporting(0)` recur across pages. | Policy changes require many edits; malformed inputs and runtime faults can be concealed. | Introduce one bootstrap and shared request/authentication/authorization handling. Log errors centrally while disabling detailed production error display, not all reporting. |
| Member validity/membership SQL is repeated in `manage-members.php`, `members-pdf-list.php`, and `members-xls-list.php`. | Screen/export status rules can drift. | Use one member-summary query/read model with canonical status codes; adapt presentation separately for HTML, JSON, PDF, and XLSX. |
| `add-member-training.php` inserts a training and then its `CREATED` action in separate statements; `manage-rights.php` deletes and recreates role assignments separately. | Partial failures leave incomplete histories or partially replaced permissions. | Use explicit transactions for each use case. Validate the complete rights set before mutation; prevent accidental removal of the final administrator and invalidate affected sessions. |
| Lists use `SELECT *` and `fetchAll`; `dashboard.php` fetches rows just to count them. | Excess database work and memory; an API could accidentally serialize sensitive columns. | Select explicit columns, use `COUNT(*)` for counts, bounded pagination for lists, and chunked/streamed exports. Do not expose PDO rows directly as API responses. |
| `rowCount()` is used after `SELECT` in list/detail pages. | SELECT row counting is driver-dependent and encourages awkward loops for single records. | Use `fetch()` plus an explicit not-found branch for details; use result count or a dedicated count query for lists. |
| `utils.php` combines normalization and certificate/training/action dictionaries. Document/payment/member labels are also embedded in forms. | Validation and displayed choices can diverge; translated labels become persistence identifiers. | Extract stable reference codes and small focused catalog/value objects. Keep existing codes during migration, map French labels explicitly, and validate against server-side catalogs. |
| Hidden fields carry names and IDs in member-document/training workflows. | Stale or manipulated client state can become authoritative. | Accept the minimum identifier and editable fields; load names, ownership, and assignments from the database. |
| Sidebar interaction scripts recur in pages; `send-email.php` and `add-member-training-action.php` contain incomplete `$(document).ready(...)` expressions. | Shared UI fixes are scattered; syntax failures can disable subsequent scripts. | Centralize current UI initialization as a bridge, then replace it with React components. Add JavaScript parsing/linting and browser smoke coverage. |
| `send-email.php` sends synchronously and overwrites `$ret` without recording failures. | Large sends block requests, retries may duplicate mail, and delivery errors disappear. | Extract a mail adapter and persisted send job/outbox; record per-recipient attempts and failures, respect current consent at dispatch, and use bounded retries. |
| `members-xls-list.php` writes a date-based shared filename in the application directory before sending and deleting it. | Concurrent requests can interfere; generated personal-data files may be left publicly reachable. | Stream output if the library supports it, otherwise use unique private temporary files with reliable cleanup and explicit failure reporting. |
| Dependencies are copied into `pdf`, `xls`, and `js`; there is no application-level dependency manifest in `www`. | Updates and reproducible deployment are difficult; template/demo assets obscure actual dependencies. | Add application Composer/npm manifests and lockfiles when implementing the new version. Inventory actual asset references before removing files; preserve library licenses. |

## Security findings

Severity describes potential impact and prerequisites, not a verified incident.
Confidence describes the strength of the source evidence. Paths are relative to
the repository root; line numbers refer to existing source, not this report.

| # | Severity | File | Lines | Vulnerability | Confidence |
|---|----------|------|-------|---------------|------------|
| 1 | 🔴 CRITICAL | `www\add-document.php`; `www\add-member-document.php` | 17-23; 21-27 | User-controlled upload destinations and extensions can place executable PHP in the web root | 9/10 |
| 2 | 🟠 HIGH | `www\member-profile.php`; `www\show-member-details.php` | 16, 40; 84 | Stored XSS through a member-controlled address rendered to staff without escaping | 9/10 |
| 3 | 🟡 MEDIUM | `www\index.php`; `www\add-member.php`; `www\change-password.php`; `www\reset-member-password.php` | 12; 19; 11-12; 24 | Unsalted MD5 password hashing enables inexpensive offline cracking after hash disclosure | 9/10 |
| 4 | 🟠 HIGH | `www\manage-rights.php`; `www\archive-member.php`; `www\delete-member.php`; `www\reset-member-password.php`; `www\my-documents.php` | 11-24; 10-21; 10-35; 18-26; 9-26 | Mutations lack CSRF protection; personal document deletion also occurs on GET | 8/10 |
| 5 | 🟠 HIGH | `www\archive-member.php`; `www\index.php`; `www\manage-rights.php` | 13-21; 21-35; 5-9 | Cached session roles remain usable after account archival or permission revocation | 9/10 |
| 6 | 🟡 MEDIUM | `www\download.php` | 16-28 | Authenticated private documents are explicitly marked publicly cacheable | 8/10 |

### 1. Upload destinations and executable file types

Both document upload flows combine a submitted document type with a directory
path and preserve the original filename extension. Staff uploads additionally
use submitted member names. A client-side `accept` attribute and the existing
2,000,000-byte size check do not validate file contents or prevent path traversal.
Execution depends on writable destination directories and the deployment
executing PHP in a reachable destination; arbitrary path construction remains
unsafe even when upload execution is disabled.

Replace names/types as directory components with server-generated storage keys.
Load member identity from the database, validate type against a server catalog,
check upload error status and size, and allowlist formats using both extension
and detected content. Re-encode supported images and bound decoded dimensions;
treat PDFs as untrusted documents. Use cryptographically random opaque keys,
private non-executable storage, restrictive permissions, and destination
containment checks. Stage files safely and clean up failed database operations
instead of assuming filesystem and database changes are one transaction.

Store metadata separately: owner, type code, original display filename, detected
MIME type, byte count, storage key, dates, and audit information. Downloads should
accept a document ID, authorize that document, then stream it with a safe
filename, appropriate content type, `nosniff`, and private/no-store caching for
sensitive content. Never accept filesystem paths from API clients. Extend this
same storage boundary to certificate images and member photos.

### 2. Stored cross-site scripting

A member-controlled address is stored by `member-profile.php` and emitted
unescaped by `show-member-details.php`. This can run attacker-controlled script
when a staff member opens the member details. Other output locations must be
reviewed systematically; escaping some table cells does not protect attributes,
inline scripts, or other templates.

For legacy HTML text/attributes, use a shared escaping helper based on
`htmlspecialchars` with quote escaping, substitution of invalid sequences, and
explicit UTF-8. Validate URL schemes and serialize JavaScript data appropriately
instead of concatenating strings. Prefer removing inline scripts. For permitted
rich HTML, use a maintained allowlist sanitizer; otherwise display plain text.
Add a Content Security Policy as defense in depth, first addressing existing
inline scripts, styles, and external font usage. React's default text escaping
does not retroactively protect legacy PHP pages.

### 3. Password storage and account provisioning

Replace every password write and verification path, not just login, with one
authentication service using `password_hash`, `password_verify`, and
`password_needs_rehash`. Prefer Argon2id when supported and appropriately tuned,
or PHP's supported default algorithm. Existing MD5 hashes cannot be converted
directly into hashes of the original password: verify legacy credentials only
during a bounded migration and immediately hash the submitted password, or
require a reset.

Use expiring, random, single-use recovery tokens stored as token hashes; do not
email reusable passwords. Return uniform recovery responses and rate-limit login
and recovery without exposing whether an account exists. Password changes and
resets should invalidate other sessions.

The SQL seed includes a published default administrator account. That is a
conditional provisioning risk, not proof the deployed account still exists:
replace shared defaults with a one-time installation/bootstrap procedure.
Database connection configuration also sits outside `www`; verify deployment
secret management and rotate any real credential exposed through repository
sharing or deployment. No credential values are reproduced here.

### 4. CSRF and destructive GET requests

The listed write handlers depend on session cookies without an apparent CSRF
token or origin check. Forged rights submissions could grant elevated roles;
other forged requests could archive/delete accounts or reset passwords.
Cross-site POST exploitability depends on cookie policy: modern SameSite=Lax
defaults can block ordinary cross-site POSTs, but same-site attacker origins,
legacy behavior, or SameSite=None can permit them.

`my-documents.php` additionally deletes a document on GET. Lax cookies can be
sent on cross-site top-level GET navigation, so changing cookie policy alone
does not fix that operation. Require an intentional POST/DELETE with a valid
CSRF token, an allowed origin where applicable, and resource authorization.
Preserve safe GET semantics throughout both legacy and REST interfaces.

### 5. Revocation does not invalidate cached privileges

Login populates session role flags. Account archival removes database rights
and deactivates the member, while subsequent privileged pages continue trusting
the existing session flags. A previously authorized actor can retain access
after revocation until the session is actually invalidated.

Check current account status and permissions centrally on each request, or use
an authorization/session version checked against server-side state. Invalidate
all affected sessions on archival, rights changes, and password resets; test
with an already logged-in privileged account, not just a new login.

### 6. Public caching of authorized downloads

`download.php` checks the actor's ownership or allowed staff role before serving
the file, but sets `Cache-Control: public`. Sensitive downloads may therefore
be retained by a shared cache if one is deployed and honors the directive.
Use `Cache-Control: private, no-store`, remove conflicting cache directives,
and verify actual proxy/CDN behavior. This is not evidence of an ownership-check
bypass in the handler itself.

### Security boundaries and deployment questions

The inspected download ownership/staff check did not show a direct IDOR, and
inspected PDO-bound queries did not show clear SQL injection. Neither statement
is a guarantee about every route or deployment.

`forgot-password.php` directs users to contact the secretary rather than
implementing public token recovery. Token-based recovery above is a proposed
new-version design, not an existing mechanism found insecure.

The inspected crop/photo write uses the logged-in session's name, but photos
are referenced elsewhere through direct `..\documents\...` URLs. Verify whether
web-root/alias rules expose that storage without authentication; source layout
alone does not establish exposure. Move all such delivery through the same
private storage/access boundary even if current server rules prevent access.

### Shared security boundary for the new backend

Centralize authentication and deny-by-default authorization, checking both
operation-level permission and the requested resource's ownership/assignment.
Document the intended policy before changing it: the current pages often grant
all instructors broad staff access, and narrowing this to assigned trainees
would be a deliberate product decision, not a transparent refactor.

Renew the session identifier after login and privilege changes; enable strict
session handling and appropriate Secure, HttpOnly, and SameSite cookie settings.
Enforce idle/absolute expiry and promptly honor account archival and role
revocation. Do not rely indefinitely on roles cached at login.

Protect all browser-authenticated mutations with CSRF validation and allowed
HTTP methods, including uploads, rights changes, password operations, and
mailings. Validate input shape, integer identifiers, lengths, dates, allowed
codes, and editable-field allowlists on the server. Reject unknown privileged
fields rather than mass-assigning request bodies.

### Database and domain integrity

The SQL script is a chronological collection of `CREATE`/`ALTER` statements,
not a versioned migration history. It declares primary keys on most entities
and a membership uniqueness constraint, but no foreign keys. Rights and
training-document associations have no declared uniqueness constraint.
Verify the deployed schema before assuming it matches this file.

Create versioned migrations with a baseline for existing installations and
clean installation support. Before adding constraints, report and resolve
orphaned records and duplicates. Add foreign keys for member, trainer, author,
training, document, and role relationships where the agreed lifecycle allows
them; add unique role assignments and training-document links. Choose deletion
behavior explicitly rather than cascading away medical documents or training
history by default.

Increase the password column to accommodate modern hashes (typically
`VARCHAR(255)`). Establish normalized login uniqueness after checking collisions;
only enforce email uniqueness if the club's account rules require it. Add
indexes based on measured query plans, starting with member/document validity,
member/year memberships, training assignment/active state, and training actions.
Do not add every conceivable index without evidence.

Move date/status rules into named, testable logic. Current validity SQL uses
strict date comparisons and a one-year upper window: document validity starting
today, expiry today, the one-month boundary, and longer-than-one-year validity
need characterization tests and a business decision before behavior changes.
Use an injected clock and an explicit club timezone. Represent calendar dates
as dates, and event timestamps separately with a documented timezone policy.

Preserve the distinction between archive and permanent deletion. Define
retention and access rules for identity details, medical documents, insurance,
training history, and consent records. Boolean RGPD/Mailing fields alone do not
provide a consent history: consider purpose, timestamp, source, and withdrawal,
subject to the actual legal basis and retention obligations.

## Target architecture

Use one supported PHP framework with routing, validation, dependency injection,
security middleware, migrations, and testing support. Symfony is a reasonable
default for incremental extraction; Laravel is equally viable if the team
already knows it. Select one before implementation rather than building a
bespoke framework. Choose a supported PHP release compatible with the hosting
environment and selected dependencies.

Suggested logical layout for the new application:

```text
backend\
  public\index.php
  src\
    Identity\
    Members\
    Memberships\
    Documents\
    Training\
    Reporting\
    Communications\
  config\
  migrations\
  tests\
  composer.json
frontend\
  src\
    features\
    components\
    api\
  package.json
```

Within each module, use only the layers it needs: HTTP controller/input mapping,
application service/policy, and infrastructure repository/storage/mail adapter.
Do not introduce generic repository frameworks, microservices, event sourcing,
or multiple deployable backends for this application's current scope.

The public document root should contain only the front controller and generated
public assets. Backend source, secrets, dependencies, reports, exports, and
uploaded documents must remain outside it. This report is stored in `www` to
meet the requested scope; **exclude it from public deployment** because it
describes security weaknesses.

An existing page and a REST controller should call the same service. For example,
`CreateTraining` should validate the member and trainer, authorize the actor,
insert the training and initial action atomically, and return a typed result.
The legacy controller redirects after success; the REST controller returns
JSON. Neither controller implements the workflow again.

### REST contract

Write an OpenAPI contract before migrating a feature. Use `/api/v1`, stable
resource identifiers, JSON request/response schemas, and explicit serialization
allowlists. Suggested initial resources:

| Route | Purpose and important constraint |
|---|---|
| `POST /api/v1/session`, `DELETE /api/v1/session`, `GET /api/v1/me` | Login/logout/current actor; rate limiting, session renewal, no password/hash disclosure |
| `GET /api/v1/members`, `GET /api/v1/members/{id}`, `POST /api/v1/members`, `PATCH /api/v1/members/{id}` | Authorized, paginated member access; separate self-service editable fields from staff fields |
| `POST /api/v1/members/{id}/archive`, `POST /api/v1/members/{id}/restore` | Explicit lifecycle transitions with policies and audit records; never mutate via GET |
| `GET/POST /api/v1/members/{id}/memberships` | Annual records; uniqueness conflicts handled predictably |
| `GET/POST /api/v1/members/{id}/documents`, `GET /api/v1/documents/{id}/content` | Multipart upload and authorized binary download, not arbitrary paths |
| `GET/POST /api/v1/trainings`, `PATCH /api/v1/trainings/{id}`, `POST /api/v1/trainings/{id}/actions` | Assignment and resource policies; atomic creation/history |
| `GET /api/v1/reference-data` | Stable codes and localized labels for allowed form choices |
| `POST /api/v1/mailings`, `GET /api/v1/mailings/{id}` | Authorized asynchronous submission/status with consent-aware delivery |

Use 201 plus `Location` for creation, 204 for successful no-body mutations, 400
for malformed requests, 401 for missing/invalid authentication, 403 for forbidden
operations, 404 where a resource is absent or deliberately concealed, 409 for
uniqueness/state conflicts, and 422 for validly parsed but invalid field values.
Use `application/problem+json` with stable error codes, field errors, and a
request ID; never include SQL, stack traces, filesystem paths, or secrets.

Bound list limits and allowlist filters/sort columns. Return metadata such as
`page`, `pageSize`, and `total`, or document a cursor alternative. Never bind
untrusted strings as SQL identifiers. Use explicit booleans, nullable fields,
ISO calendar dates, and timestamps consistently.

For concurrent edits, define an optimistic concurrency policy (version field
or ETag/If-Match). Define idempotency for operations that can cause duplicate
mailing jobs or other irreversible side effects. Keep exports and binary
downloads distinct from normal JSON responses, with equivalent authorization.

### React frontend

Organize JavaScript by feature, with shared navigation, forms, tables, API error
handling, and loading/empty/not-found states. Use a standard React build setup
such as Vite and a router; TypeScript is a useful optional improvement rather
than a requirement for the migration.

Use one API client that handles JSON, problem responses, credentials, CSRF
tokens, and cancellation. Generate or validate client types against OpenAPI.
Use a query/cache library for server state if needed; do not copy the entire
database into a global frontend store. Invalidate relevant queries after writes.

Preserve French labels, consent controls, archive filters, instructor workflows,
document validity indicators, and export behavior. Browser date formatting must
not shift calendar dates across timezones. React text rendering escapes values,
but raw HTML editors, previews, links, and `dangerouslySetInnerHTML` still require
separate validation/sanitization. UI visibility is convenience, not authorization.

Prefer a same-origin deployment with `/api` routed to PHP. For a first-party
browser app, secure HttpOnly cookie sessions generally avoid the extra lifecycle
and browser-storage risks of JWTs. Retain CSRF protection. If separate origins
are required, explicitly configure credentialed CORS for approved origins,
cookie attributes, CSRF handling, and HTTPS; do not use wildcard origins with
credentials or treat CORS as access control.

## Incremental implementation plan

| Phase | Work | Exit criteria |
|---|---|---|
| 0: Establish a safe baseline | Record deployed PHP/schema/web-server settings; back up database and private files; inventory routes, roles, storage, and dependencies; add synthetic fixtures. | Restore procedure proven; current workflows and permission boundaries documented; no production personal data in tests. |
| 1: Harden the legacy boundary | Centralize bootstrap/policies, fix file and authentication issues, protect writes with CSRF/method checks, improve logging and error responses. | High-priority security paths have regression coverage; public GET requests cannot cause mutations; protected resources reject unauthorized actors. |
| 2: Extract shared use cases | Start with member listing/detail and the shared summary read model; then transactional training and membership writes; introduce schema migrations and managed dependencies. | Legacy UI still works through extracted services; screen/export parity and transaction rollback are demonstrated. |
| 3: Deliver one REST/React slice | Publish session/me and member list/detail contracts; deploy React behind a route/feature flag while legacy pages remain available. | Contract and browser checks pass for each role; authorization is server-side; rollback changes routing, not data semantics. |
| 4: Migrate remaining workflows | Member edits, memberships, training/actions, private files, exports, and communications. | Each migrated workflow has one authoritative write path; old endpoints are disabled or delegate to the same protected service. |
| 5: Retire legacy assets | Remove unused page/template assets after reference checks; restrict document root; enforce dependency and quality checks in CI. | No active clients rely on removed endpoints; schema/file backups and operational monitoring remain in place. |

Use backward-compatible, expand-then-contract schema changes. Map existing
member IDs and document metadata without changing ownership. Do not dual-write
independent implementations. Keep a feature-level rollback path and defer column
or legacy endpoint removal until consumers have migrated.

## Verification and operational acceptance criteria

When implementing, introduce PHP unit/integration tests, JavaScript linting and
component/browser checks, and OpenAPI contract checks. Use PHPStan or Psalm and
a formatter incrementally; baseline legacy noise without ignoring newly changed
code. Manage dependency checks through Composer/npm and review reachable risks,
not just package age.

High-value regression cases:

- Anonymous, ordinary member, mailing user, manager, instructor, administrator,
  archived account, and revoked-role access; include changing another member's
  or document's identifier and POST/body identifiers that differ from the URL.
- Login success/failure, throttling, session renewal, role invalidation, modern
  password hashes, legacy migration, and expiring single-use reset tokens.
- Missing/invalid CSRF tokens and method misuse on every write endpoint.
- HTML metacharacters in names/comments in text, attributes, URLs, scripts,
  editor previews, and generated reports.
- Uploads at, below, and above the current 2,000,000-byte limit; PHP/server limits,
  upload error codes, MIME/extension mismatches, traversal attempts, corrupt
  images/PDFs, oversized decoded images, and unauthorized downloads.
- Training creation and rights-update failure rollback; orphan prevention,
  duplicate membership/association rejection, and concurrent updates.
- Validity dates starting/ending today, one-month/year boundaries, leap years,
  missing dates, and parity between the member screen, PDF, and XLSX.
- Mailing opt-out between scheduling and dispatch, failed deliveries, retries,
  duplicate submissions, and export concurrency/temporary-file cleanup.

Use anonymized or synthetic data. Deployment checks must confirm HTTPS, cookie
flags, private storage, no PHP execution in upload storage, database
least-privilege credentials, denied direct access to internal files, secure
backup/restore, and redacted structured logging. Audit sensitive operations
with actor, resource, action, result, and time without recording passwords,
tokens, document contents, or unnecessary medical/personal details.
