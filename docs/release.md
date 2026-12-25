# Release Process (for maintainers)

This document is for people who cut releases of nextcloud-safe-html-viewer.

> **Always run the 公開前チェックリスト from CLAUDE.md (and at the top of plan_*.md) before any commit or release.**

## Prerequisites

- Clean working tree
- `npm ci && npm run build` succeeds and `js/main.js` is up to date
- `php -l lib/**/*.php appinfo/*.php` passes
- All tests green
- No private strings in the tree (use the rg check from the checklist)

## Steps

1. Update version in:
   - `appinfo/info.xml`
   - `package.json` and `package-lock.json`
     (`npm version X.Y.Z --no-git-tag-version` updates both)
   - `CHANGELOG.md` (add new section)

2. Commit the version bump as `chore(release): vX.Y.Z`

3. Tag: `git tag -a vX.Y.Z -m "vX.Y.Z"`

4. Push: `git push && git push --tags`

5. GitHub Actions (`.github/workflows/release.yml`) runs on the tag push in
   three jobs:
   - `build` (no secrets, read-only, no Node): checks that the tag commit is on
     `main` and that the tag matches the version in `appinfo/info.xml`, and packs the tracked tree with `git archive`, so the shipped
     `js/main.js` is exactly the committed one.
   - `bundle` (no secrets, read-only): rebuilds `js/main.js` from the tag commit
     and compares it byte for byte with the committed bundle. Nothing it
     produces is used by the release; if it fails, nothing is published.
   - `publish` (the `release` environment, starts after both): approve it in
     the run page ("Review deployments"). It checks the tarball digest from
     `build`, creates the GitHub Release with `safe_html_viewer-vX.Y.Z.tar.gz`
     attached, and — if the App Store secrets are configured (see below) —
     signs that same local tarball and registers the release with the Nextcloud
     App Store. Without the secrets that step is skipped and only the GitHub
     Release is produced.

   Every action in the workflow is pinned to a commit SHA (Dependabot keeps the
   pins current) and `scripts/release-workflow.test.mjs` checks the layout.

6. If `publish` fails after the GitHub Release was created (for example a
   temporary App Store error), use "Re-run failed jobs" on the same run within
   a day (the tarball artifact is kept for one day). The re-run reuses the
   existing release when its asset is byte-identical to the verified tarball,
   attaches the tarball if the asset is missing, and stops if a different file
   is attached. After a day (also when `publish` was not approved in time), use
   "Re-run all jobs": it packs the tarball again and goes on only if there is no
   release yet or its asset is byte-identical. If it stops for a different file,
   release the next version: immutable releases are enabled in this repository,
   so a published asset can be neither deleted nor replaced.

## Nextcloud App Store

### One-time setup (manual — only the app owner can do this)

1. Log in to https://apps.nextcloud.com with your GitHub account and make your
   email address public on your GitHub profile.
2. Generate a signing key + CSR. Keep the `.key` secret and never commit it:
   ```sh
   mkdir -p ~/.nextcloud/certificates
   openssl req -nodes -newkey rsa:4096 \
     -keyout ~/.nextcloud/certificates/safe_html_viewer.key \
     -out ~/.nextcloud/certificates/safe_html_viewer.csr \
     -subj "/CN=safe_html_viewer"
   ```
3. Submit the `.csr` as a pull request to
   https://github.com/nextcloud/app-certificate-requests and wait for it to be
   signed/merged. You will receive `safe_html_viewer.crt`.
4. Register as the app owner at https://apps.nextcloud.com — paste the `.crt`
   contents and the app-id signature:
   ```sh
   echo -n "safe_html_viewer" \
     | openssl dgst -sha512 -sign ~/.nextcloud/certificates/safe_html_viewer.key \
     | openssl base64
   ```
5. Create an App Store token at https://apps.nextcloud.com/account/token.
6. Add these secrets to the `release` environment (Settings -> Environments ->
   release), not as repository secrets. The environment accepts only `v*` tags
   and waits for the owner's approval, so a workflow on any other branch cannot
   read them:
   - `APPSTORE_TOKEN` — the token from step 5
   - `APP_PRIVATE_KEY` — the full contents of `safe_html_viewer.key`

   Keep no repository-level secret with either name: a repository secret is
   readable by any workflow, without the environment's approval. Check with
   `gh secret list` (should list neither) and `gh secret list --env release`
   (should list both).

### Per release

With the secrets in place, pushing a `vX.Y.Z` tag publishes to the App Store
automatically. Listing metadata (App ID `safe_html_viewer`, license
AGPL-3.0-or-later, summary/description, screenshot URL) comes from
`appinfo/info.xml`. The screenshots it links to are in `screenshots/`.

If you prefer a manual submission, build the tarball, then go to
https://apps.nextcloud.com/developer/apps and upload it there with the same
metadata (fictional screenshots only).

## App Store notes

- This app is published as free OSS core.
- Paid support, policy packs, or Pro features are handled **outside** the App Store (website, email, etc.).
- Never put customer-specific strings into the App Store description.

## Post release

- Announce on the usual channels (if any).
- Update the "latest" pointers if needed.

See also the internal plan file for historical context.
