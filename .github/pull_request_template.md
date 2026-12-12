<!--
Complete every section and write "N/A" when one does not apply.
Keep the title and this description in English.
Title: imperative mood, no trailing period, 72 characters at most.
-->

## Summary

<!-- What this pull request changes and why, in two or three sentences. Reference the related issue. -->

## Type of change

- [ ] Feature
- [ ] Bug fix
- [ ] Security fix
- [ ] Refactoring (no functional change)
- [ ] Documentation or translations
- [ ] Tests or tooling
- [ ] Release

## Changes

<!-- The notable changes by area. Summarise them; do not restate the diff. -->

-

## Security and data impact

<!-- Tick every item this pull request touches. Any tick calls for a security review before merging. -->

- [ ] Roles and permissions granted to clients
- [ ] Deletion of tenants, buckets, objects, users or keys
- [ ] Secrets (passwords, keys) in HostBill, logs or messages
- [ ] Customer data sent to MaxIOFS (names, e-mails)
- [ ] None of the above

<!-- The risks considered, the mitigations in place and any residual risk. -->

## Compatibility

- MaxIOFS versions tested:
- HostBill build tested:
- PHP version:
- [ ] Existing services keep working without manual action
- [ ] Manual steps needed after the update (listed under Upgrade notes)

## Tests

- [ ] Unit tests: `bin/php vendor/bin/phpunit --testsuite unit`
- [ ] Integration tests against the local lab
- [ ] Lab permission matrix (`bin/php-docker tests/lab-matrix.php`)
- [ ] Manual check on a HostBill test instance

<!-- Paste the result lines (counts, failures). -->

## Upgrade notes

<!-- What an administrator does when updating: options, roles, widgets, translation keys. "N/A" if nothing. -->

- [ ] CHANGELOG.md updated
- [ ] README.md updated
