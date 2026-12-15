<?php
// Shared helpers: config, HTTP, small file cache, Spotify and ListenBrainz clients.
// Secrets live in config.local.php (gitignored); nothing here is sent to the browser
// except the tidy JSON that api.php builds.

// Never let PHP warnings/notices leak into the JSON the page parses.
ini_set('display_errors', '0');

$nowplayingConfig = __DIR__ . '/config.local.php';
if (is_readable($nowplayingConfig)) require $nowplayingConfig;

if (!defined('SPOTIFY_CLIENT_ID')) define('SPOTIFY_CLIENT_ID', '');
if (!defined('SPOTIFY_CLIENT_SECRET')) define('SPOTIFY_CLIENT_SECRET', '');
if (!defined('SPOTIFY_REDIRECT_URI')) define('SPOTIFY_REDIRECT_URI', 'http://127.0.0.1:8888/spotify_login.php');
if (!defined('NOWPLAYING_DATA_DIR')) define('NOWPLAYING_DATA_DIR', '/var/lib/nowplaying');
if (!defined('LISTENBRAINZ_USER')) define('LISTENBRAINZ_USER', '');
if (!defined('LISTENBRAINZ_TOKEN')) define('LISTENBRAINZ_TOKEN', '');
if (!defined('LISTENBRAINZ_STATS_RANGE')) define('LISTENBRAINZ_STATS_RANGE', 'week');
if (!defined('DISPLAY_NAME')) define('DISPLAY_NAME', '');
// Now playing as published by Home Assistant over MQTT and written by hyperpixel-mqtt.service.
// Set to '' to skip Home Assistant and poll Spotify directly.
if (!defined('HA_NOW_FILE')) define('HA_NOW_FILE', '/run/nowplaying-ha/now.json');
// Home Assistant republishes every minute; older data means it (or the MQTT link) is down.
if (!defined('HA_NOW_MAX_AGE')) define('HA_NOW_MAX_AGE', 180);
// Service addresses (overridable for testing).
if (!defined('SPOTIFY_ACCOUNTS_URL')) define('SPOTIFY_ACCOUNTS_URL', 'https://accounts.spotify.com');
if (!defined('SPOTIFY_API_URL')) define('SPOTIFY_API_URL', 'https://api.spotify.com/v1');
if (!defined('LISTENBRAINZ_API_URL')) define('LISTENBRAINZ_API_URL', 'https://api.listenbrainz.org');

const USER_AGENT = 'raspberry-pi-now-playing/2.0';

// ---------------------------------------------------------------- storage

function dataPath(string $name): string {
	return rtrim(NOWPLAYING_DATA_DIR, '/') . '/' . $name;
}

function readJsonFile(string $path): ?array {
	if (!is_readable($path)) return null;
	$data = json_decode((string)file_get_contents($path), true);
	return is_array($data) ? $data : null;
}

function writeJsonFile(string $path, array $data): void {
	$dir = dirname($path);
	if (!is_dir($dir)) @mkdir($dir, 0770, true);
	$tmp = $path . '.' . getmypid() . '.tmp';
	if (@file_put_contents($tmp, json_encode($data)) === false) {
		throw new RuntimeException("Cannot write $path (check NOWPLAYING_DATA_DIR permissions)");
	}
	@chmod($tmp, 0660);
	rename($tmp, $path);
}

// Returns cached data younger than $ttl seconds, otherwise calls $fetch and caches the result.
// If $fetch throws, stale data is returned when there is any, so a short outage doesn't blank the screen.
function cached(string $key, int $ttl, callable $fetch) {
	$path = dataPath('cache-' . $key . '.json');
	$entry = readJsonFile($path);
	if ($entry && ($entry['d'] ?? null) !== null && time() - ($entry['t'] ?? 0) < $ttl) return $entry['d'];
	try {
		$data = $fetch();
	} catch (Throwable $e) {
		if ($entry && $entry['d'] !== null) {
			$GLOBALS['nowplayingStaleErrors'][] = "$key: using stale data ({$e->getMessage()})";
			return $entry['d'];
		}
		throw $e;
	}
	if ($data === null) return null; // don't cache "nothing", so the next poll asks again
	try {
		writeJsonFile($path, ['t' => time(), 'd' => $data]);
	} catch (Throwable $e) {
		error_log('nowplaying cache: ' . $e->getMessage()); // still return fresh data
	}
	return $data;
}

