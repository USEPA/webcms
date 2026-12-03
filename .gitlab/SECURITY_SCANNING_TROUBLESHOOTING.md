# GitLab Security Scanning Troubleshooting

## Source of Truth

The application pipeline includes the installed GitLab server's SAST, dependency
scanning and Secret Detection templates. Their concrete jobs, exclusions and
supported analyzers depend on the server version and configuration. Local YAML
parsing cannot validate these includes; use the server's merged CI lint before
rollout and after server/template upgrades.

## Configuration-Only Parents Versus Executable Jobs

Some template versions expose configuration-only parents such as sast and
dependency_scanning. Overriding their rules can accidentally schedule placeholder
scripts that deliberately fail with a configuration-only-job message. Use those
parents for shared variables/stage overrides and put rules on actual analyzers.

Secret Detection commonly uses the executable name secret_detection (underscore),
not secret-detection (hyphen). A misspelled rules-only override creates a new
invalid job instead of inheriting a template script. Verify the exact installed
job definition before editing; do not assume every template job is a placeholder.

## Current Local Rules

- semgrep-sast and gemnasium-dependency_scanning are locally scoped to staging.
- The three Prisma image jobs are scoped to staging, not release tags.
- secret_detection overrides its stage only and keeps its template rules.
- With RELEASES_ENABLED=true, the named Semgrep/Gemnasium/Prisma execution jobs
  must succeed before candidate capture. Outside that mode Prisma is advisory.
- Candidate approval still requires findings/Secret Detection review and QA.
  Job success is not a statement that a particular vulnerability threshold or
  complete vendor-directory scan was enforced.

## Debugging Order

1. Parse YAML locally to find syntax/shape errors.
2. Use server-side merged CI lint for the real branch/tag, variables and includes.
3. Confirm each analyzer name exists, has an executable script and a declared stage.
4. Check release-mode rules and mandatory needs for absent/skipped/failed jobs.
5. Review scanner reports, exclusions and findings policy separately from job status.
6. Only after CI validation succeeds investigate runner/scanner runtime failures.
   Avoid credential/debug dumps in shared job logs; never post tokens in reports.

Do not copy historical template examples as universal facts. If the installed
server removed or renamed an analyzer, update both its rules and release candidate
needs, rerun local contract tests, and validate the merged pipeline on that server.

References: https://docs.gitlab.com/ci/yaml/ and
https://docs.gitlab.com/ci/jobs/job_control/.
