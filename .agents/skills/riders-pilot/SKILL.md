---
name: riders-pilot
description: Plan or assess SDD Riders Locator milestone readiness, signed-build release checks, and the 20-member field pilot, including latency, battery, and privacy evidence.
---

# SDD Riders Locator pilot delivery

Use the [product milestones and acceptance criteria](../../../PLAN.md#build-and-pilot) and [design verification plan](../../../DESIGN.md#build-order-and-acceptance). When preparing a milestone or reviewing scope, read the [readiness decisions](references/readiness.md).

1. Check the evidence for each applicable milestone. Milestone 1 needs signed-device proof of locked-screen uploads during guidance, verified retention and restart behavior, and a recorded uploader and mode decision. Milestones 2 and 3 add MySQL integration results and device evidence for private rides, recovery, pins, and guidance. Before pilot distribution, confirm the signed builds pass the core flows and location permission checks. Before expansion, complete the 20-member field acceptance and measurements.
2. Run one room with up to 20 members including the leader for routine checks, and use all 20 places for the field acceptance run. Record build and OS versions, approved mode, cadence, route and coverage conditions. Include the missed turn, regroup, tile failure, coverage loss, and restart cases. A simulator or API test can support diagnosis. Device behavior needs signed physical-phone evidence.
3. Measure latency on both platforms in healthy mobile coverage with the observer's ride map or guidance visible. Correlate capture, accepted write, and render using aligned clocks and run-scoped identifiers. Exclude duplicate acknowledgments from the accepted-write denominator. Count each accepted fix as a miss unless that fix or a newer one from the same member and generation renders within five seconds. The goal is at least 95% within five seconds. Compute capture-to-display p95 for rendered fresh fixes against the 15-second target and report rejects, interrupted sharing, and missing renders alongside it. Exercise outage and recovery separately.
4. Measure battery on each selected phone for one unplugged hour per scenario. The initial budgets are 10 percentage points for locked-screen sharing and 20 for screen-on guidance plus sharing. Use representative coverage and brightness. Record any prototype-based threshold revisions before field testing.
5. Review [deployment and privacy](../../../DESIGN.md#deployment-and-privacy) for the release under test. Check HTTPS, restricted keys, scheduled cleanup and expiry enforcement without the job, backup retention, merged permissions, and disclosures. Keep precise coordinates, tokens, and invite codes out of telemetry and test reports.

Report pass, fail, or pending for each criterion with its build, observed evidence, and any blocker. Keep rollout or expansion decisions tied to the corresponding gate.
