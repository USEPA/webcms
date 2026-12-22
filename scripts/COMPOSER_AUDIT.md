# Comparing dependency scans

I run the following in `services/drupal` on development and again on the
candidate with the same Composer version and advisory sources. I save each
report outside the checkout, changing the filename for the candidate.

```sh
composer audit --locked --format=json > "$HOME/development-audit.json"
php ../../scripts/compare-composer-audits.php "$HOME/development-audit.json" "$HOME/candidate-audit.json"
```

I preserve the original audit exit status and inspect stderr for repository
errors. I repeat with `--no-dev` for production exposure. I keep the original
scans mandatory. This comparison covers reported advisories and abandoned
packages only. I check ignored advisories, other ecosystems and GitHub alerts
separately. I never treat an unchanged count as security clearance.

The comparison returns 1 for any remaining finding, 2 for an invalid report
and 0 for an empty candidate. I use `composer why` and `composer prohibits`
to identify the dependency owner and compatible fixes. I give the platform
team the blocked package list for a separate upgrade review and rerun both
scans after remediation. I verify removed IDs against the installed versions.
