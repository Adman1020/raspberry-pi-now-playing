# Handoff: now-playing screen debugging (state as of 2026-12-15)

Written so a new session can pick up. No secrets in here. Read `PI.md` first for the architecture.

**Update 2026-12-27:** listening history moved from ListenBrainz to EverPlayed (self-hosted, `http://192.168.0.60:8484`);
all ListenBrainz code is gone. Notes below that mention ListenBrainz are history. `PI.md` describes the current setup.

**2026-12-30:** the runner's LAN IP is now 192.168.0.56, so the Pi refuses its key (the `authorized_keys` entry has
`from="192.168.0.54"`). The user has to update that entry on the Pi, ideally with a DHCP reservation for the runner.

## Where the code is
- Branch `claude/holding-screen-not-loading-czbkia` has everything below. **`main` is at `06620b3`** (the first
  three fixes only). Pushing to `main` was blocked for the later commits; the user must approve that.
- 2026-12-15: everything is on `main` and the Pi (`/var/www/html`) runs `main`.

| Commit | What |
|---|---|
| 92d4007 (on main) | api.php always returns JSON; config.local.php optional; errors shown at bottom of screen |
| 06620b3 (on main) | Reuse last Spotify artwork when Spotify is rate-limited; ListenBrainz release MBID cover art; poll 8s while playing |
| 57925f7 (branch only) | Server-side cache of Spotify now-playing (max 1 call/20s, or until track end); recently-played every 60s |
| next commit (branch only) | Never cache null results; surface "using stale data" errors; error if listen-count is null |

## Problems found and their causes
1. **Blank screen**: Apache's PHP could not load extensions (`curl.so ... undefined symbol`), so no outside calls worked.
   Fixed on the Pi by reinstalling `libapache2-mod-php8.4 php8.4-*` and restarting Apache. If it recurs, check
   `sudo tail /var/log/apache2/error.log` and `apt policy libapache2-mod-php8.4 php8.4-curl`.
2. **Spotify rate limit**: Spotify gave a ~16h `Retry-After` at 23:08 (Pi time) on 2026-12-14. Backoff file
   `/var/lib/nowplaying/spotify-backoff.json` had `until` = 1797344379 (about 14:19 Pi time, 2026-12-15). While blocked, the
   page falls back to ListenBrainz "playing now" (artwork only if it is the same track as the last Spotify one).
   Root cause of getting limited is unconfirmed (dev-mode quota, earlier broken polling, or something else using the same app).
3. **Scrobble count shows a dash**: a `null` from ListenBrainz was cached and then served as "stale" for 5 min at a time.
   With the cache cleared, Apache returns the right count (68k+). The newest branch commit fixes the caching behaviour.
   Not yet deployed to the Pi.
4. **Top albums empty**: ListenBrainz returns 204 (stats not calculated yet). Nothing to fix on our side; it fills in when they compute it.
5. Gotcha: `sudo rm /var/lib/nowplaying/cache-*.json` does nothing (the glob expands as `pi`, who cannot read the dir). Use
   `sudo sh -c 'rm -f /var/lib/nowplaying/cache-*.json'`.

## Built 2026-12-15: now playing via Home Assistant (see PI.md, "Now playing via Home Assistant")
Deployed: Pi on `claude/serene-bardeen-melhd7`, service + script installed (Pi backups deleted 2026-12-15,
`/home/pi/.config/nowplaying/mqtt.env` holds the MQTT login), automation appended to HA's automations.yaml
(`ha core check` passed; backup deleted 2026-12-15). Pi side tested end to end with a hand-published
message. Automations reloaded by the user; real data verified (HA republishes about every 30 s). Merged to `main` (419f1d7)
and the Pi is back on `main`. Still untested: pause/skip in practice, podcast artwork via oEmbed.

Original notes:
Idea: HA's Spotify integration (separate app/quota, assumed) -> HA automation publishes retained
JSON to MQTT `nowplaying/track` on state/attribute change -> `pi/hyperpixel_mqtt_control_final.py` (or a new service) writes it to
`/var/lib/nowplaying/ha-now.json` -> `api.php` reads that first, Spotify/ListenBrainz as fallbacks. Elapsed time keeps ticking in the page.
Open questions: the media player entity ID; how artwork is exposed (HA `entity_picture` is usually a token-protected proxy path, needs
checking); whether HA's Spotify integration uses the same client ID as this app.
Home Assistant exploration so far (read-only): SSH add-on shell (`root@192.168.0.4`, host `core-ssh`) has **no python3**; config is under
`/homeassistant` (automations.yaml, configuration.yaml, packages/, `.storage/application_credentials` exists). Use `grep`/`jq`-free
shell tools there. Findings (2026-12-15): entity is `media_player.spotify_adman1020`; HA's Spotify app client ID starts `b0a693`, the
Pi's starts `b904d4`, so they are **separate apps with separate rate limits**. "Now Playing Automation" in
automations.yaml already triggers on that entity and drives `input_boolean.now_playing_screen` -> MQTT `nowplaying/backlight`.
Artwork idea: publish `media_content_id` (spotify:track:ID) and let the Pi get art from Spotify oEmbed
(`https://open.spotify.com/oembed?url=...`, no API quota) instead of HA's token-protected `entity_picture` proxy.

## Access (persistent, set up 2026-12-15)
- Key: `/etc/claude-runner/ssh/homelab_ed25519` on the runner (readable by every slot; survives sessions).
  `/etc` is read-only inside sessions, so keep known_hosts in the slot home:
  `ssh -i /etc/claude-runner/ssh/homelab_ed25519 -o UserKnownHostsFile=~/.ssh/known_hosts -o StrictHostKeyChecking=accept-new pi@192.168.0.52`
  (HA add-on: `root@192.168.0.4`). Pi entry is restricted with `from="192.168.0.54"` (the runner's LAN IP).
- Old key `claude-session-nowplaying-2026-12` removed from the Pi;
  still present in HA's SSH add-on config until the user removes it there.
- The HA SSH add-on's SUPERVISOR_TOKEN gets 401 from `http://supervisor/core/api` (no Home Assistant API access), so
  entity state can't be read from there; config files only.

## Housekeeping for the user
- The ListenBrainz token was pasted in chat earlier; the user has since reset it.
- Deploy on the Pi: `cd /var/www/html && git fetch origin && git checkout <branch> && git pull`, then
  `sudo sh -c 'rm -f /var/lib/nowplaying/cache-*.json'`; return to main with `git checkout main && git pull`.
