<div align="center">

# MaxIOFS provisioning module for HostBill

**Sell and automate S3-compatible object storage from [HostBill](https://hostbillapp.com) with [MaxIOFS](https://github.com/MaxIOFS/MaxIOFS).**

[![Version 2.6.0](https://img.shields.io/badge/version-2.6.0-blue)](../../releases)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)
![PHP 8.3](https://img.shields.io/badge/PHP-8.3-777BB4?logo=php&logoColor=white)
![HostBill](https://img.shields.io/badge/HostBill-Hosting%20module-0a66c2)
[![Vibe coded with Claude](https://img.shields.io/badge/vibe%20coded%20with-Claude-D97757)](#built-with-claude)

</div>

---

Each HostBill service becomes a MaxIOFS **tenant** with its own quotas and client user. The module handles the whole service lifecycle (create, change plan, suspend, unsuspend, terminate) and adds widgets to the HostBill client area.

The module is generic: it contains no pricing or plan logic. You build your offers in HostBill (products, configurable options) and the module applies the final values.

## Table of contents

- [Overview](#overview)
- [Installation](#installation)
- [Configuration](#configuration)
- [Operations](#operations)
- [Upgrading](#upgrading)
- [Client area translation](#client-area-translation)
- [Security](#security)
- [Troubleshooting](#troubleshooting)
- [Development](#development)
- [Built with Claude](#built-with-claude)
- [License](#license)

## Overview

### Features

| | |
|---|---|
| **Two product profiles** | `console`: the client logs in to the MaxIOFS web console and manages their own buckets, access keys and users within the purchased quotas.<br>`credentials`: the module creates a single bucket and one S3 access key, stored in HostBill and shown to the client. Offers with a retention period also get a restricted web console. |
| **Per-tenant limits** | Storage, number of buckets, number of access keys, bandwidth. |
| **Object Lock** | GOVERNANCE, COMPLIANCE or application-managed retention on the bucket created by the module. |
| **Least privilege** | One global role per profile. Clients never get bucket policies, ACL changes, public access, website hosting or replication. |
| **Full lifecycle** | Suspension blocks both S3 and console access; termination deletes the tenant and everything it holds. |
| **Client area widgets** | Console Access, S3 Credentials and a usage Dashboard, all translatable. |
| **Safe operations** | Idempotent (an interrupted creation can be replayed), per-service locking, automatic retry when MaxIOFS is busy, log file with secrets masked. |

### Requirements

| Component | Version |
|---|---|
| HostBill | Tested with build 2026-11-10 |
| PHP | 8.3, with the `curl` extension |
| MaxIOFS | 1.12.0 or later |

The HostBill server must reach the MaxIOFS console API, and the log folder (default `/home/hostbill/templates_c/`) must be writable by HostBill.

## Installation

1. Download the archive from the [Releases](../../releases) page, check it against `SHA256SUMS`, and extract it at the root of your HostBill installation:

   ```bash
   sha256sum -c SHA256SUMS --ignore-missing
   tar xzf hostbill-maxiofs-<version>.tar.gz -C <HOSTBILL_ROOT>
   ```

   Or copy the folder from this repository:

   ```bash
   cp -r includes/modules/Hosting/maxiofs <HOSTBILL_ROOT>/includes/modules/Hosting/
   ```

2. Give the files the same owner as the rest of HostBill:

   ```bash
   chown -R hostbill:hostbill <HOSTBILL_ROOT>/includes/modules/Hosting/maxiofs
   ```

3. In HostBill, enable **MaxIOFS** under *Settings → Modules → Hosting Modules*.
4. Clear the PHP opcache or restart php-fpm.

## Configuration

### 1. MaxIOFS service account

Create a dedicated MaxIOFS user for the module:

- global `admin` role (not attached to a tenant);
- strong password;
- **no two-factor authentication**, and no pending forced password change.

This is the module's only credential. It creates the roles, tenants, users and managed buckets.

> [!NOTE]
> MaxIOFS allows 5 failed logins per minute per IP address. If failed client logins come from the same IP as HostBill (shared proxy), the module may be refused for about a minute.

### 2. Server (Settings → Apps)

Create an App linked to the MaxIOFS module:

| Field | Value |
|---|---|
| Hostname | Console API URL, e.g. `https://console.s3.example.com` |
| Username | Service account |
| Password | Service account password |
| Field 1 | Web console URL shown to clients (defaults to the API URL) |
| Field 2 | Public S3 endpoint, e.g. `https://s3.example.com`: shown to `credentials` clients, and used by *Release legal holds* |

Click **Test Connection**. The test logs in, checks that the account is a global admin without 2FA, and lists the tenants.

### 3. Product module options

| Option | Description | Default |
|---|---|---|
| Profile | `console` or `credentials` | `console` |
| Prefix | Prefix of every MaxIOFS name created by the module | `hb` |
| NameSuffix | Appended to the company name in the tenant display name, e.g. `S3 Storage` | empty |
| TenantDescription | Tenant description; accepts `{client_id}`, `{service_id}`, `{company}` | `HostBill service {service_id}` |
| Unit | Bytes per storage unit: `1000000000` (GB) or `1073741824` (GiB) | `1000000000` |
| RoleAdd | Actions added to the default role of the profile, separated by commas | empty |
| RoleRemove | Actions removed from the default role of the profile, separated by commas | empty |
| LogFile | Absolute path ending in `.log` | `/home/hostbill/templates_c/maxiofs.log` |

### 4. Configurable options (Components → Forms)

Create the Forms you need and set their **variable name** (Advanced tab) exactly as below:

| Variable | Type | Effect |
|---|---|---|
| `maxiofs_storage` | text or list | Storage quota in units (`0` = unlimited) |
| `maxiofs_buckets` | text or list | Maximum number of buckets (minimum 1) |
| `maxiofs_keys` | text or list | Maximum number of access keys for the whole tenant (minimum 1) |
| `maxiofs_bandwidth` | text or list | Bandwidth limit of the tenant in Mbit/s (`0` or empty = unlimited); it limits the client's S3 traffic |
| `maxiofs_objectlock` | text | Object Lock setting of the bucket created by the module (see below) |
| `maxiofs_bucket_name` | text | Bucket created at order time; empty = no bucket. **Make it required for the `credentials` profile** |

**Object Lock values** (`N` = days, 1 to 36500):

| Value | Bucket created by the module |
|---|---|
| empty or `0` | No Object Lock |
| `N` or `GOVERNANCE:N` | Object Lock with a default GOVERNANCE retention of N days |
| `COMPLIANCE:N` | Object Lock with a default COMPLIANCE retention of N days |
| `APP` | Object Lock without default retention: the client's backup application sets retention per object (`credentials` profile only) |

Object Lock is applied only when the bucket is created; later plan changes never alter an existing bucket (a mismatch is reported as a warning).

The bucket is named `<client id>-<entered name>`, so two clients can never collide. The entered name must follow S3 rules (lowercase letters, digits, dots, hyphens).

### 5. Client Functions

In the product's **Client Functions** tab, click *Refresh available functions* and enable the widgets for the profile:

| Widget | Profile | Shows |
|---|---|---|
| Console Access | `console`, and `credentials` with a GOVERNANCE or COMPLIANCE retention | Console URL, username, password, link to the console |
| S3 Credentials | `credentials` | S3 endpoint, bucket, Access Key ID, Secret Access Key |
| Dashboard | all | Buckets used and storage used against the purchased quota |

> [!WARNING]
> **Disable automatic termination for unpaid invoices** on these products: termination deletes data and should be run manually (see [Termination](#termination-and-legal-holds)).

### 6. Example offers

| | Self-service storage | Archive | Application backup |
|---|---|---|---|
| Profile | `console` | `credentials` | `credentials` |
| `maxiofs_objectlock` | `0` | `GOVERNANCE:30` | `APP` |
| Console access | full | restricted (archive role) | no |
| Buckets | created by the client | one, created by the module | one, created by the module |
| Access key | created by the client | created by the module | created by the module |

With the `credentials` profile, Object Lock must be active and the tenant is limited to 1 bucket and 1 key.

## Operations

### Service creation

When an order is accepted, the module:

1. creates the tenant `<prefix>-<client id>-<service id>` with its quotas, display name and description;
2. creates or updates the shared global roles;
3. creates the client user, named after the HostBill service username when valid (otherwise `<prefix>-<service id>`), with the client's email address;
4. `console` profile, and `credentials` with a retention: generates a console password, stored in the service details (never logged);
5. creates the bucket if a name was entered, with Object Lock as configured;
6. `credentials` profile: creates the single access key and stores it in the service details.

With the `console` profile, the module creates **no access key**: the client creates their own in the console, within the tenant quota.

### Roles

Each client user holds exactly one global role; synchronisation repairs it.

| Role | Granted to | Allows |
|---|---|---|
| `<prefix>-console` | `console` profile | Console access, own keys, users within the tenant (capped at the client's own rights), buckets, objects, versioning, Object Lock on the client's buckets (retention, legal hold, GOVERNANCE bypass), CORS, lifecycle, encryption, notifications, inventory; read-only access logging and ACLs |
| `<prefix>-credentials-archive` | `credentials` profile with a GOVERNANCE or COMPLIANCE retention | Objects and versions on the existing bucket, legal hold, lifecycle, read-only Object Lock settings, sign-in to the console (no key or user management) |
| `<prefix>-credentials-app` | `credentials` profile with `APP` | Objects and versions on the existing bucket, object retention and legal hold, restore; no console |

Never granted: bucket policies, ACL changes, public access settings, website hosting, replication, access logging changes, IAM. The native MaxIOFS `tenant-admin` role is never used.

**Adjusting a role per product.** `RoleAdd` and `RoleRemove` change the default role of the product's profile. A product with an adjustment gets its own role, `<prefix>-<role>-<8 hex characters>`, named after its final list of actions; products adjusted alike share it. Wildcards, `iam:`, `sts:` and `maxiofs:SuperAdmin` are refused. For example, a self-service offer without Object Lock:

```
RoleRemove: s3:PutBucketObjectLockConfiguration, s3:PutObjectRetention, s3:PutObjectLegalHold, s3:BypassGovernanceRetention
```

The client can then neither create an Object Lock bucket nor turn Object Lock on for an existing one, so nothing can block the termination of the service.

> [!NOTE]
> MaxIOFS 1.12 creates buckets with ACLs disabled and asks `s3:PutBucketAcl` for a canned ACL sent at creation, even `private`. Clients whose tools send `x-amz-acl` when creating a bucket get `AccessDenied` with the default `console` role.

### Plan changes and synchronisation

*Change Package*, the admin **Synchronize** button and the HostBill cron all apply the same target state: quotas, display name, description and roles. A user role modified by hand is repaired, and a deleted client user is recreated.

- Lowering a quota below current usage is refused and nothing is changed.
- Switching a service between the `console` and `credentials` profiles is refused: sell it as a new service.
- Synchronisation never creates a bucket and never creates or deletes an access key: a missing key is reported ("S3 access key missing: use Regenerate key").

### Admin commands

| Command | Profile | Effect |
|---|---|---|
| Synchronize | all | Reapplies the target state and reports usage and warnings |
| Revoke access keys | `console` | Deletes all of the client's keys (lost or compromised key); the client creates a new one in the console |
| Regenerate key | `credentials` | Replaces the access key and updates the widget |
| Change Password | `console`, and `credentials` with a retention | Sets a new console password |
| Release legal holds | all, suspended services only | Releases every legal hold of the tenant so that *Terminate* can delete it (see [Termination and legal holds](#termination-and-legal-holds)) |

If the client changes their password in the console, HostBill still shows the old one: set it again with *Change Password*.

### Suspension

*Suspend* sets the tenant inactive: every user of the tenant is refused (console, access keys, presigned URLs, share links), including the users the client created. No user is changed. *Unsuspend* reactivates the tenant.

### Termination and legal holds

*Terminate* is the only action that deletes data. It suspends the tenant, then deletes it with all its buckets, objects, users and keys, and clears the stored credentials.

MaxIOFS refuses the deletion while an object of the tenant is under legal hold or under a COMPLIANCE retention that has not expired: nothing is deleted, the service stays suspended and the module says so. Objects under GOVERNANCE retention are deleted.

**Releasing the legal holds.** Run *Release legal holds* on the suspended service, then *Terminate*:

1. The command first reads every object version of the tenant's Object Lock buckets, without changing anything. If no legal hold is found, it says so and nothing else happens.
2. If legal holds are found, it first cuts every access of the client: all access keys of the tenant are deleted, the client user gets a random console password that nobody knows, and the other users of the tenant are disabled. The stored console password and key are cleared in HostBill.
3. It then reactivates the tenant only for the time needed to release the holds, with a temporary key of the client user, and suspends it again, even when an error occurs.
4. One click works for about 20 seconds. If holds remain, the message says so: run the command again, it resumes where it stopped.
5. Object versions under a COMPLIANCE retention are counted, with the latest expiry date: nobody can shorten that retention, and *Terminate* stays refused until it expires.
6. A service suspended by module 1.0.0 still has its client user disabled: the command refuses it before changing anything. Run *Unsuspend*, then *Suspend*, then the command again.
7. *Suspend* and *Unsuspend* forget a release in progress: the next click starts over.

After the command, the service cannot be used as before: it is meant to be terminated. MaxIOFS lets the module's administrator account read a client's buckets but not change them, which is why the release uses the client user. If the client set up their own identity provider (LDAP or OIDC) in MaxIOFS, a sign-in through it during the few seconds the tenant is active cannot be ruled out.

> [!CAUTION]
> Check the content with the client before terminating, and keep automatic termination disabled.

## Upgrading

Install a new version over the old one, clear the PHP opcache (or restart php-fpm), then run *Test Connection*. Read the [CHANGELOG](CHANGELOG.md) first: it lists every change that needs an action.

### From 1.0.0

1. Install the new files over the old ones and clear the PHP opcache or restart php-fpm.
2. On each product, remove the `maxiofs_cors` and `maxiofs_versioning` Forms and the `BaseActions` value; add a `maxiofs_bandwidth` Form if you sell bandwidth limits.
3. Run *Synchronize* on every service: it creates the new roles and moves each client user to its role.
4. In the MaxIOFS console (**Users**), check that no user still holds `<prefix>-std`, `<prefix>-cors`, `<prefix>-versions`, `<prefix>-credentials` or `<prefix>-retention`: users created by clients are not moved by the module. Give them the new role, then delete the old roles. MaxIOFS deletes a role even when users still hold it, and those users then lose their rights.
5. Enable the Console Access widget on `credentials` products with a retention, set a console password on their existing services with *Change Password*, and add the `mxs_password_not_set` translation key if you translate the widgets.
6. Run *Test Connection*: it checks that MaxIOFS is 1.12.0 or later.

Upgrade MaxIOFS to 1.12.0 first, then this module, and do not run HostBill actions on MaxIOFS services in between: earlier versions of the module cannot create, suspend or terminate services on MaxIOFS 1.12.

## Client area translation

Every widget text is English by default and can be translated in *Language settings → (language) → Custom section*, using these keys:

<details>
<summary>Translation keys (21)</summary>

| Key | Default text |
|---|---|
| `mxs_console_access` | Console Access |
| `mxs_console_url` | Console URL |
| `mxs_username` | Username |
| `mxs_password` | Password |
| `mxs_show_password` | click here to show password |
| `mxs_open_console` | Access the console |
| `mxs_s3_credentials` | S3 Credentials |
| `mxs_s3_endpoint` | S3 Endpoint |
| `mxs_bucket` | Bucket |
| `mxs_access_key_id` | Access Key ID |
| `mxs_secret_access_key` | Secret Access Key |
| `mxs_show_secret` | click here to show secret |
| `mxs_credentials_missing` | Credentials not available, please contact support |
| `mxs_password_not_set` | Password not set: contact support |
| `mxs_dashboard` | Dashboard |
| `mxs_total_buckets` | Total Buckets |
| `mxs_storage_used` | Storage Used |
| `mxs_unlimited` | unlimited |
| `mxs_unavailable` | unavailable |
| `mxs_suspended` | Service suspended or inactive |
| `mxs_not_available` | Not available for this service |

</details>

A missing key keeps the English text. Admin-side messages are English only.

## Security

- The console password and the S3 secret key are stored in the HostBill service details so the client can see them in the widgets. Anyone with access to the service details in the HostBill admin area can read them.
- Secrets are never written to the log or to HostBill messages; the log masks them.
- The module only uses public MaxIOFS APIs, with one service account; clients never get bucket policies, ACL changes, public access or IAM rights.

To report a vulnerability, see the [security policy](SECURITY.md). Do not open a public issue.

## Troubleshooting

| Symptom | What to do |
|---|---|
| Widgets missing from Client Functions | Click *Refresh available functions*; remove any `*:Zone.Identifier` files left by a copy from Windows (`find <HOSTBILL_ROOT>/includes/modules/Hosting/maxiofs -name '*:Zone.Identifier' -delete`); check file ownership; clear the opcache |
| "MaxIOFS is temporarily unavailable" | MaxIOFS is busy or the login rate limit was hit: retry after a minute |
| "MaxIOFS authentication refused" | Check the service account username and password in the App |
| Widget shows "Not available for this service" | The widget is enabled on a product of the other profile |
| "No bucket" warning (`credentials`) | The order had no bucket name; recreate the service with one |
| Product options look empty after an update | Clear the opcache or restart php-fpm |

The module log (`LogFile` option, also visible under *System Logs*) records every action without secrets.

## Development

### Running the tests

PHP and Composer run in Docker; nothing is installed on the host.

```bash
bin/composer install
bin/php vendor/bin/phpunit --testsuite unit
```

Integration tests and the permission matrix need a local MaxIOFS lab. Never point them at a production cluster.

```bash
cd lab && docker compose up -d && python3 -I bootstrap.py && cd ..
bin/php vendor/bin/phpunit --testsuite integration
bin/php-docker tests/lab-matrix.php
```

`MAXIOFS_IMAGE` picks the MaxIOFS version of the lab; `LAB_CONSOLE`, `LAB_S3` and `LAB_SECRET_FILE` point the tests at another lab.


### Contributing

Bug reports and pull requests are welcome. When reporting a problem, include the HostBill build, the MaxIOFS version and the relevant lines of the module log (secrets are already masked, but check before posting).

## Built with Claude

This module was **vibe coded**: it was written with [Claude Code](https://claude.com/claude-code), Anthropic's AI coding assistant, under the direction of the maintainer, who set the requirements, made the design decisions and reviewed the result. Every behaviour described above was checked against a MaxIOFS test instance before release.

AI-assisted code deserves the same scrutiny as any third-party code: read it, and test the module on a staging HostBill and MaxIOFS before using it in production.

## License

Released under the [MIT License](LICENSE).

MaxIOFS and HostBill are the property of their respective owners. This project is not affiliated with or endorsed by either of them.
