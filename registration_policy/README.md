# Friendica Registration Policy

Per-domain registration decisions for Friendica 2026.05.

## Overview

`registration_policy` lets administrators control the Friendica registration
flow on a per-email-domain basis. It maps each registration to one of three
actions:

- `OPEN` — proceed with the standard open registration
- `APPROVE` — keep the standard approval queue
- `REJECT` — short-circuit `User::create`; no account, no email

Rules are evaluated in this order:

1. exact local rule
2. wildcard local rule
3. exact external source entry
4. wildcard external source entry
5. MX rule (when MX evaluation is enabled)
6. default policy

## Installation

```bash
# 1. Drop the addon into your Friendica addons directory
cp -r addon/registration_policy /path/to/friendica/addon/

# 2. Generate PSR-4 autoloader (if you have Composer installed)
cd /path/to/friendica/addon/registration_policy
composer dump-autoload

# 3. Enable in the Friendica admin UI
#    Administration → Addons → Registration Policy → Enable
```

Without Composer the addon still works for everything that does not depend
on the `RegistrationPolicy\` namespace — only the worker classes
(`RegistrationPolicy\Worker\CompileWorker`, `RegistrationPolicy\Worker\SyncWorker`)
require the autoloader.

## Usage

### Add a local rule

Administration → Add-ons → Registration Policy → **Local Rules**.

```
domain:    example.org
action:    APPROVE
description: Partner org
enabled:   ✓
priority:  100
```

### Wildcards

```
domain:    *.spam.example
action:    REJECT
```

### Add an external source

Administration → Add-ons → Registration Policy → **External Sources**.

```
name:      disposable
url:       https://raw.githubusercontent.com/.../disposable.txt
action:    REJECT
interval:  3600
```

Each source supports ETag / Last-Modified so updates are cheap.

### Test a domain

Administration → Add-ons → Registration Policy → **Domain Tester**.

Enter `user@partner.org` and read the trace:

```
action: APPROVE
source: local
matched rule: example.org
```

## CLI

```bash
php bin/registration_policy_test.php evaluate user@example.org
```

## Documentation

See `doc/en/registration_policy.md` for full details.

## License

AGPL-3.0-or-later, in line with the friendica-addons conventions.