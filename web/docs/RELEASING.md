# Releasing

The installed version of the web app is the single line in `web/VERSION`. The System update page compares it with the latest GitHub release, so it must equal the release tag without the `v`. **Android-only releases must bump `web/VERSION` too**, otherwise the server shows "Update available" forever.

## Release checklist

1. Bump `web/VERSION` to the new version (for example `1.2.9` for tag `v1.2.9`).
2. Run the tests: `php artisan test` (a test fails if `VERSION` and the tag at HEAD differ).
3. Put the player APK somewhere outside the repo, named exactly `signage-player.apk`.
4. Run the release check: `php artisan signage:release-check v1.2.9 --apk=/path/to/signage-player.apk` (checks VERSION, the APK name and a clean working tree; exits non-zero with a message when something is wrong).
5. Commit, then push `main` (plain push, never force).
6. Tag and push the tag: `git tag -a v1.2.9 -m "1WAN Signage v1.2.9"` and `git push origin refs/tags/v1.2.9`.
7. Publish the release with the asset named exactly `signage-player.apk`: `gh release create v1.2.9 /path/to/signage-player.apk --title "1WAN Signage v1.2.9" --notes-file notes.md --verify-tag`.
8. Confirm: the release lists `signage-player.apk`, and `gh api repos/OWNER/REPO/releases/latest --jq .tag_name` prints the new tag.

## Safeguards against a wrong version file

v1.3.5 was a player-only release that kept `web/VERSION` at 1.3.4. Servers updated to it and still showed 1.3.4, offering the same update again. Several layers now stop that:

- **Every release bumps `web/VERSION`, player-only ones too**, and runs `signage:release-check` (step 4). The check ignores uncommitted edits under `player-android/`.
- **Pre-push hook**: `scripts/hooks/pre-push` refuses to push a `v*` tag when `web/VERSION` in the tagged commit differs. Enable it once per clone with `git config core.hooksPath scripts/hooks` or `php artisan signage:install-hooks`.
- **GitHub Actions** (`.github/workflows/release-check.yml`): on a tag push and on a published release it fails when `web/VERSION` differs from the tag, and when the release has no `signage-player.apk`.
- **System update page and `signage:update`**: before enabling Update they read `web/VERSION` at the release tag from GitHub. If it differs from the tag, the page says the release is broken and Update stays disabled (if the file cannot be read, nothing is blocked).
- **The updater itself** compares `web/VERSION` with the tag right after the checkout. On a mismatch it stops before composer and migrations, restores the previous version and brings the site back up.

The updater fetches the player from the latest release: it prefers `signage-player.apk`, then any `signage-player*.apk`, then the first `.apk`.
