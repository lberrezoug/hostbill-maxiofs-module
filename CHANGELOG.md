# Changelog

All notable changes are listed here, newest first. Versions follow [Semantic Versioning](https://semver.org/).
Each version is also published as a GitHub release with its archives and checksums.

## 2.5.0

Supports MaxIOFS 1.11.0 and 1.12.0. Upgrade the module before upgrading MaxIOFS to 1.12. See *Upgrading from 1.0.0*
in the README.

- MaxIOFS 1.12: users are addressed by their ID, which MaxIOFS 1.12 gives new users instead of their name.
- Suspension sets the tenant inactive and changes no user: MaxIOFS 1.11.0 and later stop every user of an inactive
  tenant, and MaxIOFS 1.12 keeps a tenant's last administrator active. *Unsuspend* still reactivates users disabled by
  earlier versions of the module.
- *Test Connection*, *Suspend* and *Terminate* refuse MaxIOFS older than 1.11.0.
- Termination deletes the whole tenant. When MaxIOFS refuses it because of a legal hold or an unexpired COMPLIANCE
  retention, nothing is deleted, the service stays suspended and the module says what to do.
- New product options `RoleAdd` and `RoleRemove`: actions added to or removed from the default role, per product.
- One global role per profile: `<prefix>-console`, `<prefix>-credentials-archive` and `<prefix>-credentials-app`.
  They replace `<prefix>-std`, `<prefix>-cors`, `<prefix>-versions`, `<prefix>-credentials` and `<prefix>-retention`.
- The `console` role covers versioning, CORS, lifecycle, encryption, notifications, inventory and Object Lock on the
  client's own buckets.
- New configurable option `maxiofs_bandwidth`: bandwidth limit of the tenant, in Mbit/s.
- `credentials` offers with a GOVERNANCE or COMPLIANCE retention get a restricted web console: console password,
  *Change Password* and the Console Access widget.
- Synchronisation no longer recreates a missing access key: it reports "S3 access key missing: use Regenerate key".
- Console passwords over 72 bytes are refused before any request.
- Removed: the `maxiofs_cors` and `maxiofs_versioning` configurable options and the `BaseActions` module option.
- New widget translation key `mxs_password_not_set`.
- Tests and a local MaxIOFS lab are part of the repository.

## 1.0.0

First public release.

- `console` and `credentials` product profiles.
- Tenant quotas: storage, buckets, access keys.
- Optional CORS, Versioning and Object Lock (GOVERNANCE, COMPLIANCE, application-managed).
- Full lifecycle: create, change package, synchronise, suspend, unsuspend, terminate.
- Client area widgets: Console Access, S3 Credentials, Dashboard (translatable).
