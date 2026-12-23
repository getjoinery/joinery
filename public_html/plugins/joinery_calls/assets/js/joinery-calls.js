/**
 * Joinery Calls — the browser side of a call (specs/calls_plugin.md §5).
 *
 * Two pages load it. On a member's Calls page, /profile/call, it starts a
 * call and lists and ends the member's open calls. On /call it is the call:
 * with a code after '#', this script reads the code (which
 * never reaches the server), joins, and then polls the site's call_poll
 * action. The poll carries this browser's handshake messages out and brings
 * the others' in; once two browsers have swapped them, audio and video go
 * straight between them and the site carries none of it.
 *
 * The handshake follows the "perfect negotiation" pattern: of two
 * participants, the one with the lower id is polite and gives way when two
 * offers cross. A connection is closed only when it reports failed or closed
 * itself, or the other person left on purpose: someone not seen lately
 * (a deploy, a slow minute) keeps their connection.
 *
 * Polling runs every second while a handshake is under way (at most 30
 * seconds a handshake), every four seconds otherwise, and keeps going while
 * the tab is hidden: a call goes on in a background tab.
 *
 * Uses only the browser's own RTCPeerConnection and getUserMedia.
 *
 * @version 1.3.1 - your own shared screen is not mirrored, as your camera is
 * @version 1.3.0 - a screen is shared from a browser with no camera, or with neither camera nor microphone; when it stops,
 *                  the tile goes back to what it was, here and at the others
 * @version 1.2.0 - an admin is pointed at the relay settings when a connection fails; Email link (mailto); a guest asked to sign in comes back to the call after signing in
 * @version 1.1.0 - the start button and open calls are on /profile/call; /call with no code says to open the link
 * @version 1.0.1 - the poll backs off at most 15 seconds after failures
 * @version 1.0
 */
