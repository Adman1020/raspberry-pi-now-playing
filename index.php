<!DOCTYPE html>
<html lang="en" class="no-js">
<head>
	<meta charset="utf-8">
	<title>Now Playing</title>
	<link rel="stylesheet" href="/static/css/normalize.min.css">
	<link rel="stylesheet" href="style.min.css?v2">
	<style>
		/* Hide the cursor everywhere on the kiosk */
		*, *::before, *::after { cursor: none !important; }
		.artwork { background-image: none; }
		.notice { margin: 8px 20px 0; font-size: 14px; color: #E8A33D; }
	</style>
	<script>
		// Polls api.php, which reads Spotify (now playing) and EverPlayed (idle stats) on the Pi.
		const PLACEHOLDER = 'artwork-placeholder.png';
		const POLL_PLAYING_MS = 8000;
		const POLL_IDLE_MS = 15000;
		const IDLE_CONFIRMATIONS = 2; // idle polls in a row before leaving the now-playing view

		let view = null;          // 'playing' | 'idle'
		let shownKey = '';        // track currently on screen
		let idleCount = 0;
		let lastIdleKey = '';
		// For the ticking elapsed time between polls
		let progress = { ms: null, at: 0, duration: null };

		async function poll() {
			let delay = view === 'playing' ? POLL_PLAYING_MS : POLL_IDLE_MS;
			try {
				const response = await fetch('api.php', { cache: 'no-store' });
				const data = await response.json();
				if (data.errors && data.errors.length) console.warn('api.php:', data.errors);
				showStatus(data.errors && data.errors.length && data.state !== 'playing' ? data.errors.join(' | ') : '');

				if (data.state === 'playing') {
					idleCount = 0;
					showPlaying(data.track, data.progress_ms);
					delay = POLL_PLAYING_MS;
				} else {
					idleCount++;
					if (view !== 'playing' || idleCount >= IDLE_CONFIRMATIONS) {
						showIdle(data.idle || {}, data.spotify_login_needed);
						delay = POLL_IDLE_MS;
					} else {
						delay = POLL_PLAYING_MS; // re-check quickly before switching
					}
				}
			} catch (error) {
				console.error('Error fetching api.php:', error);
				if (view === null) { renderIdleLayout(); view = 'idle'; lastIdleKey = ''; }
				showStatus('Cannot read api.php: ' + error.message);
			} finally {
				setTimeout(poll, delay);
			}
		}

		// Small diagnostic line at the bottom of the screen; empty text removes it.
		function showStatus(text) {
			let el = document.getElementById('status');
			if (!text) { if (el) el.remove(); return; }
			if (!el) {
				el = document.createElement('div');
				el.id = 'status';
				el.style.cssText = 'position:fixed;left:0;right:0;bottom:0;padding:6px 12px;font-size:13px;color:#E8A33D;background:rgba(0,0,0,.7);z-index:10';
				document.body.appendChild(el);
			}
			el.textContent = text;
		}

		function setImage(img, url) {
			img.onerror = () => { img.onerror = null; img.src = PLACEHOLDER; };
			img.src = url || PLACEHOLDER;
		}

		function showPlaying(track, progressMs) {
			if (view !== 'playing') {
				renderNowPlayingLayout();
				view = 'playing';
				shownKey = '';
			}
			progress = { ms: progressMs, at: Date.now(), duration: track.duration_ms };

			const key = `${track.name}|${track.artist}|${track.album}`;
			if (key === shownKey) return;
			shownKey = key;

			document.title = `${track.name} by ${track.artist} - Now Playing`;
			document.querySelector('.track').textContent = track.name || 'Unknown Track';
			document.querySelector('.artist').textContent = track.artist || 'Unknown Artist';
			document.querySelector('.album').textContent = track.album || '';
			setImage(document.querySelector('.art_image'), track.art);
			document.querySelector('.artwork').style.backgroundImage =
				track.art ? `url("${encodeURI(track.art)}")` : 'none';
			tick();
		}

		function formatTime(ms) {
			const s = Math.max(0, Math.floor(ms / 1000));
			return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
		}

		// Updates the elapsed / total time line once a second while playing.
		function tick() {
			const el = document.querySelector('#main .number');
			if (!el) return;
			if (progress.ms == null || !progress.duration) { el.textContent = ''; return; }
			const elapsed = Math.min(progress.duration, progress.ms + (Date.now() - progress.at));
			el.textContent = `${formatTime(elapsed)} / ${formatTime(progress.duration)}`;
		}
		setInterval(() => { if (view === 'playing') tick(); }, 1000);

		function showIdle(idle, notAuthorised) {
			const last = idle.last_played;
			const key = JSON.stringify([idle.user, idle.listen_count, last && last.name, last && last.artist,
				(idle.top_albums || []).map(a => a.art), notAuthorised]);
			if (view === 'idle' && key === lastIdleKey) return;
			renderIdleLayout();
			view = 'idle';
			lastIdleKey = key;
			shownKey = '';

			document.querySelector('.user').textContent = idle.user || '';
			document.querySelector('.scrobbles').textContent =
				idle.listen_count != null ? Number(idle.listen_count).toLocaleString() : '–';
			document.querySelector('.last_played .track').textContent = last ? last.name : '–';
			document.querySelector('.last_played .artist').textContent = last ? last.artist : '';
			document.title = last ? `Last Played: ${last.name} by ${last.artist}` : 'Now Playing';

			const rangeLabels = { this_week: 'This Week', week: 'Last Week', this_month: 'This Month',
				month: 'Last Month', this_year: 'This Year', year: 'Last Year', all_time: 'All Time' };
			document.querySelector('.list').textContent =
				`Top Albums - ${rangeLabels[idle.stats_range] || idle.stats_range || ''}`;

			const albums = document.querySelector('.albums');
			for (const album of idle.top_albums || []) {
				const img = document.createElement('img');
				img.className = 'top_albums';
				img.alt = `${album.name} by ${album.artist}`;
				setImage(img, album.art);
				albums.appendChild(img);
			}

			if (notAuthorised) {
				const n = document.createElement('div');
				n.className = 'notice';
				n.textContent = 'Spotify login needed: open spotify_login.php through an SSH tunnel (see PI.md).';
				document.querySelector('.user').after(n);
			}
		}

		function renderNowPlayingLayout() {
			document.getElementById('container').innerHTML = `
				<div class="artwork"></div>
				<section id="main">
					<img class="art_image" src="${PLACEHOLDER}" width="500" height="500" alt="">
					<div class="text">
						<div class="track"></div>
						<div class="artist"></div>
						<div class="album"></div>
						<div class="number"></div>
					</div>
				</section>
			`;
		}

		function renderIdleLayout() {
			document.getElementById('container').innerHTML = `
				<div class="user"></div>
				<div class="stat_box">
					<div class="header">Scrobbles</div>
					<div class="scrobbles"></div>
				</div>
				<div class="stat_box last_played">
					<div class="header">Last Played</div>
					<div class="play_box">
						<div class="track"></div>
						<div class="artist"></div>
					</div>
				</div>
				<div class="list"></div>
				<div class="albums"></div>
			`;
		}

		document.addEventListener('DOMContentLoaded', poll);
	</script>
</head>
<body>
	<div id="container"></div>
</body>
</html>
