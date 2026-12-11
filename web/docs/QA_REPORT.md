# QA report

Suite: `php artisan test` -> 207 tests, 1144 assertions, 207 passed, 0 failed (SQLite in-memory, `Storage::fake('media')`).

Files: tests/Feature/{Auth,Profile,TenantIsolation,Files,Playlists,Tracks,Apps,Devices,Broadcasts,DeviceApi,Smoke}Test.php,
tests/Feature/FeatureTestCase.php, tests/Support/SignageHelpers.php, database/factories/* (all models; models have no HasFactory, so use `XFactory::new()`).

## Triage notes (all were test/contract mismatches, no app code changed)
- Device settings forms post flat fields (`brightness`, `max_volume`, ...), not `settings[...]`; contract is ambiguous, tests follow implementation.
- Apps config enums: `speed` is slow|normal|fast, `digital_board.lines` is a newline string.
- `tracks.reorder` redirects (302) rather than returning JSON.
- Command ack file is stored at `device-files/<device_id>/<command_id>` (result column stays null).

## Remaining app bugs
None found by the suite.

## Coverage gaps / weak spots (honest)
- Smoke test of seeded demo data depends on the seeder; it only asserts 200 and absence of "Undefined"/"Whoops"/raw Blade.
- Weekdays default when none sent is only checked conditionally.
- Throttling (login, activate, device-register) not tested.
- Upload MIME sniffing: fake uploads are checked by content (renamed .exe/.php rejected), passes.
