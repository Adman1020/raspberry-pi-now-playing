<?php
// JSON endpoint polled by index.php. All Spotify and EverPlayed calls happen here,
// on the Pi, so no keys or tokens ever reach the browser.
//
// Response:
//   { "state": "playing" | "idle",
//     "spotify_login_needed": bool,   // true until spotify_login.php has been used, or after the login expires
//     "source": "homeassistant" | "spotify",
//     "track": { name, artist, album, art, duration_ms },   // when playing
//     "progress_ms": int|null,
//     "idle": { user, listen_count, last_played, top_albums, stats_range },  // when idle
//     "errors": [ ... ] }

header('Content-Type: application/json');
header('Cache-Control: no-store');

// Whatever goes wrong, answer with JSON so the page can show what is happening.
register_shutdown_function(function () {
	$e = error_get_last();
	if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
		if (!headers_sent()) http_response_code(200);
		echo json_encode(['state' => 'idle', 'errors' => ['PHP fatal: ' . $e['message']], 'idle' => new stdClass()]);
	}
});

require __DIR__ . '/lib.php';

$out = ['state' => 'idle', 'source' => 'spotify', 'errors' => []];
if (!is_readable(__DIR__ . '/config.local.php')) $out['errors'][] = 'config.local.php is missing';
if (EVERPLAYED_TOKEN === '') $out['errors'][] = 'EVERPLAYED_TOKEN is not set in config.local.php';
if (SPOTIFY_CLIENT_ID === '') $out['errors'][] = 'SPOTIFY_CLIENT_ID is not set in config.local.php';
$hasEverPlayed = EVERPLAYED_TOKEN !== '';

// ---- Now playing: Home Assistant first (it polls Spotify with its own app, so this Pi's Spotify
// app stays under its rate limit), then Spotify direct.
$now = null;
$loginNeeded = false;
$haNow = null;
try {
	$haNow = homeAssistantNowPlaying();
} catch (Throwable $e) {
	$out['errors'][] = $e->getMessage();
}
if ($haNow) {
	$now = $haNow;
	$out['source'] = 'homeassistant';
	if ($now['playing'] && $now['track']) {
		try { writeJsonFile(dataPath('last-ha-track.json'), $now['track']); } catch (Throwable $e3) {}
	}
} else {
	try {
		$now = spotifyNowPlayingCached();
	} catch (Throwable $e) {
		$loginNeeded = $e instanceof SpotifyNotAuthorised;
		$out['errors'][] = $e->getMessage();
	}
}
$out['spotify_login_needed'] = $loginNeeded;

if ($now && $now['playing'] && $now['track']) {
	$out['state'] = 'playing';
	$out['track'] = $now['track'];
	$out['progress_ms'] = $now['progress_ms'];
	echo json_encode($out);
	exit;
}

// ---- Idle screen data.
$idle = [
	'user' => DISPLAY_NAME,
	'listen_count' => null,
	'last_played' => null,
	'top_albums' => [],
	'stats_range' => TOP_ALBUMS_RANGE,
];

// Last played: the last track Home Assistant reported, or Spotify; EverPlayed if neither has one.
if ($haNow) {
	$idle['last_played'] = readJsonFile(dataPath('last-ha-track.json'));
} elseif (!$loginNeeded) {
	try {
		$idle['last_played'] = cached('spotify-last-played', 60, 'spotifyLastPlayed');
	} catch (Throwable $e) {
		$out['errors'][] = $e->getMessage();
	}
}
// If Spotify says something is paused, show that rather than an older track.
if ($now && $now['track'] && !$now['playing']) {
	$idle['last_played'] = $now['track'];
}

if ($hasEverPlayed) {
	$fetch = function (string $field, string $key, int $ttl, callable $get) use (&$idle, &$out) {
		try {
			$idle[$field] = cached($key, $ttl, $get);
		} catch (Throwable $e) {
			$out['errors'][] = $e->getMessage();
		}
	};
	if (!$idle['last_played']) $fetch('last_played', 'ep-last-listen', 60, 'everPlayedLastListen');
	$fetch('listen_count', 'ep-listen-count', 60, 'everPlayedListenCount');
	$fetch('top_albums', 'ep-top-albums-' . TOP_ALBUMS_RANGE, 600, fn() => everPlayedTopAlbums(12));
}

foreach ($GLOBALS['nowplayingStaleErrors'] ?? [] as $m) $out['errors'][] = $m;
$out['errors'] = array_values(array_unique($out['errors']));
$out['idle'] = $idle;
echo json_encode($out);
