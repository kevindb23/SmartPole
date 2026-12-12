# Signage Player (Android)

Original Kotlin player for the Signage web app. Speaks the protocol in `../web/docs/DEVICE_API.md`.

## What it does
- First run: asks for the server address, registers, shows the 6-digit pairing code, polls `/status` until activated.
- Heartbeat every `poll_seconds` with state, storage, now playing, download progress and applied revision.
- Fetches the manifest, downloads files with resume (`.part`, Range/If-Range), verifies size and sha256, stores them
  under extensionless UUID names in app-private storage with a `.nomedia` file, then applies the manifest.
- Plays all layouts as zones: video/audio (Media3 ExoPlayer), pictures, web zips and URLs, YouTube, widgets
  (scrolling text, clocks, weather via open-meteo.com, digital board). Advertising playlists interrupt loopback
  playlists every `interval_min` minutes with `resume` and `mute_others`. Track and broadcast schedules are evaluated
  on the device in the broadcast timezone, so playback continues offline.
- Starts on boot (see below), keeps the screen on, immersive mode, relaunches after a crash when `auto_restart` is on.
- Handles tasks (play/update/stop/remove all converge to the manifest) and commands
  (`screenshot`, `log`, `refresh`, `reset_broadcast`, `clear_cache`, `restart`) and device settings
  (`start_on_boot`, `auto_restart`, `max_volume`, `brightness`).

## Build
Needs JDK 17 and the Android SDK (platform 35, build-tools 35). Set `sdk.dir` in `local.properties`.

```powershell
$env:JAVA_HOME = "C:\Program Files\Eclipse Adoptium\jdk-17.0.20.8-hotspot"
.\gradlew.bat assembleRelease
```

Output: `app/build/outputs/apk/release/app-release.apk`. The release type is signed with the local debug key so it
installs by sideloading; a real fleet should use its own keystore (keep it, later updates must use the same key).
Copy the APK to `../web/storage/app/player/signage-player.apk` (and `version.json`) for the dashboard download page.

## Use
Enter the server by its LAN address (for example `http://192.168.1.20:8101`); `127.0.0.1` means the device itself.
`10.0.2.2` is the host machine from an Android emulator. Provisioning without a keyboard:

```
adb shell am start -n app.signage.player/.MainActivity --es server_url http://192.168.1.20:8101
```

Menu key (or long-press on a touch screen) opens server settings and Unpair. On Android 10+ use
"Allow start on boot" there once (grants "Display over other apps") so the boot receiver may launch the player.

## Notes
- Cleartext HTTP is allowed so a LAN server works without certificates. Use HTTPS beyond a trusted LAN.
- Redirects are never followed; media URLs are always built from the configured server address, so a manifest
  with a different host name (for example `localhost` behind `APP_URL`) still downloads.

## Default server

The app ships with a built-in server address (`DEFAULT_SERVER_URL`, default `http://126.209.31.171`), so a fresh install goes straight to the pairing code with no setup. Change it at build time with `./gradlew assembleRelease -PserverUrl=https://your-host`. For development, press the Menu key (or long-press the screen) to open the hidden server settings and enter another address.
