# NowPlaying Pi

Fork of [jasontate/raspberry-pi-now-playing](https://github.com/jasontate/raspberry-pi-now-playing)
("now playing" page, shown full-screen on a small square display).

Upstream read everything from the Last.fm API. Since 1 December 2026 Last.fm only answers read
calls for keys owned by a Pro subscriber (error 33), so this fork now reads **Spotify directly** for
"now playing" and **[EverPlayed](https://github.com/Adman1020/everplayed)** (self-hosted, on the Unraid server) for the
idle-screen stats. Scrobbling to Last.fm is still free
and unaffected; the screen simply no longer reads from it.
Upstream is the `upstream` remote; this fork is `origin`. The Pi was originally set up
by cloning upstream into `/var/www/html` and deleting `.git`; it has since been re-initialised as a checkout of this fork.

## Device

| | |
|---|---|
| Hostname | `nowplaying` (`nowplaying.local`) |
| Address | 192.168.0.52 on `wlan0` (eth0 unused) |
| Hardware | Raspberry Pi 3 Model B Rev 1.2 |
| Display | Pimoroni Hyperpixel 4.0 Square (720x720), `dtoverlay=vc4-kms-dpi-hyperpixel4sq` |
| OS | Debian 13 (trixie), kernel 6.12.47+rpt-rpi-v8, 64-bit |
| Login | user `pi`, SSH key `~/.ssh/id_ed25519_nowplaying`, host alias `nowplaying` |
| Sudo | `pi` has passwordless sudo |
| Remote access | Raspberry Pi Connect enabled (signed in) |
| Stack | Apache 2 + PHP 8.4 (curl, mbstring), Chromium 141, labwc (Wayland), lightdm, unclutter |

## How it works

1. Apache serves `/var/www/html` (this repo's `index.php`, `api.php`, `art.php`, `lib.php`, `spotify_login.php`,
   `style.min.css`, `artwork-placeholder.png`).
2. `index.php` is a static page; its JavaScript polls `api.php` every 8 s while playing, 15 s when idle.
   `api.php` does all outside calls on the Pi, so no keys or tokens reach the browser:
   - **Now playing (primary):** Home Assistant, see "Now playing via Home Assistant" below.
   - **Now playing (fallback):** Spotify Web API `GET /me/player/currently-playing` (title, artist, album, 640px
     artwork, position, duration). Podcasts are shown too.
   - **Idle screen:** last played from Home Assistant (or Spotify `recently-played`, or EverPlayed `/api/history`);
     scrobble count (`/api/totals?type=music`) and top albums (`/api/top/album`) from EverPlayed at `http://192.168.0.60:8484`.
     Covers EverPlayed stores itself need the API token, so the page loads them through `art.php`.
   - **Fallbacks:** if Home Assistant and Spotify both fail there is no "now playing"; the idle screen shows the
     error, and a "Spotify login needed" notice if the login has expired. If EverPlayed is down, the last known stats stay up.
   - Spotify tokens and small caches live in `/var/lib/nowplaying` (outside the web root).
3. labwc autostart (`pi/labwc/autostart`) launches Chromium in kiosk mode on `http://localhost`.
   Don't use `nowplaying.local` here: on 2027-01-01 avahi renamed the Pi to `nowplaying-2.local` after an IPv6 address
   change and the page froze with "Failed to fetch". `/etc/hosts` on the Pi also maps `nowplaying.local` to 127.0.0.1.
4. `hyperpixel-mqtt.service` runs `pi/hyperpixel_mqtt_control_final.py`, which switches the display
   backlight on MQTT `nowplaying/backlight` messages. See "Screen power control" below.

## Now playing via Home Assistant

The Pi's own Spotify app kept hitting Spotify's rate limit (a 16-hour block in December 2026), so
"now playing" now comes from Home Assistant's Spotify integration, which uses a **different Spotify app**
(client ID starting `b0a693`; the Pi's starts `b904d4`) and so has its own limit.

1. HA automation **"Now Playing - publish Spotify track to MQTT"** (`id: nowplaying_track_publish`, source in
   `pi/homeassistant/nowplaying-track-automation.yaml`, appended to `/homeassistant/automations.yaml`) publishes
   `media_player.spotify_adman1020` as retained JSON on **`nowplaying/track`**: `state`, `title`, `artist`, `album`,
   `content_id` (`spotify:track:ID`), `duration`/`position` (seconds), `position_updated_at`, `sent_at` (epoch seconds).
   It fires on every state/attribute change, every minute (heartbeat) and on HA start.
2. `hyperpixel-mqtt.service` also subscribes to that topic and writes the JSON to `/run/nowplaying-ha/now.json`
   (`RuntimeDirectory`, so it is recreated on restart; the retained message refills it straight away).
3. `api.php` reads that file first (`HA_NOW_FILE`, set it to `''` in `config.local.php` to disable).
   Artwork comes from Spotify's public oEmbed endpoint (`open.spotify.com/oembed`, no login, no API quota), cached in
   `/var/lib/nowplaying/cache-oembed-art.json`. Last played on the idle screen is the last track HA reported.
4. If the file is missing, older than `HA_NOW_MAX_AGE` (180 s) or HA reports the player `unavailable`, the error is
   listed and the Pi falls back to Spotify direct.

Limits: HA's Spotify integration polls every ~30 s, so a skip or a new song can show up to ~30 s late
(the elapsed time stops at the track length meanwhile). MQTT credentials for the service are in
`/home/pi/.config/nowplaying/mqtt.env` (mode 600, `MQTT_USERNAME=` / `MQTT_PASSWORD=` lines).

Check it: `cat /run/nowplaying-ha/now.json` on the Pi, and `"source":"homeassistant"` in `curl -s localhost/api.php`.

## Screen power control (presence + playing)

The screen is meant to be on only when someone is in the room **and** music is playing.
The decision is made by **Home Assistant**, not by anything on this Pi.

**Verified (read from the Pi):**

- Home Assistant OS runs at `192.168.0.4`, and the MQTT broker is on the same host (port 1883, username/password auth).
- `hyperpixel-mqtt.service` runs `pi/hyperpixel_mqtt_control_final.py` as user `pi`. It subscribes to
  topic **`nowplaying/backlight`** and accepts payload `on` or `off` (case-insensitive; anything else is ignored).
- On `on`/`off` it writes `1`/`0` to `/sys/class/backlight/backlight/brightness` using `sudo tee`
  (works because `pi` has passwordless sudo).
- Only the **backlight** is switched. Chromium keeps running, so the page stays loaded and updates
  while the screen is dark.

**Verified from Home Assistant's `automations.yaml` (2026-12-15):**

- "Now Playing Automation" triggers on `media_player.spotify_adman1020` and the office occupancy sensor and
  switches `input_boolean.now_playing_screen` (on when occupied and playing).
- A second automation publishes that boolean's state, retained, to `nowplaying/backlight`.

Manual test, from any machine with `mosquitto_pub`:

```bash
mosquitto_pub -h 192.168.0.4 -u <user> -P <password> -t nowplaying/backlight -m off   # or: on
```

## Spotify + EverPlayed setup

One-off, in this order.

**1. Spotify app** (needs Spotify Premium on the account that owns it)

1. Go to <https://developer.spotify.com/dashboard>, *Create app*. Any name; tick **Web API**.
2. Add the redirect URI **`http://127.0.0.1:8888/spotify_login.php`** exactly. Spotify only allows
   plain `http` on a loopback address, which is why the login goes through an SSH tunnel (step 4).
3. Note the Client ID and Client Secret.
4. If the login later says your account isn't registered for the app, add your Spotify email under
   the app's *User Management*.

**2. EverPlayed**

1. Open <http://192.168.0.60:8484>, *Settings > Other apps*, and create a token for this screen (it starts `evp_`).
2. Put it in `EVERPLAYED_TOKEN` in `config.local.php`. `EVERPLAYED_URL` is the server's address.
3. `TOP_ALBUMS_RANGE` picks the period for the album grid.

**3. On the Pi**

```bash
cd /var/www/html && git pull
sudo install -d -o www-data -g www-data -m 770 /var/lib/nowplaying
cp config.local.php.example config.local.php   # the old Last.fm settings are no longer used
nano config.local.php                          # Spotify client ID/secret, EverPlayed token
```

**4. Log in to Spotify** (from your computer)

```bash
ssh -L 8888:127.0.0.1:80 nowplaying
```

Leave that open, browse to <http://127.0.0.1:8888/spotify_login.php>, click *Log in with Spotify*
and approve. The page refuses requests that don't come in over loopback, so it isn't reachable from
the rest of the network.

**Every ~6 months** Spotify expires the login. This only matters while Home Assistant's feed is down:
the idle screen then shows "Spotify login needed"; repeat step 4.

**Troubleshooting:** `curl -s http://localhost/api.php` on the Pi shows what the screen gets,
including an `errors` list.

## Changes from upstream

- Data source: Spotify + EverPlayed instead of Last.fm (`api.php`, `art.php`, `lib.php`, `spotify_login.php`);
  `index.php` rewritten to poll `api.php`. "Now playing" read from Home Assistant over MQTT first. The play-count/loved line is now an elapsed/total time line.
- `index.php`: CSS rule hiding the mouse cursor.
- `style.min.css`: `cursor:none` on `body`.
- Extra Pi files under `pi/` (not part of upstream).

## Secrets (not in git)

- Spotify client ID/secret and EverPlayed token in `/var/www/html/config.local.php` on the Pi
  (gitignored; template in `config.local.php.example`).
- Spotify refresh token in `/var/lib/nowplaying/spotify-token.json` (written by `spotify_login.php`).
- `MQTT_USERNAME` / `MQTT_PASSWORD` in `/home/pi/.config/nowplaying/mqtt.env` on the Pi (read by the service's
  `EnvironmentFile`; until 2026-12-15 they were written into the script itself).

The repo holds placeholders only. `/var/www/html` on the Pi is a git checkout of this fork, so deploying is `cd /var/www/html && git pull`.

## Deploy / file map

| Repo | On the Pi |
|---|---|
| `index.php`, `api.php`, `art.php`, `lib.php`, `spotify_login.php`, `style.min.css`, `style.css`, `artwork-placeholder.png` | `/var/www/html/` |
| (created at setup) | `/var/lib/nowplaying/` (owner `www-data`, mode 770) |
| `pi/hyperpixel_mqtt_control_final.py` | `/home/pi/hyperpixel_mqtt_control_final.py` (owner root, mode 755: `sudo install -o root -g root -m 755 ...`) |
| `pi/homeassistant/nowplaying-track-automation.yaml` | appended to `/homeassistant/automations.yaml` on Home Assistant |
| `pi/systemd/hyperpixel-mqtt.service` | `/etc/systemd/system/hyperpixel-mqtt.service` |
| `pi/labwc/*` | `/home/pi/.config/labwc/` |
| `pi/config.txt` | `/boot/firmware/config.txt` (reference copy, active lines only) |

## Pulling upstream updates

```bash
git fetch upstream && git merge upstream/main
```

Upstream is still Last.fm-only (no changes since December 2024), so expect conflicts in `index.php`
if it ever changes; keep this fork's version.

## Rebuild notes

Install `apache2 php php8.4-curl php8.4-mbstring python3-paho-mqtt unclutter chromium`, enable the
Hyperpixel overlay in `config.txt`, copy the files above, do "Spotify + EverPlayed setup", then
`sudo systemctl enable --now hyperpixel-mqtt.service`.
