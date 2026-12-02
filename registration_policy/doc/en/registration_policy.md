# Registration Policy

A Friendica 2026.05 addon that decides how to handle each registration based
on the registrant's email domain. Supports per-domain OPEN/APPROVE/REJECT
rules, wildcards, external blocklists, and MX-based policies.

## What it does

For every registration, the addon evaluates the email domain against a
compiled ruleset and decides one of three outcomes:

| Action | Meaning |
|--------|---------|
| `OPEN` | Registration proceeds normally (Friendica default). |
| `APPROVE` | Registration enters the standard `register` approval queue. |
| `REJECT` | `User::create` is short-circuited so no account or email is created. |

## Precedence

1. Exact Local rule
2. Wildcard Local rule (`*.example.com`)
3. Exact External Source entry
4. Wildcard External Source entry
5. MX rule (when MX evaluation is enabled)
6. Default policy (configured under `/admin/addons` → Registration Policy)

## Configuration

Two configuration layers:

### 1. `/admin/addons` → Registration Policy

- **Default policy**: `OPEN`, `APPROVE`, or `REJECT`
- **Cron sync**: enable / disable periodic refresh of external sources
- **MX evaluation**: enable / disable MX lookups in the registration flow

### 2. `/registration_policy/<section>`

The full admin UI lives under this URL prefix and exposes:

- **Overview** — counts and last-compile timestamp
- **Local Rules** — manage per-domain rules
- **External Sources** — manage remote lists (with ETag / Last-Modified)
- **MX Rules** — review MX-derived rules
- **Compiled Rules** — current cache hash and manual "Compile now"
- **Domain Tester** — single / batch evaluation with trace
- **Regression Tests** — saved fixtures and side-by-side comparison
- **Impact Analysis** — replay last-30-days users against a candidate ruleset
- **Audit Logs** — SHA-256 hashed email + domain + decision
- **Settings** — same as the `/admin/addons` form, dedicated page

## External list format

External lists are plain text, UTF-8, with these conventions:

```
# This is a comment
example.com
*.example.org

# Lines starting with "@" flip the default action for subsequent entries
@REJECT
bad.example
*.spam.example

@APPROVE
partner.example
```

Blank lines and `#` comments are ignored. The source-level default action is
configured under "External Sources".

## CLI

```bash
php bin/registration_policy_test.php evaluate user@example.org
php bin/registration_policy_test.php mx example.org
php bin/registration_policy_test.php parse-file ./mylist.txt
```

The CLI uses an in-memory default ruleset so it can run outside a live
Friendica instance for smoke tests.

## MX blocks

The MX list is modelled on Mastodon's email domain blocks. At
registration (and in the domain tester) the MX hosts of the
applicant's email domain are resolved and matched against this list,
exactly or via a `*.suffix` wildcard. A match rejects the
registration. The point is infrastructure-level defence: a spam
operation that rotates domains usually keeps one mail provider, so
blocking the provider's MX hosts stops the whole operation instead of
chasing individual domains.

Why a separate, REJECT-only list:

- MX patterns match *resolved hosts*, not the address domain, so their
  semantics differ from local rules.
- They deliberately carry no action of their own. If an MX pattern
  could be set to APPROVE, one entry for a large provider would
  silently whitelist every domain that uses it.

Collateral risk — read this before adding an entry:

- Blocking a *dedicated* host (a hostname the spam operation runs for
  itself) affects essentially only that operation.
- Blocking a *shared provider* host affects every customer domain of
  that provider: a wildcard over a large workspace/mail provider's MX
  suffix will also reject unrelated, legitimate domains that merely
  buy mail service there. Small domains rarely run their own mail
  server, so "the spam domain's MX turned out to be shared hosting"
  is a common way to block bystanders.
- Before adding an entry, use the domain tester to see which MX hosts
  a domain actually resolves to, and prefer the most specific pattern
  that covers the abuse. MX decisions are recorded in the audit log
  with source `mx`, so collateral damage stays traceable.

## Privacy

Audit rows store only a SHA-256 hash of the email address, salted with a
per-install secret from `config` (`registration_policy.audit_salt`). The
audit table never holds the raw email.

## Limitations

- REJECT is implemented by rewriting the registration payload; some user
  form validation may show a generic error before the custom notice is
  rendered.
- MX resolution is best-effort: failures silently fall through to the
  default policy.
- `Hook::register('account_register_post', ...)` (and related PSR-14
  events) require Friendica's `HookEventBridge` to dispatch them. If a
  particular Friendica build does not bridge an event, the addon can fall
  back to a direct PSR-14 listener via `static/dependencies.config.php`.