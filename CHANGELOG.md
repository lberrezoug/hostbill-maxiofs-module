# Changelog

All notable changes are listed here, newest first. Versions follow [Semantic Versioning](https://semver.org/).
Each version is also published as a GitHub release with its archives and checksums.

## Unreleased

- One global role per profile: `<prefix>-console`, `<prefix>-credentials-archive` and `<prefix>-credentials-app`.
  They replace `<prefix>-std`, `<prefix>-cors`, `<prefix>-versions`, `<prefix>-credentials` and `<prefix>-retention`,
  which can be deleted once no user holds them.
- The `console` role covers versioning, CORS, lifecycle, encryption, notifications, inventory and Object Lock on the
  client's own buckets.
- New configurable option `maxiofs_bandwidth`: bandwidth limit of the tenant, in Mbit/s.
- `credentials` offers with a GOVERNANCE or COMPLIANCE retention get a restricted web console: console password,
  *Change Password* and the Console Access widget.
- Synchronisation no longer recreates a missing access key: it reports "S3 access key missing: use Regenerate key".
- Removed: the `maxiofs_cors` and `maxiofs_versioning` configurable options and the `BaseActions` module option.
- Termination deletes the whole tenant; MaxIOFS refuses it while a legal hold or an unexpired COMPLIANCE retention
  remains, and the service stays suspended.
- New widget translation key `mxs_password_not_set`.
- Requires MaxIOFS 1.11.0.

## 1.0.0

First public release.

- `console` and `credentials` product profiles.
- Tenant quotas: storage, buckets, access keys.
- Optional CORS, Versioning and Object Lock (GOVERNANCE, COMPLIANCE, application-managed).
- Full lifecycle: create, change package, synchronise, suspend, unsuspend, terminate.
- Client area widgets: Console Access, S3 Credentials, Dashboard (translatable).
