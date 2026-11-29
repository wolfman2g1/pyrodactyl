# 5.0.6-jovian.1: native docker3 proof

**PASS**, captured 2026-11-29 03:52:28 UTC. Rehearsed source:
`e2ae87ff064a6afff7e986f7e972328467eaae35`, directly descended from
`v5.0.6-php8.4.28` (`cd184b428c5703fdc63bc5bfa714873158603882`).
The evidence commit changes documentation only; the three application files
and PHPUnit tests remain identical to the rehearsed source.

Run: `bash scripts/jovian-proof/remote.sh` after claiming the actual docker3
staging flock on Games #1169. The lock covered fresh up, real Games browser
purchase/provision, panel/customer journeys and teardown. Payment/provider
services were the existing E2E fakes; panel, MariaDB, Elytra, Paper, backup
repository and restore were real and disposable. Games harness source was
`17716465cb8133b273fe6da43630c98c44a1a4a3`.

| Real journey/check | Result | Evidence |
| --- | --- | --- |
| Admin login, separate non-admin customer login | PASS | [Admin](hidden-admin.png), [browser record](hidden-browser.json) |
| Customer stop/start, authenticated websocket and fresh Paper readiness | PASS; hidden leg 39.436 s | [Stopped](hidden-stopped.png), [ready](hidden-console-ready.png), [record](hidden-browser.json) |
| Non-viewable, non-editable synthetic variable reaches daemon invocation, container startup and live JVM | PASS; actual override in JVM, no masked execution value | [Configuration](configuration.json), [runtime](elytra-runtime.json) |
| Customer processed invocation stays masked; hidden value/variable/input absent from client API/UI | PASS | [Startup](hidden-startup-masked.png), [record](hidden-browser.json) |
| Customer creates a real backup in the UI | PASS; backup leg 18.224 s | [Completed backup](backup-completed.png), [record](backup-browser.json) |
| Customer password-confirmed restore, actual job completed, original bytes restored and later bytes absent | PASS; restore leg 15.448 s, observed completion after 3.257 s | [Confirmation](restore-confirm.png), [after restore](restore-completed.png), [file manager](restore-restored-file.png), [record](restore-browser.json) |
| Late running and pending updates through actual service entry point | PASS; entire completed job row unchanged | [Late-update record](late-update.json) |
| Customer still sees completed job after those updates | PASS; 3.186 s | [Customer screen](after-late-still-completed.png), [record](after-late-browser.json) |
| Teardown and final private-artifact cleanup | PASS | [Cleanup](cleanup.json) |

The test-file change between backup and restore uses a narrowly scoped staging
fixture, not claimed UI editing. Backup and password-confirmed restore are
actual browser clicks; scoped client reads verify the real job status and bytes.
Late progress callbacks are deliberate injections, not a claim that a natural
race occurred. Native screenshots are unedited, with passwords, console/editor
contents and private host addresses masked **at capture**. No raw logs, tokens,
credentials, cookies or complete daemon configurations are published.

[Provenance](provenance.json) records the local-only candidate image ID, three
live application-file SHA256s, PHP-FPM 8.4.28 and upload progress Off. The image
uses the immutable public patched-PHP image plus exactly those three application
files; upstream assets/dependencies are unchanged. The UI's inherited `canary`
version label does not identify a different source/image. This is not a claim
that a future complete release image has been built or published.

## PHPUnit

The isolated regression workflow at e2ae87ff is [green](https://github.com/wolfman2g1/pyrodactyl/actions/runs/46209490687):
**14 cases, 44 assertions**. It exercises the actual daemon/client transformer
paths (default/override/empty/zero) and both permitted and refused job updates.
Deliberate old-behavior mutations previously failed six startup cases and four
terminal-guard cases. The unchanged upstream full unit suite has the same five
errors and one failure on base and branch; it is not claimed green.

Earlier incomplete attempts remain under [attempts/](attempts/) with their FAIL
records. They are superseded by this complete run, not relabelled PASS.

## Owner-only visibility follow-up

The [recorded 16 workaround rows](https://github.com/Jovian-Games/jovian-games/issues/1169#issuecomment-7139215373)
are candidates the owner may choose to hide again **after a reviewed release**:

| Egg | Variables (variable IDs) |
| --- | --- |
| Valheim 42 | STOP (362), CONSOLE_FILTER (371) |
| Valheim BepINex 27 | CONSOLE_FILTER (185), STOP (188) |
| Valheim Plus Mod 26 | CONSOLE_FILTER (165), STOP (172) |
| Core Keeper 37 | DISPLAY_WIDTH (295), DISPLAY_HEIGHT (296), DISPLAY_DEPTH (297) |
| Core Keeper 46 | DISPLAY_WIDTH (402), DISPLAY_HEIGHT (403), DISPLAY_DEPTH (404) |
| Team Fortress 2 56 | SRCDS_GAME (518) |
| Team Fortress 2 57 | SRCDS_GAME (529) |
| SCUM 41 | QUERY_PORT (351) |
| Unturned 54 | SRV_ID (501) |

This is the recorded workaround inventory, not a fresh production flag audit.
No flags were changed. Eco SLG_PW was not one of those 16; it retains its separate
owner decision. No image, tag or release was published; no production access.

Cleanup: zero containers; generated env/state removed; this run's private source,
logs, credentials and local candidate image removed. Prior closed proof diagnostics
also removed. Shared staging source snapshot and reusable image caches retained;
other tasks' resources untouched. RELEASED posted on Games #1169.
