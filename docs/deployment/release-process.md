# Release Process

The release process for RoomVox covers version management, build, GitHub release, and App Store upload. For the authoritative per-release checklist see [RELEASE_CHECKLIST.md](https://github.com/nextcloud/RoomVox/blob/main/RELEASE_CHECKLIST.md) in the repository root.

## Versioning

RoomVox follows [Semantic Versioning](https://semver.org/):

- **MAJOR** — breaking API or storage-format changes
- **MINOR** — backwards-compatible features
- **PATCH** — backwards-compatible bug fixes

## Version Synchronization

Two files declare the RoomVox version and **must stay in sync**:

| File | Field |
|---|---|
| `package.json` | `version` |
| `appinfo/info.xml` | `<version>` |

Verify they match before every release:

```bash
grep '"version"' package.json
grep '<version>' appinfo/info.xml
```

## Release Flow

### 1. Prepare

```bash
# Verify versions match
grep version package.json appinfo/info.xml

# Run tests
vendor/bin/phpunit --testsuite unit

# Production build
npm ci
npm run build
```

### 2. Update the CHANGELOG

Add a new section at the top of `CHANGELOG.md` following the existing pattern. Every entry that maps to a GitHub issue should include a markdown link to that issue:

```markdown
## [X.Y.Z] - YYYY-MM-DD - Title

### Added
- **Feature name** ([#NN](https://github.com/nextcloud/RoomVox/issues/NN)): description

### Changed
- Description

### Fixed
- **Bug name** ([#NN](https://github.com/nextcloud/RoomVox/issues/NN)): description

### Security
- Description
```

### 3. Commit and Push

```bash
git add -A
git commit -m "Release vX.Y.Z - [Title]"
git push gitea main
git push github main
```

### 4. Tag and Push the Tag

```bash
git tag -a vX.Y.Z -m "Release vX.Y.Z"
git push gitea vX.Y.Z
git push github vX.Y.Z
```

### 5. Build the Tarball

The tarball's root folder must be `roomvox` (lowercase, no version suffix):

```bash
TEMP_DIR=$(mktemp -d) && \
mkdir -p "$TEMP_DIR/roomvox" && \
cp -r appinfo lib l10n templates css img js vendor "$TEMP_DIR/roomvox/" && \
cp CHANGELOG.md LICENSE README.md "$TEMP_DIR/roomvox/" && \
cd "$TEMP_DIR" && \
tar -czf roomvox-X.Y.Z.tar.gz roomvox && \
mv roomvox-X.Y.Z.tar.gz /path/to/RoomVox/ && \
rm -rf "$TEMP_DIR"
```

**Exclude:** `src/`, `node_modules/`, `.git/`, `*.key`, `*.crt`, `tests/`, `nc-calendar-patch/`, deployment scripts, any sample data.

### 6. Tarball Security Check

Before uploading, verify no sensitive content slipped in:

```bash
# List files for human review
tar -tzf roomvox-X.Y.Z.tar.gz | grep -iE '(internal|credential|\.key|\.env|deploy)'
```

For content scanning, **extract** the tarball and `grep -r` per file extension. Don't pipe `tar -xzf -O` into one big blob — minified bundle bytes can coincidentally match patterns like `password=`.

### 7. Sign the Tarball

```bash
openssl dgst -sha512 -sign roomvox.key roomvox-X.Y.Z.tar.gz | openssl base64 -A > roomvox-X.Y.Z.sig
```

The signature must be base64-encoded with no newlines. Verify with `wc -c roomvox-X.Y.Z.sig`.

### 8. Create the GitHub Release

```bash
gh release create vX.Y.Z roomvox-X.Y.Z.tar.gz \
  --repo nextcloud/RoomVox \
  --title "vX.Y.Z - [Title]" \
  --notes "$(sed -n '/^## \[X.Y.Z\]/,/^## \[/p' CHANGELOG.md | head -n -1)"
```

The resulting download URL:

```
https://github.com/nextcloud/RoomVox/releases/download/vX.Y.Z/roomvox-X.Y.Z.tar.gz
```

### 9. Submit to the App Store

See [App Store Submission](app-store-submission.md) for the full flow. TL;DR — try the API first, fall back to the web UI if the token returns HTTP 403.

```bash
TOKEN=$(tr -d '[:space:]' < /path/to/appstore-api-token.txt)
SIG=$(cat roomvox-X.Y.Z.sig)

curl -s -w "\nHTTP %{http_code}\n" -X POST \
  -H "Authorization: Token $TOKEN" \
  -H "Content-Type: application/json" \
  -d "{\"download\":\"https://github.com/nextcloud/RoomVox/releases/download/vX.Y.Z/roomvox-X.Y.Z.tar.gz\",\"signature\":\"$SIG\",\"nightly\":false}" \
  https://apps.nextcloud.com/api/v1/apps/releases
```

### 10. Post-Release Verification

- Install the app from the App Store on a test server (wait for it to appear after approval)
- Verify the version is displayed correctly in **Settings → Apps**
- Run the smoke test:
  1. `Settings → Administration → RoomVox` renders without errors
  2. `Settings → Personal → RoomVox` (3 tabs: My Rooms, Approvals, Bookings) renders
  3. Booking via NC Calendar with a room → room calendar receives the event
  4. iCal feed `/apps/roomvox/api/v1/rooms/{id}/calendar.ics` returns a valid VCALENDAR
  5. Notification mails (accept/decline/cancel) deliver correctly
- Sync all git remotes
- Make a release announcement if it's a major version

## Translations

RoomVox ships in English (source), Dutch, German, and French. It is moving to VoxCloud's Weblate, and until it has moved its translations are **frozen**: `l10n/<lang>.js|json` and `translationfiles/<lang>/roomvox.po` do not change, not by hand and not by script. Source strings may change, and so may the POT and the manifests `l10n/.source-*.json` that follow from them.

At a release:

- Do not pull translations, do not bring translations over from the GitHub repository, do not edit the translations in `l10n/` or `translationfiles/<lang>/`, and do not run `scripts/json-to-po.js` or `scripts/generate-l10n-js.js`. Translations that Nextcloud's bot may still commit on GitHub stay there; the move picks them up.
- The source-string guard (`scripts/check-l10n-sync.js`) still runs before every `npm run build` and in CI. When it fails on a new or changed string, run `npm run pot` and commit `translationfiles/templates/roomvox.pot` with the manifests `l10n/.source-strings.json` and `l10n/.source-count.json`. Ignore only the Transifex wording and the `git push github main` in the fix it prints: GitHub only gets a release, through `push-to-github.sh`.
- New and changed strings ship in English and are translated after the move. Say so in the release notes when a visible part of the interface is affected.

## Raising the Nextcloud ceiling

Both majors since 1.1.x followed the same route, and it is the one to repeat:

1. Audit against a **running** instance of the new major, not against release notes — resolve every `OCP\` symbol the app imports, load every class (a class that no longer fully implements a widened OCP interface turns abstract and fatals), install and enable, and check the log.
2. Write the audit up under `docs/architecture/`, so the version range has a traceable reason.
3. Bump `info.xml` `max-version`, and the version in both `package.json` and `appinfo/info.xml`.
4. Add a CHANGELOG entry, then smoke-test on the matching test server before release.

Done so far: NC 34 in 1.2.0 ([audit](../architecture/nc34-compatibility.md)) and NC 35 in 1.5.0 ([audit](../architecture/nc35-compatibility.md)). Neither needed an API-surface change; in both cases the declared ceiling was the only thing blocking installation.

## Lessons Learned

These are real incidents — keep them in mind for future releases:

### API Token Expires Silently

The Nextcloud App Store API token at `appstore-api-token.txt` has expired without notification in the past. The release returns HTTP 403 from the API route. **Always have the web-UI route ready** as a fallback. See [App Store Submission → Refreshing the API Token](app-store-submission.md#refreshing-the-api-token).

### Tarball Content Scans Can False-Positive

The "sensitive content" grep `(password=|api_key=|...)` matches webpack-minified bundle bytes coincidentally. **Extract the tarball first**, then `grep -r` per text-file extension. Don't pipe `tar -xzf -O` into one big binary blob.

### `apps.nextcloud.com/api/v1/apps.json` Redirects

The cert-verification endpoint now redirects to `garm2.nextcloud.com`. Use `curl -sL` (follow redirects) for the signing-key vs. App Store cert MD5 comparison — without `-L`, the comparison silently fails on empty input.

### Tarball Root Folder Naming

Must be `roomvox` (lowercase, no version suffix). Get it wrong and the App Store install fails with `App not found in archive`.

## Quick Commands Reference

```bash
# Unit tests
vendor/bin/phpunit --testsuite unit

# Single test
vendor/bin/phpunit tests/Unit/Service/RoomServiceTest.php

# Production build
npm ci
npm run build

# Security audit
npm audit

# Verify versions match
grep version package.json appinfo/info.xml
```

## See Also

- [RELEASE_CHECKLIST.md](https://github.com/nextcloud/RoomVox/blob/main/RELEASE_CHECKLIST.md) — authoritative per-release checklist
- [App Store Submission](app-store-submission.md) — submission details
- [Installation](installation.md) — installing RoomVox
- [NC 34 Compatibility](../architecture/nc34-compatibility.md) — version audit