// ---------------------------------------------------------------- HTTP

// Returns [status, decoded JSON body or null, headers (lower-case keys)].
function httpRequest(string $method, string $url, array $headers = [], ?string $body = null): array {
	$respHeaders = [];
	$ch = curl_init($url);
	curl_setopt_array($ch, [
		CURLOPT_CUSTOMREQUEST => $method,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT => 8,
		CURLOPT_CONNECTTIMEOUT => 5,
		CURLOPT_USERAGENT => USER_AGENT,
		CURLOPT_HTTPHEADER => $headers,
		CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
			$parts = explode(':', $line, 2);
			if (count($parts) === 2) $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
			return strlen($line);
		},
	]);
	if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
	$raw = curl_exec($ch);
	if ($raw === false) {
		$err = curl_error($ch);
		throw new RuntimeException("HTTP request failed: $err");
	}
	$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	return [$status, $raw === '' ? null : json_decode($raw, true), $respHeaders];
}

// ---------------------------------------------------------------- Spotify

const SPOTIFY_SCOPES = 'user-read-currently-playing user-read-playback-state user-read-recently-played';

class SpotifyNotAuthorised extends RuntimeException {}

function spotifyTokenPath(): string {
	return dataPath('spotify-token.json');
}

function spotifyBasicAuth(): string {
	return 'Authorization: Basic ' . base64_encode(SPOTIFY_CLIENT_ID . ':' . SPOTIFY_CLIENT_SECRET);
}

// Exchanges an authorisation code (from spotify_login.php) for tokens and stores them.
function spotifyExchangeCode(string $code): void {
	[$status, $json] = httpRequest('POST', SPOTIFY_ACCOUNTS_URL . '/api/token',
		[spotifyBasicAuth(), 'Content-Type: application/x-www-form-urlencoded'],
		http_build_query([
			'grant_type' => 'authorization_code',
			'code' => $code,
			'redirect_uri' => SPOTIFY_REDIRECT_URI,
		]));
	if ($status !== 200 || empty($json['refresh_token'])) {
		throw new RuntimeException('Spotify token exchange failed: ' . json_encode($json));
	}
	writeJsonFile(spotifyTokenPath(), [
		'access_token' => $json['access_token'],
		'expires_at' => time() + (int)$json['expires_in'] - 60,
		'refresh_token' => $json['refresh_token'],
		'authorised_at' => time(),
	]);
}

function spotifyAccessToken(bool $forceRefresh = false): string {
	$path = spotifyTokenPath();
	$lock = fopen($path . '.lock', 'c');
	if ($lock) flock($lock, LOCK_EX); // one refresh at a time
	try {
		$tok = readJsonFile($path);
		if (!$tok || empty($tok['refresh_token'])) {
			throw new SpotifyNotAuthorised('No Spotify login stored yet');
		}
		if (!$forceRefresh && time() < ($tok['expires_at'] ?? 0)) {
			return $tok['access_token'];
		}
		[$status, $json] = httpRequest('POST', SPOTIFY_ACCOUNTS_URL . '/api/token',
			[spotifyBasicAuth(), 'Content-Type: application/x-www-form-urlencoded'],
			http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $tok['refresh_token']]));
		if ($status === 400 && ($json['error'] ?? '') === 'invalid_grant') {
			// Refresh token expired (Spotify expires them after ~6 months) or was revoked.
			throw new SpotifyNotAuthorised('Spotify login expired; log in again');
		}
		if ($status !== 200 || empty($json['access_token'])) {
			throw new RuntimeException("Spotify token refresh failed ($status)");
		}
		$tok['access_token'] = $json['access_token'];
		$tok['expires_at'] = time() + (int)$json['expires_in'] - 60;
		if (!empty($json['refresh_token'])) $tok['refresh_token'] = $json['refresh_token'];
		writeJsonFile($path, $tok);
		return $tok['access_token'];
	} finally {
		if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
	}
}

