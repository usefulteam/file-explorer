---
name: release
description: Verify, commit pending changes, bump the plugin version (file-explorer.php header + composer.json), create and push a vX.Y.Z git tag, then publish a GitHub release (gh) with an installable zip. Use when the user says "release", "ship it", "cut a release", "tag a release", "bump version", "commit and tag", or "build the release zip".
---

# Release (verify → bump → commit → tag → push)

There is no CI deploy for this plugin. A release is a version bump, a `vX.Y.Z` tag on `main`
pushed to `origin`, and a GitHub release with an installable zip attached.

## Steps

1. **Inspect state**
   - `git status`, `git diff` (and `git diff --staged`) to see what's being released.
   - Make sure you're on `main`. If not, stop and ask the user.
   - Latest tag: `git tag --sort=-creatordate | Select-Object -First 1`.
   - Current version: it lives in **two places**, which must match:
     - `Version:` in the plugin header of `file-explorer.php` (WordPress reads this; `Config::pluginVersion()` returns it)
     - `"version"` in `composer.json`
   - If the two versions differ, or the latest tag doesn't match them, ask the user.
     If there are **no tags yet**, the current version has never been released. Ask whether to tag it as is or bump first.
   - If nothing has changed and there are no unpushed commits, tell the user there's nothing to release.

2. **Verify**: both must pass with zero errors, or stop and report:
   ```powershell
   composer test
   composer analyse
   ```

3. **Pick the version bump** (semver, project is pre-1.0). Decide it yourself, don't ask:
   - Bug fixes, hardening, refactors, docs, small tweaks → **patch** (0.1.0 → 0.1.1)
   - A new endpoint, parameter, filter or other user-visible capability, or a behaviour change API clients will notice → **minor** (0.1.0 → 0.2.0)
   - Major bumps only if the user asks.

4. **Bump the version** in both files with the Edit tool:
   - `file-explorer.php`: ` * Version: X.Y.Z`
   - `composer.json`: `"version": "X.Y.Z"`
   - If the release raises the PHP or WordPress requirement, check that `Requires PHP:` / `Requires at least:`
     in the header, `"php"` in `composer.json` and the README's Requirements all agree.

5. **Commit**: put the version bump in the **same commit** as the changes.
   - Stage only the files that belong to the release. Never stage `vendor/`, `.phpunit.cache/` or `tests/tmp/`.
   - **Subject**: imperative mood, **under 50 characters**, no type prefix (repo convention), describing the change,
     e.g. `Reject symlinked upload destinations`. Don't use "bump version" as the subject
     unless the commit contains nothing else.
   - **Body** (optional, after a blank line): a short bullet list of the notable changes,
     one line each. Don't mention the AI agent or add a co-author. E.g.
     ```
     Reject symlinked upload destinations

     - Resolve the destination before wp_handle_upload()
     - Add regression tests for symlinked directories
     ```
   - Pass multi-line messages with a single-quoted here-string (`git commit -m @'...'@`).
   - If the work spans unrelated changes, use several commits, with the bump in the last one.

6. **Tag**: lightweight tag on the release commit: `git tag vX.Y.Z` (leading `v` required).

7. **Push**: the commit first, then the tag:
   ```powershell
   git push origin main
   git push origin vX.Y.Z
   ```
   Don't use `--force`. If the push is rejected (remote is ahead), run `git pull --rebase origin main`,
   re-run `composer test`, move the tag to the new HEAD (`git tag -f vX.Y.Z`; this is safe because the
   tag hasn't been pushed yet), then push again.

8. **Build the zip** (always, it's attached to the GitHub release). The plugin won't load without `vendor/`, so a
   plain `git archive` isn't installable. Build from the tag in the scratchpad (or a temp dir), never in the repo:
   ```powershell
   $out   = '<scratchpad or temp dir>'
   $stage = Join-Path $out 'stage'
   New-Item -ItemType Directory -Force $stage | Out-Null
   git archive --format=zip --prefix=file-explorer/ -o (Join-Path $out 'src.zip') vX.Y.Z
   Expand-Archive (Join-Path $out 'src.zip') $stage
   composer install --no-dev --optimize-autoloader --no-interaction --working-dir (Join-Path $stage 'file-explorer')
   Compress-Archive (Join-Path $stage 'file-explorer') (Join-Path $out 'file-explorer-X.Y.Z.zip')
   ```
   - `.gitattributes` `export-ignore` already leaves out `.agents/`, `tests/` and dev config.
   - Check the zip: it must contain `file-explorer/file-explorer.php` and `file-explorer/vendor/autoload.php`,
     and must **not** contain `vendor/phpunit`, `vendor/phpstan` or `tests/`.
9. **GitHub release**: `gh` is installed and authenticated. Write the notes to a file in the scratchpad
   (a short summary, then `### Added` / `### Changed` / `### Fixed` bullets for the commits since the previous
   tag, `git log <prevTag>..vX.Y.Z --oneline`; no AI mention), then:
   ```powershell
   gh release create vX.Y.Z (Join-Path $out 'file-explorer-X.Y.Z.zip') --title 'vX.Y.Z' --notes-file <notes.md> --verify-tag
   ```
   Add `--prerelease` only if the user asks. If the release already exists, don't recreate it. Ask first.

10. **Report**: the commit hash and subject, the old version → new version, the tag that was pushed,
    and the GitHub release URL.

## Don'ts

- Don't skip hooks (`--no-verify`) or amend commits that were already pushed.
- Don't re-push or move a tag that already exists on origin. Bump to the next version instead.
- Don't release with failing tests or PHPStan errors, and don't add a baseline to get there.
- Don't commit `vendor/` to make a release installable. Build the zip instead.
