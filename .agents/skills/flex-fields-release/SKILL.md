---
name: flex-fields-release
description: Prepare and verify a release of janczakb/filament-flex-fields, or investigate CI failures tied to a FLEX Fields release. Use for maintainer release work in this repository.
---

# FLEX Fields release verification

1. Start from the current upstream commit in a clean release worktree. Confirm the
   candidate contains only the intended changes. Use the PHP and Node versions in
   `.github/workflows/flex-fields-ci.yml`. Install from the committed lockfiles.
2. Run `composer audit --locked --no-interaction` and `npm audit` before release
   approval, even for CSS-only changes. Advisory data changes independently of
   package code. A successful install or `composer validate` does not replace
   the audits. Update the smallest Composer dependency set that clears the audit
   and rerun it against the resulting lockfile.
3. Rebuild with `npm run build` and review all generated output. Verify the
   sealed distribution, changelog, and archive from the candidate commit.
   Use the workflow's release-acceptance phases and supported version matrix for
   the same commit, including normal, minimum, and historical Composer fixtures.
   For CSS cascade changes run `scripts/compatibility/core-stylesheet-cascade-browser.mjs`
   in Chromium, Firefox, and WebKit through the workflow.
4. For red CI, read the first failed step in each distinct job and retrieve the
   job log if the workflow is still running. In 4.1.2, an audited lockfile and
   the exact Filament 5.9.0 pin failed separately. Keep advisory blocking on for
   supported current resolutions. Use the existing isolated historical path only
   for intentional fixed-version API fixtures with upstream advisories. The
   independent archive install must resolve a current patched release with
   Composer advisory blocking active. Read browser acceptance artifacts when a
   job summary omits the failing interaction or pending request.
5. Verify the exact candidate SHA in CI before creating a stable tag. A public
   candidate branch or PR also needs the separate FLEX Fields publication approval
   in AGENTS.md. If remote CI has yet to validate the candidate, share that status
   before tag approval. After approval and release, confirm GitHub and Packagist
   point to the verified SHA and that packaged assets match.
