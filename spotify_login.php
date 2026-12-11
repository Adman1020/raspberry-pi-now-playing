<?php
// One-off Spotify login. Stores a refresh token in NOWPLAYING_DATA_DIR so api.php can
// read "now playing" from then on. Repeat it if the screen says the login has expired
// (Spotify expires refresh tokens after about 6 months).
//
// Spotify only accepts plain-http redirect URIs on a loopback address, so open this page
// through an SSH tunnel from another computer (see PI.md):
//   ssh -L 8888:127.0.0.1:80 nowplaying
//   then browse to http://127.0.0.1:8888/spotify_login.php
// For the same reason the page refuses requests that don't arrive on loopback.

require __DIR__ . '/lib.php';

function page(string $title, string $body): void {
	echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . htmlspecialchars($title)
		. '</title><style>body{font-family:sans-serif;background:#111;color:#eee;max-width:40em;margin:3em auto;line-height:1.5}'
		. 'a{color:#1db954}code{background:#222;padding:2px 4px}</style></head><body><h1>'
		. htmlspecialchars($title) . '</h1>' . $body . '</body></html>';
	exit;
}

$remote = $_SERVER['REMOTE_ADDR'] ?? '';
if (!in_array($remote, ['127.0.0.1', '::1'], true)) {
	http_response_code(403);
	page('Open this through an SSH tunnel', '<p>For safety, Spotify login only works on the Pi itself. From your computer run '
		. '<code>ssh -L 8888:127.0.0.1:80 nowplaying</code>, then open '
		. '<code>http://127.0.0.1:8888/spotify_login.php</code>.</p>');
}

session_start();

if (isset($_GET['error'])) {
	page('Spotify login cancelled', '<p>Spotify said: ' . htmlspecialchars($_GET['error']) . '</p><p><a href="?">Try again</a></p>');
}

if (isset($_GET['code'])) {
	if (!isset($_SESSION['spotify_state']) || !hash_equals($_SESSION['spotify_state'], (string)($_GET['state'] ?? ''))) {
		page('Login failed', '<p>The login request did not match. <a href="?">Start again</a>.</p>');
	}
	unset($_SESSION['spotify_state']);
	try {
		spotifyExchangeCode($_GET['code']);
	} catch (Throwable $e) {
		page('Login failed', '<p>' . htmlspecialchars($e->getMessage()) . '</p><p><a href="?">Try again</a></p>');
	}
	page('Spotify connected', '<p>Done. The screen will pick up what you are playing within a few seconds. You can close this tab and the SSH tunnel.</p>');
}

$tok = readJsonFile(spotifyTokenPath());
$status = $tok
	? '<p>Currently connected (logged in ' . date('j M Y', $tok['authorised_at'] ?? 0) . '). Logging in again replaces it.</p>'
	: '<p>Not connected yet.</p>';

if (isset($_GET['go'])) {
	$_SESSION['spotify_state'] = bin2hex(random_bytes(16));
	header('Location: ' . SPOTIFY_ACCOUNTS_URL . '/authorize?' . http_build_query([
		'client_id' => SPOTIFY_CLIENT_ID,
		'response_type' => 'code',
		'redirect_uri' => SPOTIFY_REDIRECT_URI,
		'scope' => SPOTIFY_SCOPES,
		'state' => $_SESSION['spotify_state'],
	]));
	exit;
}

page('Connect Spotify', $status . '<p><a href="?go=1">Log in with Spotify</a></p>'
	. '<p>Redirect URI in use: <code>' . htmlspecialchars(SPOTIFY_REDIRECT_URI) . '</code>. It must match the one in your Spotify app settings exactly.</p>');