// GET a Spotify Web API path. Returns decoded JSON, or null for 204 No Content.
function spotifyGet(string $path): ?array {
	$backoff = readJsonFile(dataPath('spotify-backoff.json'));
	if ($backoff && time() < ($backoff['until'] ?? 0)) {
		throw new RuntimeException('Spotify rate limit, backing off');
	}
	$url = SPOTIFY_API_URL . $path;
	[$status, $json, $headers] = httpRequest('GET', $url, ['Authorization: Bearer ' . spotifyAccessToken()]);
	if ($status === 401) {
		[$status, $json, $headers] = httpRequest('GET', $url, ['Authorization: Bearer ' . spotifyAccessToken(true)]);
	}
	if ($status === 429) {
		$wait = max(5, (int)($headers['retry-after'] ?? 30));
		writeJsonFile(dataPath('spotify-backoff.json'), ['until' => time() + $wait]);
		throw new RuntimeException("Spotify rate limit, retry in {$wait}s");
	}
	if ($status === 204) return null;
	if ($status !== 200) {
		throw new RuntimeException("Spotify $path returned $status");
	}
	return $json;
}

// Picks the image closest to (but not smaller than) $want pixels wide.
function pickImage(array $images, int $want): string {
	if (!$images) return '';
	usort($images, fn($a, $b) => ($a['width'] ?? 0) <=> ($b['width'] ?? 0));
	foreach ($images as $img) {
		if (($img['width'] ?? 0) >= $want) return $img['url'];
	}
	return end($images)['url'];
}

// Normalises a Spotify track or podcast episode object.
function spotifyItemToTrack(array $item): array {
	if (($item['type'] ?? 'track') === 'episode') {
		return [
			'name' => $item['name'] ?? '',
			'artist' => $item['show']['publisher'] ?? ($item['show']['name'] ?? ''),
			'album' => $item['show']['name'] ?? '',
			'art' => pickImage($item['images'] ?? ($item['show']['images'] ?? []), 500),
			'duration_ms' => $item['duration_ms'] ?? null,
		];
	}
	return [
		'name' => $item['name'] ?? '',
		'artist' => implode(', ', array_map(fn($a) => $a['name'], $item['artists'] ?? [])),
		'album' => $item['album']['name'] ?? '',
		'art' => pickImage($item['album']['images'] ?? [], 500),
		'duration_ms' => $item['duration_ms'] ?? null,
	];
}

// Returns ['playing' => bool, 'track' => array|null, 'progress_ms' => int|null].
function spotifyNowPlaying(): array {
	$data = spotifyGet('/me/player/currently-playing?additional_types=track,episode');
	if (!$data || empty($data['item'])) {
		return ['playing' => false, 'track' => null, 'progress_ms' => null];
	}
	return [
		'playing' => (bool)($data['is_playing'] ?? false),
		'track' => spotifyItemToTrack($data['item']),
		'progress_ms' => $data['progress_ms'] ?? null,
	];
}

// spotifyNowPlaying() behind a shared server-side cache, so Spotify is asked at most once per
// ~20s however many pages or tabs are polling. While a track plays the cache expires when the
// track should end (so a normal song change shows up straight away); the position is advanced
// by the time since the fetch. A skip or pause can show up to 20s late.
const SPOTIFY_NOW_MAX_AGE = 20;

