---
name: riders-test-reuse
description: Choose focused verification for Riders Locator changes, reuse prior passing checks and avoid duplicate tests or verbose logs. Use when planning, writing, running or reviewing server, mobile or deployment tests.
---

# Reuse verified coverage

- Identify the affected behavior and its callers. Search relevant test names and assertions first. Extend a case or data provider only for a missing outcome. A working manual example alone does not prove regression coverage.
- For prose-only changes check affected links or formatting. For skill edits validate the skill. Skip unrelated app suites.
- Reuse a pass only when evidence identifies the command, covered cases, revision including relevant uncommitted changes, environment and successful result. Compare relevant implementation, tests, dependencies, configuration, schema, fixtures and build since that run. A matching HEAD alone is insufficient. If uncertain, run the smallest affected checks. A broader pass covers included cases that actually ran.
- In server/ verify disposable database isolation before any database test. Stop if uncertain. Use php artisan test --filter=MethodName with an actual matching method and confirm a nonzero test count. SQLite cannot establish MySQL locking behavior. Skipped, flaky, partial and empty runs are not passes. Device evidence must match platform, build and scenario.
- After a fix rerun affected failures and dependent cases. Widen coverage for shared changes. Honor explicit rerun requests, required CI, release, security, concurrency and signed-device gates. Never disable tests or change CI to save tokens.
- Keep one short evidence line in the task summary or existing gate record per distinct run. Include scope, revision or working changes, environment, command, counts and status (fresh, reused with source, or pending). Show only relevant failure excerpts, preserve exit status and omit secrets and coordinates. Avoid rereading full logs.
