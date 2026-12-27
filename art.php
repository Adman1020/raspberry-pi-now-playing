<?php
// Relays EverPlayed's own artwork to the page. Those pictures need the API token, which must
// not reach the browser. Only EverPlayed picture paths are accepted.
require __DIR__ . '/lib.php';

$src = $_GET['src'] ?? '';
if (!is_string($src) || !preg_match(EVERPLAYED_ART_PATH, $src)) {
	http_response_code(400);
	exit;
}
try {
	[$status, $body, $headers] = httpRaw('GET', everPlayedUrl($src), [everPlayedAuth()]);
} catch (Throwable $e) {
	error_log('nowplaying art: ' . $e->getMessage());
	http_response_code(502);
	exit;
}
$type = strtolower(trim(explode(';', $headers['content-type'] ?? '')[0]));
if ($status !== 200 || !in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
	http_response_code($status === 404 ? 404 : 502);
	exit;
}
header("Content-Type: $type");
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=604800');
echo $body;