(function () {
	'use strict';

	var FAST_MS = 1000;
	var SLOW_MS = 4000;
	var HANDSHAKE_MS = 30000;
	var STORE_PREFIX = 'joinery_calls:';

	var root = document.getElementById('jcall');
	if (!root) { return; }
	var boot = {};
	try { boot = JSON.parse(document.getElementById('jcall-boot').textContent || '{}'); } catch (e) { boot = {}; }

	function $(id) { return document.getElementById(id); }
	function show(id) {
		['jcall-home', 'jcall-nolink', 'jcall-lobby', 'jcall-room', 'jcall-ended'].forEach(function (s) {
			if ($(s)) { $(s).hidden = (s !== id); }
		});
	}
	function say(el, text) {
		el.textContent = text || '';
		el.hidden = !text;
	}

	if (boot.page === 'home') {
		home();
		return;
	}

	var code = (location.hash || '').replace(/^#/, '');
	window.addEventListener('hashchange', function () { location.reload(); });

	if (!code) {
		if (!resumeAfterSignIn()) { show('jcall-nolink'); }
	} else {
		lobby();
	}

	/**
	 * A guest asked to sign in (calls for members only) leaves with the code
	 * kept in this browser, never in the sign-in address, and sign-in brings
	 * them back to /call with no code: pick the call up again here.
	 */
	function resumeAfterSignIn() {
		var kept = null;
		try {
			kept = JSON.parse(localStorage.getItem(STORE_PREFIX + 'resume') || 'null');
			localStorage.removeItem(STORE_PREFIX + 'resume');
		} catch (e) { kept = null; }
		if (!kept || !kept.code || Date.now() - (kept.at || 0) > 15 * 60 * 1000) { return false; }
		location.replace(location.pathname + '#' + kept.code);
		return true;
	}

	// =================================================================
	// Home: start a call, the member's open calls
	// =================================================================

	function home() {
		show('jcall-home');
		var start = $('jcall-start');
		if (start) {
			start.addEventListener('click', function () {
				start.disabled = true;
				window.joineryApi.post('joinery_calls/call_start', {}).then(function (data) {
					location.href = data.url;
				}).catch(function (err) {
					start.disabled = false;
					say($('jcall-home-error'), err.message);
				});
			});
		}
		drawOpenCalls(boot.open_calls || []);
	}

	function drawOpenCalls(calls) {
		var wrap = $('jcall-open-wrap');
		var list = $('jcall-open');
		if (!wrap || !list) { return; }
		list.textContent = '';
		wrap.hidden = calls.length === 0;
		calls.forEach(function (c) {
			var li = document.createElement('li');
			var started = new Date(String(c.started).replace(' ', 'T').replace(/(\.\d+)?$/, 'Z'));
			var text = document.createElement('span');
			text.textContent = 'Started ' + (isNaN(started) ? c.started : started.toLocaleString())
				+ ' · open, ' + c.people + (c.people === 1 ? ' person' : ' people');
			var end = document.createElement('button');
			end.type = 'button';
			end.className = 'btn btn-secondary btn-sm';
			end.textContent = 'End';
			end.addEventListener('click', function () {
				end.disabled = true;
				window.joineryApi.post('joinery_calls/call_start', { end: true, room_id: c.room_id }).then(function (data) {
					drawOpenCalls(data.open_calls || []);
				}).catch(function (err) {
					end.disabled = false;
					say($('jcall-home-error'), err.message);
				});
			});
			li.appendChild(text);
			li.appendChild(document.createTextNode(' '));
			li.appendChild(end);
			list.appendChild(li);
		});
	}

	// =================================================================
	// Lobby: camera preview, a name for a guest, Join
	// =================================================================

	var localStream = null;
	var cameraTrack = null;
	var screenTrack = null;
	var screenStream = null;

	function lobby() {
		show('jcall-lobby');
		forgetStaleToken();
		var signin = $('jcall-signin');
		if (signin) {
			signin.addEventListener('click', function () {
				try { localStorage.setItem(STORE_PREFIX + 'resume', JSON.stringify({ code: code, at: Date.now() })); } catch (e) {}
			});
			return;
		}
		getMedia().then(function () {
			$('jcall-preview').srcObject = localStream;
		});
		var name = $('jcall-name');
		if (name) {
			try { name.value = localStorage.getItem(STORE_PREFIX + 'name') || ''; } catch (e) {}
			name.addEventListener('keydown', function (e) { if (e.key === 'Enter') { join(); } });
		}
		$('jcall-join').addEventListener('click', join);
	}

	/**
	 * A tab reloaded mid-call says it is gone (its connections are gone with
	 * the page) and joins afresh. A duplicated tab carries a copy of the
	 * original's token: it must not use or retire it, only drop it.
	 */
	function forgetStaleToken() {
		var stored = readStored();
		if (!stored) { return; }
		clearStored();
		var nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || null;
		if (nav && nav.type === 'reload') {
			window.joineryApi.post('joinery_calls/call_poll', { token: stored.token, leave: true }).catch(function () {});
		}
	}

	function getMedia() {
		var note = $('jcall-media-note');
		if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
			say(note, 'This browser cannot use a camera or microphone here. You can still join and see and hear the others.');
			return Promise.resolve();
		}
		return navigator.mediaDevices.getUserMedia({ audio: true, video: true }).catch(function () {
			return navigator.mediaDevices.getUserMedia({ audio: true, video: false }).then(function (s) {
				say(note, 'No camera: you will join with sound only.');
				return s;
			});
		}).then(function (stream) {
			localStream = stream;
			cameraTrack = stream.getVideoTracks()[0] || null;
		}).catch(function () {
			say(note, 'The browser was not allowed to use the camera or microphone. You can still join and see and hear the others; to be seen and heard, allow them in the browser and reload.');
		});
	}

	// =================================================================
	// Joining and the poll loop
	// =================================================================

	var me = 0;
	var token = '';
	var roomId = 0;
	var iceServers = [];
	var peers = {};          // id -> peer
	var outbox = [];         // signals waiting for the next poll
	var sending = [];        // signals in the poll now in flight
	var loop = null;
	var finished = false;

	function join() {
		var btn = $('jcall-join');
		var nameEl = $('jcall-name');
		var name = nameEl ? nameEl.value.trim() : '';
		if (nameEl && !name) {
			say($('jcall-lobby-error'), 'Type the name the others will see.');
			nameEl.focus();
			return;
		}
		if (nameEl) { try { localStorage.setItem(STORE_PREFIX + 'name', name); } catch (e) {} }
		btn.disabled = true;
		say($('jcall-lobby-error'), '');
		window.joineryApi.post('joinery_calls/call_join', { code: code, name: name }).then(function (data) {
			me = data.participant_id;
			token = data.token;
			roomId = data.room_id;
			iceServers = data.ice_servers || [];
			writeStored({ token: token, id: me });
			$('jcall-end').hidden = !data.starter;
			enterRoom(data.people || []);
		}).catch(function (err) {
			btn.disabled = false;
			say($('jcall-lobby-error'), err.message);
		});
	}

	function enterRoom(people) {
		show('jcall-room');
		addTile(me, 'You', true);
		if (localStream) { tileVideo(me).srcObject = localStream; }
		$('jcall-preview').srcObject = null;
		wireControls();
		fillDevicePickers();
		applyPeople(people, []);
		loop = window.joineryPoll.create({
			action: 'joinery_calls/call_poll',
			pauseWhenHidden: false,
			// After a failed poll (a deploy, a network blip) look again within
			// 15 seconds: someone joining then would otherwise wait up to a
			// minute for their handshake.
			maxBackoffMs: 15000,
			interval: function () { return handshaking() ? FAST_MS : SLOW_MS; },
			body: function () {
				if (finished) { return null; }
				sending = outbox;
				outbox = [];
				return { token: token, signals: sending };
			},
			onData: function (data) {
				sending = [];
				onPoll(data);
			},
			onError: function (err) {
				// The poll did not land: its signals go out with the next one.
				outbox = sending.concat(outbox);
				sending = [];
				if (err && err.data && err.data.reason === 'not_in_call') {
					finish('You are no longer in this call', 'Open the link again to rejoin.');
				}
			}
		}).start();
		window.addEventListener('pagehide', leaveOnUnload);
		status();
	}

	function onPoll(data) {
		if (finished) { return; }
		if (data.ended) {
			finish('The call has ended', 'The person who started it ended it for everyone.');
			return;
		}
		applyPeople(data.people || [], data.left || []);
		(data.signals || []).forEach(receive);
		status();
	}

	/** Start a connection to anyone new; close one to anyone who left on purpose. */
	function applyPeople(people, left) {
		var present = {};
		people.forEach(function (p) {
			if (p.you) { return; }
			present[p.id] = true;
			var peer = peers[p.id] || makePeer(p.id);
			peer.name = p.name;
			tileLabel(p.id, p.name);
		});
		left.forEach(function (id) {
			if (peers[id]) { dropPeer(id); }
		});
		Object.keys(peers).forEach(function (id) {
			var tile = tileEl(id);
			if (tile) { tile.classList.toggle('is-away', !present[id]); }
		});
	}

	function send(to, kind, payload) {
		outbox.push({ to: to, kind: kind, payload: JSON.stringify(payload) });
		if (loop) { loop.poke(); }
	}

	// =================================================================
	// One connection per other person
	// =================================================================

	function makePeer(id) {
		id = Number(id);
		var pc = new RTCPeerConnection({ iceServers: iceServers });
		var peer = {
			id: id,
			name: '',
			pc: pc,
			polite: me < id,
			makingOffer: false,
			ignoreOffer: false,
			queue: Promise.resolve(),
			handshakeUntil: Date.now() + HANDSHAKE_MS,
			connected: false,
			failed: false,
			relay: false,
			video: null      // the sender this browser's picture goes out on, once there has been one
		};
		peers[id] = peer;
		addTile(id, '', false);

		if (localStream) {
			localStream.getAudioTracks().forEach(function (t) { pc.addTrack(t, localStream); });
		} else {
			pc.addTransceiver('audio', { direction: 'recvonly' });
		}
		if (screenTrack || cameraTrack) {
			sendVideo(peer, screenTrack || cameraTrack);
		} else {
			pc.addTransceiver('video', { direction: 'recvonly' });
		}

		pc.onnegotiationneeded = function () {
			peer.makingOffer = true;
			peer.handshakeUntil = Date.now() + HANDSHAKE_MS;
			pc.setLocalDescription().then(function () {
				send(id, 'offer', pc.localDescription);
			}).catch(function () {}).then(function () { peer.makingOffer = false; });
		};
		pc.onicecandidate = function (e) {
			if (e.candidate) { send(id, 'candidate', e.candidate.toJSON()); }
		};
		pc.ontrack = function (e) {
			var v = tileVideo(id);
			if (!v) { return; }
			var stream = e.streams[0] || new MediaStream([e.track]);
			v.srcObject = stream;
			// They stopped sending this track (a shared screen, with no camera
			// behind it): draw what is left, or its last picture stays up.
			stream.onremovetrack = function () {
				var tile = tileVideo(id);
				if (tile) { tile.srcObject = stream.getTracks().length ? new MediaStream(stream.getTracks()) : null; }
			};
		};
		pc.onconnectionstatechange = function () {
			var state = pc.connectionState;
			if (state === 'connected') {
				peer.connected = true;
				peer.failed = false;
				checkRelay(peer);
			} else if (state === 'failed') {
				peer.failed = true;
				peer.connected = false;
			} else if (state === 'closed') {
				dropPeer(id);
				return;
			}
			status();
		};
		return peer;
	}

	function receive(signal) {
		var peer = peers[signal.from] || makePeer(signal.from);
		var pc = peer.pc;
		var payload;
		try { payload = JSON.parse(signal.payload); } catch (e) { return; }
		peer.queue = peer.queue.then(function () {
			if (signal.kind === 'candidate') {
				return pc.addIceCandidate(payload).catch(function (e) {
					if (!peer.ignoreOffer) { throw e; }
				});
			}
			var collision = payload.type === 'offer' && (peer.makingOffer || pc.signalingState !== 'stable');
			peer.ignoreOffer = !peer.polite && collision;
			if (peer.ignoreOffer) { return; }
			peer.handshakeUntil = Date.now() + HANDSHAKE_MS;
			return pc.setRemoteDescription(payload).then(function () {
				if (payload.type === 'offer') {
					return pc.setLocalDescription().then(function () {
						send(peer.id, 'answer', pc.localDescription);
					});
				}
			});
		}).catch(function () {});
	}

	function dropPeer(id) {
		var peer = peers[id];
		if (!peer) { return; }
		delete peers[id];
		try { peer.pc.close(); } catch (e) {}
		var tile = tileEl(id);
		if (tile) { tile.remove(); }
		status();
	}

	/** Whether any connection is still mid-handshake, inside its 30 seconds. */
	function handshaking() {
		var now = Date.now();
		return Object.keys(peers).some(function (id) {
			var p = peers[id];
			return !p.connected && !p.failed && now < p.handshakeUntil;
		});
	}

	/** Note when a connection runs through the operator's relay. */
	function checkRelay(peer) {
		peer.pc.getStats().then(function (stats) {
			var pairId = null;
			stats.forEach(function (s) {
				if (s.type === 'transport' && s.selectedCandidatePairId) { pairId = s.selectedCandidatePairId; }
			});
			var pair = null;
			stats.forEach(function (s) {
				if (s.type === 'candidate-pair' && (s.id === pairId || (!pairId && s.nominated && s.state === 'succeeded'))) { pair = s; }
			});
			var local = pair ? stats.get(pair.localCandidateId) : null;
			peer.relay = !!(local && local.candidateType === 'relay');
			status();
		}).catch(function () {});
	}

	// =================================================================
	// Tiles and the status line
	// =================================================================

	function tileEl(id) { return root.querySelector('.jcall-tile[data-id="' + Number(id) + '"]'); }
	function tileVideo(id) { var t = tileEl(id); return t ? t.querySelector('video') : null; }

	function addTile(id, label, mine) {
		if (tileEl(id)) { return; }
		var tile = document.createElement('figure');
		tile.className = 'jcall-tile' + (mine ? ' is-me' : '');
		tile.setAttribute('data-id', String(Number(id)));
		var v = document.createElement('video');
		v.autoplay = true;
		v.playsInline = true;
		if (mine) { v.muted = true; }
		var cap = document.createElement('figcaption');
		cap.textContent = label;
		var state = document.createElement('span');
		state.className = 'jcall-tile-state';
		tile.appendChild(v);
		tile.appendChild(cap);
		tile.appendChild(state);
		$('jcall-grid').appendChild(tile);
	}

	function tileLabel(id, name) {
		var t = tileEl(id);
		if (t) { t.querySelector('figcaption').textContent = name; }
	}

	function status() {
		var ids = Object.keys(peers);
		var now = Date.now();
		var waiting = ids.length === 0;
		var relay = false;
		var anyFailed = false;
		ids.forEach(function (id) {
			var p = peers[id];
			var state = '';
			if (p.connected) {
				state = p.relay ? 'connected through the relay' : '';
				relay = relay || p.relay;
			} else if (p.failed) {
				anyFailed = true;
				state = 'Could not connect directly. One of you may be on a network that blocks direct calls'
					+ (hasTurn() ? '.' : ', and this site has no relay set up.');
			} else if (now >= p.handshakeUntil) {
				state = 'Could not connect directly yet. Still trying.';
			} else {
				state = 'Connecting…';
			}
			var t = tileEl(id);
			if (t) { t.querySelector('.jcall-tile-state').textContent = state; }
		});
		var line = waiting
			? 'Waiting for others to join. Send them this page\'s link (Copy link).'
			: (ids.length + 1) + ' people in the call' + (relay ? ', connected through the relay' : '') + '.';
		$('jcall-status').textContent = line;
		adminHint(anyFailed);
	}

	/**
	 * For an admin of this site only (boot.relay_settings_url): where to fix
	 * a call that will not connect. Everyone else sees the plain message.
	 */
	function adminHint(failed) {
		var hint = $('jcall-admin-hint');
		if (!hint || !boot.relay_settings_url) { return; }
		if (!failed) { hint.hidden = true; return; }
		hint.textContent = '';
		hint.appendChild(document.createTextNode(hasTurn()
			? 'You manage this site: the call did not connect through the relay either. Check the relay under '
			: 'You manage this site: a TURN relay lets calls like this connect. Set one up under '));
		var a = document.createElement('a');
		a.href = boot.relay_settings_url;
		a.target = '_blank';
		a.rel = 'noopener';
		a.textContent = 'Calls settings';
		hint.appendChild(a);
		hint.appendChild(document.createTextNode('.'));
		hint.hidden = false;
	}

	function hasTurn() {
		return iceServers.some(function (s) {
			return [].concat(s.urls || []).some(function (u) { return /^turns?:/.test(u); });
		});
	}

	// =================================================================
	// Controls
	// =================================================================

	function wireControls() {
		var mic = $('jcall-mic');
		var cam = $('jcall-cam');
		var screen = $('jcall-screen');

		mic.disabled = !localStream || localStream.getAudioTracks().length === 0;
		cam.disabled = !cameraTrack;
		screen.disabled = !(navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia);

		mic.addEventListener('click', function () {
			var on = mic.getAttribute('aria-pressed') !== 'true';
			localStream.getAudioTracks().forEach(function (t) { t.enabled = !on; });
			mic.setAttribute('aria-pressed', on ? 'true' : 'false');
			mic.textContent = on ? 'Unmute' : 'Mute';
		});
		cam.addEventListener('click', function () {
			var off = cam.getAttribute('aria-pressed') !== 'true';
			if (cameraTrack) { cameraTrack.enabled = !off; }
			cam.setAttribute('aria-pressed', off ? 'true' : 'false');
			cam.textContent = off ? 'Camera on' : 'Camera off';
		});
		screen.addEventListener('click', function () {
			if (screenTrack) { stopScreen(); return; }
			navigator.mediaDevices.getDisplayMedia({ video: true }).then(function (s) {
				screenStream = s;
				screenTrack = s.getVideoTracks()[0];
				screenTrack.addEventListener('ended', stopScreen);
				useVideoTrack(screenTrack);
				screen.setAttribute('aria-pressed', 'true');
				screen.textContent = 'Stop sharing';
			}).catch(function () {});
		});
		$('jcall-copy').addEventListener('click', function () {
			var btn = $('jcall-copy');
			var done = function () { btn.textContent = 'Link copied'; setTimeout(function () { btn.textContent = 'Copy link'; }, 2000); };
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(location.href).then(done).catch(function () { window.prompt('Copy this link', location.href); });
			} else {
				window.prompt('Copy this link', location.href);
			}
		});
		// Email link opens the member's own mail program with the link filled
		// in (mailto:), so the link never passes through the site.
		$('jcall-email').href = 'mailto:?subject=' + encodeURIComponent('Join my call')
			+ '&body=' + encodeURIComponent('Join my call: ' + location.href + '\n\nOpen the link in your browser. Nothing to install.');
		$('jcall-leave').addEventListener('click', function () {
			leave();
			finish('You left the call', 'Open the link again to rejoin while the call is open.');
		});
		$('jcall-end').addEventListener('click', function () {
			if (!window.confirm('End this call for everyone in it?')) { return; }
			window.joineryApi.post('joinery_calls/call_start', { end: true, room_id: roomId }).then(function () {
				leave();
				finish('The call has ended', 'You ended it for everyone.');
			}).catch(function (err) { $('jcall-status').textContent = err.message; });
		});
		$('jcall-cam-pick').addEventListener('change', function () { switchDevice('videoinput', this.value); });
		$('jcall-mic-pick').addEventListener('change', function () { switchDevice('audioinput', this.value); });
	}

	function stopScreen() {
		if (!screenTrack) { return; }
		screenTrack.removeEventListener('ended', stopScreen);
		screenTrack.stop();
		screenTrack = null;
		useVideoTrack(cameraTrack);
		var screen = $('jcall-screen');
		screen.setAttribute('aria-pressed', 'false');
		screen.textContent = 'Share screen';
	}

	/** Send a different video track (camera, another camera, the screen) to everyone, or none (null). */
	function useVideoTrack(track) {
		Object.keys(peers).forEach(function (id) { sendVideo(peers[id], track); });
		var mine = tileVideo(me);
		if (mine) { mine.srcObject = track ? new MediaStream([track].concat(localStream ? localStream.getAudioTracks() : [])) : localStream; }
		var tile = tileEl(me);
		if (tile) { tile.classList.toggle('is-screen', track !== null && track === screenTrack); }
	}

	/**
	 * Send one person this video track, or none (null). The first one is added
	 * with the stream it belongs to, which is what makes it appear at their
	 * end; later ones take its place. The direction tells them whether a
	 * picture is coming at all, so their tile follows.
	 */
	function sendVideo(peer, track) {
		if (!peer.video) {
			if (track) { peer.video = peer.pc.addTrack(track, localStream || screenStream); }
			return;
		}
		peer.video.replaceTrack(track).catch(function () {});
		peer.pc.getTransceivers().forEach(function (t) {
			if (t.sender === peer.video) { t.direction = track ? 'sendrecv' : 'recvonly'; }
		});
	}

	function fillDevicePickers() {
		if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) { return; }
		navigator.mediaDevices.enumerateDevices().then(function (devices) {
			[['videoinput', 'jcall-cam-pick', cameraTrack], ['audioinput', 'jcall-mic-pick', localStream && localStream.getAudioTracks()[0]]].forEach(function (row) {
				var select = $(row[1]);
				var current = row[2] && row[2].getSettings ? row[2].getSettings().deviceId : '';
				select.textContent = '';
				devices.filter(function (d) { return d.kind === row[0]; }).forEach(function (d, i) {
					var o = document.createElement('option');
					o.value = d.deviceId;
					o.textContent = d.label || (row[0] === 'videoinput' ? 'Camera ' : 'Microphone ') + (i + 1);
					o.selected = d.deviceId === current;
					select.appendChild(o);
				});
				select.disabled = select.options.length < 2 || !row[2];
			});
		}).catch(function () {});
	}

	function switchDevice(kind, deviceId) {
		var wantVideo = kind === 'videoinput';
		var constraints = wantVideo ? { video: { deviceId: { exact: deviceId } } } : { audio: { deviceId: { exact: deviceId } } };
		navigator.mediaDevices.getUserMedia(constraints).then(function (s) {
			var track = wantVideo ? s.getVideoTracks()[0] : s.getAudioTracks()[0];
			var old = wantVideo ? cameraTrack : localStream.getAudioTracks()[0];
			if (old) {
				track.enabled = old.enabled;
				localStream.removeTrack(old);
				old.stop();
			}
			localStream.addTrack(track);
			if (wantVideo) {
				cameraTrack = track;
				if (!screenTrack) { useVideoTrack(track); }
			} else {
				Object.keys(peers).forEach(function (id) {
					peers[id].pc.getSenders().forEach(function (snd) {
						if (snd.track && snd.track.kind === 'audio') { snd.replaceTrack(track).catch(function () {}); }
					});
				});
			}
		}).catch(function () {});
	}

	// =================================================================
	// Leaving
	// =================================================================

	function leave() {
		if (!token || finished) { return; }
		window.joineryApi.post('joinery_calls/call_poll', { token: token, leave: true }).catch(function () {});
		clearStored();
	}

	function leaveOnUnload() {
		if (!token || finished) { return; }
		var form = new FormData();
		form.append('token', token);
		form.append('leave', '1');
		window.joineryApi.postForm('joinery_calls/call_poll', form, { keepalive: true }).catch(function () {});
	}

	function finish(title, text) {
		finished = true;
		if (loop) { loop.stop(); }
		window.removeEventListener('pagehide', leaveOnUnload);
		Object.keys(peers).forEach(dropPeer);
		[localStream, screenTrack ? new MediaStream([screenTrack]) : null].forEach(function (s) {
			if (s) { s.getTracks().forEach(function (t) { t.stop(); }); }
		});
		clearStored();
		$('jcall-ended-title').textContent = title;
		$('jcall-ended-text').textContent = text;
		show('jcall-ended');
	}

	// =================================================================
	// This tab's token (sessionStorage, per call)
	// =================================================================

	function readStored() {
		try { return JSON.parse(sessionStorage.getItem(STORE_PREFIX + code) || 'null'); } catch (e) { return null; }
	}
	function writeStored(v) {
		try { sessionStorage.setItem(STORE_PREFIX + code, JSON.stringify(v)); } catch (e) {}
	}
	function clearStored() {
		try { sessionStorage.removeItem(STORE_PREFIX + code); } catch (e) {}
	}
})();