function spotifyNowPlayingCached(): array {
	$path = dataPath('cache-spotify-now.json');
	$entry = readJsonFile($path);
	if ($entry && isset($entry['d'], $entry['t'], $entry['ttl'])) {
		$age = time() - $entry['t'];
		if ($age >= 0 && $age < $entry['ttl']) {
			$d = $entry['d'];
			if ($d['playing'] && $d['progress_ms'] !== null) $d['progress_ms'] += $age * 1000;
			return $d;
		}
	}
	$d = spotifyNowPlaying(); // throws on errors, which are deliberately not cached
	$ttl = SPOTIFY_NOW_MAX_AGE;
	$dur = $d['track']['duration_ms'] ?? null;
	if ($d['playing'] && $dur && $d['progress_ms'] !== null) {
		$ttl = max(3, min(SPOTIFY_NOW_MAX_AGE, (int)ceil(($dur - $d['progress_ms']) / 1000) + 1));
	}
	try {
		writeJsonFile($path, ['t' => time(), 'ttl' => $ttl, 'd' => $d]);
	} catch (Throwable $e) {
		error_log('nowplaying cache: ' . $e->getMessage());
	}
	return $d;
}

function spotifyLastPlayed(): ?array {
	$data = spotifyGet('/me/player/recently-played?limit=1');
	$item = $data['items'][0] ?? null;
	if (!$item || empty($item['track'])) return null;
	$track = spotifyItemToTrack($item['track']);
	$track['played_at'] = $item['played_at'] ?? null;
	return $track;
}

// ---------------------------------------------------------------- ListenBrainz

function listenBrainzGet(string $path): ?array {
	$headers = [];
	if (LISTENBRAINZ_TOKEN !== '') $headers[] = 'Authorization: Token ' . LISTENBRAINZ_TOKEN;
	[$status, $json] = httpRequest('GET', LISTENBRAINZ_API_URL . $path, $headers);
	if ($status === 204) return null; // e.g. stats not calculated yet
	if ($status !== 200) throw new RuntimeException("ListenBrainz $path returned $status");
	return $json;
}

function coverArtUrl(?string $releaseMbid, $caaId, int $size = 250): string {
	if (!$releaseMbid) return '';
	$releaseMbid = rawurlencode($releaseMbid);
	return $caaId
		? "https://coverartarchive.org/release/$releaseMbid/" . rawurlencode((string)$caaId) . "-$size.jpg"
		: "https://coverartarchive.org/release/$releaseMbid/front-$size";
}

function listenBrainzListenCount(): ?int {
	$user = rawurlencode(LISTENBRAINZ_USER);
	$json = listenBrainzGet("/1/user/$user/listen-count");
	return isset($json['payload']['count']) ? (int)$json['payload']['count'] : null;
}

function listenBrainzTopAlbums(int $count = 12): array {
	$user = rawurlencode(LISTENBRAINZ_USER);
	$range = rawurlencode(LISTENBRAINZ_STATS_RANGE);
	$json = listenBrainzGet("/1/stats/user/$user/release-groups?range=$range&count=$count");
	$albums = [];
	foreach ($json['payload']['release_groups'] ?? [] as $rg) {
		$albums[] = [
			'name' => $rg['release_group_name'] ?? '',
			'artist' => $rg['artist_name'] ?? '',
			'listens' => $rg['listen_count'] ?? 0,
			'art' => coverArtUrl($rg['caa_release_mbid'] ?? null, $rg['caa_id'] ?? null),
		];
	}
	return $albums;
}

// Fallback for when Spotify is unavailable. Lags behind real playback.
function listenBrainzPlayingNow(): ?array {
	$user = rawurlencode(LISTENBRAINZ_USER);
	$json = listenBrainzGet("/1/user/$user/playing-now");
	$meta = $json['payload']['listens'][0]['track_metadata'] ?? null;
	if (!$meta) return null;
	return [
		'name' => $meta['track_name'] ?? '',
		'artist' => $meta['artist_name'] ?? '',
		'album' => $meta['release_name'] ?? '',
		'art' => coverArtUrl($meta['additional_info']['release_mbid'] ?? null, null, 500),
		'duration_ms' => $meta['additional_info']['duration_ms'] ?? null,
	];
}

