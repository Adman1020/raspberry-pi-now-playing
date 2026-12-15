<?php
// JSON endpoint polled by index.php. All Spotify and ListenBrainz calls happen here,
// on the Pi, so no keys or tokens ever reach the browser.
//
// Response:
//   { "state": "playing" | "idle",
//     "spotify_login_needed": bool,   // true until spotify_login.php has been used, or after the login expires
//     "source": "homeassistant" | "spotify" | "listenbrainz",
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
if (LISTENBRAINZ_USER === '') $out['errors'][] = 'LISTENBRAINZ_USER is not set in config.local.php';
if (SPOTIFY_CLIENT_ID === '') $out['errors'][] = 'SPOTIFY_CLIENT_ID is not set in config.local.php';
$hasLB = LISTENBRAINZ_USER !== '';

// ---- Now playing: Home Assistant first (it polls Spotify with its own app, so this Pi's Spotify
// app stays under its rate limit), then Spotify direct, then ListenBrainz.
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
		// Remember the last good Spotify track so its artwork can be reused if Spotify is rate-limited.
		if ($now['playing'] && $now['track'] && $now['track']['art']) {
			try { writeJsonFile(dataPath('last-spotify-track.json'), $now['track']); } catch (Throwable $e3) {}
		}
	} catch (Throwable $e) {
		$loginNeeded = $e instanceof SpotifyNotAuthorised;
		$out['errors'][] = $e->getMessage();
		if ($hasLB) {
			try {
				$lbTrack = cached('lb-playing-now', 15, 'listenBrainzPlayingNow');
				if ($lbTrack) {
					$last = readJsonFile(dataPath('last-spotify-track.json'));
					$same = fn($a, $b) => mb_strtolower(trim((string)$a)) === mb_strtolower(trim((string)$b));
					if ($last && $same($last['name'] ?? '', $lbTrack['name']) && $same($last['artist'] ?? '', $lbTrack['artist'])) {
						$lbTrack['art'] = $last['art'];
						$lbTrack['duration_ms'] = $lbTrack['duration_ms'] ?: ($last['duration_ms'] ?? null);
					}
					$now = ['playing' => true, 'track' => $lbTrack, 'progress_ms' => null];
					$out['source'] = 'listenbrainz';
				}
			} catch (Throwable $e2) {
				$out['errors'][] = $e2->getMessage();
			}
		}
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
	'user' => DISPLAY_NAME !== '' ? DISPLAY_NAME : LISTENBRAINZ_USER,
	'listen_count' => null,
	'last_played' => null,
	'top_albums' => [],
	'stats_range' => LISTENBRAINZ_STATS_RANGE,
];

// Last played: the last track Home Assistant reported, or Spotify; ListenBrainz if neither has one.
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

if ($hasLB) {
	if (!$idle['last_played']) {
		try {
			$idle['last_played'] = cached('lb-last-listen', 60, 'listenBrainzLastListen');
		} catch (Throwable $e) {
			$out['errors'][] = $e->getMessage();
		}
	}
	try {
		$idle['listen_count'] = cached('lb-listen-count', 300, 'listenBrainzListenCount');
		if ($idle['listen_count'] === null) $out['errors'][] = 'ListenBrainz listen-count returned no count';
	} catch (Throwable $e) {
		$out['errors'][] = $e->getMessage();
	}
	try {
		// ListenBrainz recalculates stats periodically, so there's no point asking often.
		$idle['top_albums'] = cached('lb-top-albums', 3600, fn() => listenBrainzTopAlbums(12));
	} catch (Throwable $e) {
		$out['errors'][] = $e->getMessage();
	}
}

foreach ($GLOBALS['nowplayingStaleErrors'] ?? [] as $m) $out['errors'][] = $m;
$out['idle'] = $idle;
echo json_encode($out);
