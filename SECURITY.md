# Security policy

## Supported versions

| Version | Supported |
|---|---|
| Latest release | Yes |
| Any earlier release | No |

The module requires MaxIOFS 1.12.0 or later. Security fixes only go into a new release: upgrade to the latest one.

## Reporting a vulnerability

Do not open a public issue. Report the problem privately with **Report a vulnerability** on the repository's
[Security tab](https://github.com/lberrezoug/hostbill-maxiofs-module/security/advisories/new).

Test only on your own HostBill and MaxIOFS installations. Never send real data, passwords, access keys or log lines
that contain them.

Please include:

- the versions of the module, HostBill and MaxIOFS;
- the steps to reproduce the problem on a test installation;
- what an attacker gains, and what access or account they need.

## What happens next

1. The report is reproduced and answered privately.
2. The fix is written with a test that fails without it.
3. The fix ships in a new release and is listed in the [CHANGELOG](CHANGELOG.md).
4. A security advisory is published, crediting the reporter unless they prefer not to be named.

Details stay private until the release is out.

## What is checked before each release

- Unit tests of the whole module.
- Integration tests and a permission matrix against a MaxIOFS test instance: every action a client is allowed must
  succeed, and every other action must be refused.
- A secret scan of the whole repository history.
- A dependency audit of the development tools (the module itself has no runtime dependency).

## Scope

This policy covers this module only. Report a problem in MaxIOFS itself through the
[MaxIOFS security policy](https://github.com/MaxIOFS/MaxIOFS/security), and a problem in HostBill to HostBill.