function listenBrainzLastListen(): ?array {
	$user = rawurlencode(LISTENBRAINZ_USER);
	$json = listenBrainzGet("/1/user/$user/listens?count=1");
	$meta = $json['payload']['listens'][0]['track_metadata'] ?? null;
	if (!$meta) return null;
	$map = $meta['mbid_mapping'] ?? [];
	return [
		'name' => $meta['track_name'] ?? '',
		'artist' => $meta['artist_name'] ?? '',
		'album' => $meta['release_name'] ?? '',
		'art' => coverArtUrl($map['caa_release_mbid'] ?? null, $map['caa_id'] ?? null, 500),
		'duration_ms' => null,
	];
}

// ---------------------------------------------------------------- Home Assistant

// "Now playing" from Home Assistant's Spotify integration (pi/homeassistant/nowplaying-track-automation.yaml),
// so this Pi doesn't have to poll Spotify. Same shape as spotifyNowPlaying().
// Returns null when disabled; throws when the data is missing, stale or HA can't see Spotify,
// so api.php reports why and uses its fallbacks.
function homeAssistantNowPlaying(): ?array {
	if (HA_NOW_FILE === '') return null;
	$m = readJsonFile(HA_NOW_FILE);
	if (!$m) throw new RuntimeException('No now-playing data from Home Assistant yet (' . HA_NOW_FILE . ')');
	$age = (int)round(microtime(true) - (float)($m['sent_at'] ?? 0));
	if ($age > HA_NOW_MAX_AGE) throw new RuntimeException("Home Assistant now-playing data is {$age}s old");
	$state = (string)($m['state'] ?? '');
	if ($state === 'unavailable' || $state === 'unknown' || $state === '') {
		throw new RuntimeException("Home Assistant Spotify player is $state");
	}

	$track = null;
	if (trim((string)($m['title'] ?? '')) !== '') {
		$track = [
			'name' => (string)$m['title'],
			'artist' => (string)($m['artist'] ?? ''),
			'album' => (string)($m['album'] ?? ''),
			'art' => spotifyOembedArt((string)($m['content_id'] ?? '')),
			'duration_ms' => is_numeric($m['duration'] ?? null) ? (int)round($m['duration'] * 1000) : null,
		];
	}
	$progress = null;
	if ($track && is_numeric($m['position'] ?? null)) {
		$progress = $m['position'] * 1000;
		if ($state === 'playing' && is_numeric($m['position_updated_at'] ?? null)) {
			$progress += max(0, microtime(true) - $m['position_updated_at']) * 1000;
		}
		if ($track['duration_ms']) $progress = min($progress, $track['duration_ms']);
		$progress = (int)round($progress);
	}
	return ['playing' => $state === 'playing' && $track !== null, 'track' => $track, 'progress_ms' => $progress];
}

// Artwork for a Spotify URI (spotify:track:ID / spotify:episode:ID) from Spotify's public oEmbed
// endpoint, which needs no login and doesn't count against the Web API rate limit.
// Results are kept in one small cache file; failures are not cached and return ''.
function spotifyOembedArt(string $uri): string {
	if (!preg_match('/^spotify:(track|episode):[A-Za-z0-9]+$/', $uri)) return '';
	$path = dataPath('cache-oembed-art.json');
	$map = readJsonFile($path) ?? [];
	if (isset($map[$uri])) return $map[$uri];
	try {
		[$status, $json] = httpRequest('GET', 'https://open.spotify.com/oembed?url=' . rawurlencode($uri));
	} catch (Throwable $e) {
		return '';
	}
	$url = ($status === 200 && is_string($json['thumbnail_url'] ?? null)) ? $json['thumbnail_url'] : '';
	if ($url === '') return '';
	// oEmbed gives the 300px album image; the same image id with size code b273 is 640px.
	$url = str_replace('ab67616d00001e02', 'ab67616d0000b273', $url);
	$map[$uri] = $url;
	if (count($map) > 300) $map = array_slice($map, -200, null, true);
	try { writeJsonFile($path, $map); } catch (Throwable $e) { error_log('nowplaying cache: ' . $e->getMessage()); }
	return $url;
}
