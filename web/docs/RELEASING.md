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

The updater fetches the player from the latest release: it prefers `signage-player.apk`, then any `signage-player*.apk`, then the first `.apk`.
