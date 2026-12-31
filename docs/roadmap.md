# Product roadmap

## Delivered foundation

| Milestone | Outcome | Status |
|---|---|---|
| M0 | Secure SDD/IDD foundation, quality gates, portable WordPress container environment | Merged |
| M1 | Administrator-only runtime diagnostics | Merged |
| M2 | Bounded post discovery and local redacted audit receipts | Merged |
| M3 | Per-post authorized, bounded plain-text reading | Merged |
| M4 | Safe draft creation and optimistic-concurrency draft updates | Merged |
| M5 | Approval-gated publish, schedule, trash, and restore for exact posts | Merged |
| M6 | Bounded site-structure discovery and idempotent category/tag seeding | Merged |
| M7 | Governed read-only extension SDK and policy manifests | Merged |
| M8 | Client interoperability and transport hardening | Merged |
| M9 | Production installation and operator onboarding | Merged |

## Current capability plan

| Milestone | Larger capability bundle | Primary user value | Security exit gate |
|---|---|---|---|
| M10 | Bounded theme-context discovery | Safe active-theme, template, template-part, and pattern awareness before development recommendations | Merged |
| M11 | Bounded page discovery and read | Safe page planning context before any page authoring | Merged |
| M12 | Safe page drafting | Create and revise page drafts after page discovery | Merged |
| M13 | Approval-gated theme management | Install, update, activate, and recover an exact theme safely | Merged; local one-time admin approval; installed, WordPress.org, or local ZIP source; exact action/state binding; health-checked rollback |
| M14 | Custom-theme ZIP updates | Update an installed custom theme from a scanned local ZIP | Merged; exact approval binding, verified file recovery, and active-frontend health checks |

## Definition of done

An approved milestone is complete only when its implementation, automated tests,
documentation, CI remediation, and PR readiness are complete in the existing
branch and draft PR. The authoritative execution protocol is
[`AGENTS.md`](../AGENTS.md); required user manual acceptance and explicit merge
approval remain mandatory gates.

## Delivery rules

Each milestone remains one pull request and one independently releasable capability bundle. A milestone may contain multiple related tools only when they share one authorization model, effect class, threat boundary, and acceptance environment.

No milestone expands to generic REST forwarding, arbitrary database/filesystem access, shell/PHP execution, telemetry, a required relay, or unauthenticated production access.

## Current position

Kiln has delivered M0–M14. M13 added approval-gated theme installation, update, activation and rollback in PR #14. M14 added exact custom-theme ZIP updates and verified recovery in PR #16. The packaged installation rehearsal for a hardened profile is in PR #15. The next feature milestone has not been selected.