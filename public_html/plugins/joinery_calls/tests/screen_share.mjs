/**
 * assets/js/joinery-calls.js under Node: two or three browsers in one call,
 * and what each one's tiles show while a screen is shared and after.
 *
 * The page, the site's poll and RTCPeerConnection are stand-ins. The
 * connection follows the rules a shared screen depends on: addTrack() takes a
 * sender that has never sent or makes a new one, replaceTrack() tells the other
 * side nothing, a direction change does, and the other side's track event comes
 * only when a track starts to be sent. Real browsers and real pictures are
 * checked by hand.
 *
 * @version 1.0
 */
import fs from 'fs';
import vm from 'vm';
import path from 'path';
import { fileURLToPath } from 'url';

const here = path.dirname(fileURLToPath(import.meta.url));
const src = fs.readFileSync(process.argv[2] || path.join(here, '../assets/js/joinery-calls.js'), 'utf8');
let failed = 0;
function check(ok, label, detail) { console.log((ok ? 'PASS: ' : 'FAIL: ') + label + (ok || detail === undefined ? '' : ' -- ' + JSON.stringify(detail))); if (!ok) failed++; }
const settle = async () => { for (let i = 0; i < 20; i++) { await new Promise((r) => setImmediate(r)); } };

let serial = 0;
class Track {
	constructor(kind, name) { this.kind = kind; this.name = name; this.enabled = true; this.ended = false; }
	addEventListener() {}
	removeEventListener() {}
	stop() { this.ended = true; }
	getSettings() { return { deviceId: this.name }; }
}
class Stream {
	constructor(tracks, id) { this.id = id || 'stream' + (++serial); this.tracks = (tracks || []).slice(); this.onremovetrack = null; }
	getTracks() { return this.tracks.slice(); }
	getAudioTracks() { return this.tracks.filter((t) => t.kind === 'audio'); }
	getVideoTracks() { return this.tracks.filter((t) => t.kind === 'video'); }
	addTrack(t) { if (!this.tracks.includes(t)) { this.tracks.push(t); } }
	removeTrack(t) { this.tracks = this.tracks.filter((x) => x !== t); }
}

/** Every live connection, so a receiving track can say what its sender now sends. */
const senders = {};
const sends = (d) => d === 'sendrecv' || d === 'sendonly';
const receives = (d) => d === 'sendrecv' || d === 'recvonly';

class Connection {
	constructor() { this.list = []; this.signalingState = 'stable'; this.connectionState = 'new'; this.localDescription = null; this.streams = {}; this.asked = false; }
	make(kind, direction, byTrack) {
		const pc = this;
		const id = 'sender' + (++serial);
		const t = { kind, mid: null, byTrack, sent: false, arriving: false, dirty: true, dir: direction, receiver: new Track(kind, 'from a peer') };
		t.sender = { id, track: null, stream: null, replaceTrack(track) { t.sender.track = track; return Promise.resolve(); } };
		senders[id] = t.sender;
		Object.defineProperty(t, 'direction', { get() { return t.dir; }, set(d) { if (d !== t.dir) { t.dir = d; t.dirty = true; pc.need(); } } });
		this.list.push(t);
		this.need();
		return t;
	}
	addTransceiver(kind, options) { return this.make(kind, options.direction, false); }
	addTrack(track, stream) {
		let t = this.list.find((x) => x.kind === track.kind && !x.sender.track && !x.sent);
		if (t) { t.direction = receives(t.dir) ? 'sendrecv' : 'sendonly'; } else { t = this.make(track.kind, 'sendrecv', true); }
		t.sender.track = track;
		t.sender.stream = stream ? stream.id : null;
		return t.sender;
	}
	getSenders() { return this.list.map((t) => t.sender); }
	getTransceivers() { return this.list.slice(); }
	getStats() { return Promise.resolve(new Map()); }
	addIceCandidate() { return Promise.resolve(); }
	close() { this.signalingState = 'closed'; }
	need() {
		if (this.asked) { return; }
		this.asked = true;
		setImmediate(() => {
			this.asked = false;
			if (this.signalingState === 'stable' && this.list.some((t) => t.dirty) && this.onnegotiationneeded) { this.onnegotiationneeded(); }
		});
	}
	async setLocalDescription() {
		const answer = this.signalingState === 'have-remote-offer';
		const sections = [];
		this.list.forEach((t) => {
			if (answer && t.mid === null) { return; }
			if (t.mid === null) { t.mid = 'mid' + (++serial); t.offered = true; }
			let dir = t.dir;
			if (answer) {
				const s = sends(dir) && receives(t.theirs), r = receives(dir) && sends(t.theirs);
				dir = s && r ? 'sendrecv' : s ? 'sendonly' : r ? 'recvonly' : 'inactive';
				if (sends(dir)) { t.sent = true; }
				t.dirty = sends(t.dir) !== sends(dir);
			} else {
				t.dirty = false;
			}
			sections.push({ mid: t.mid, kind: t.kind, dir, sender: t.sender.id, stream: t.sender.stream });
		});
		this.localDescription = { type: answer ? 'answer' : 'offer', sections };
		this.signalingState = answer ? 'stable' : 'have-local-offer';
		if (answer) { this.done(); }
	}
	async setRemoteDescription(desc) {
		if (desc.type === 'offer' && this.signalingState === 'have-local-offer') {
			this.list.forEach((t) => { if (t.offered) { t.mid = null; t.offered = false; } t.dirty = true; });
		}
		desc.sections.forEach((s) => {
			let t = this.list.find((x) => x.mid === s.mid);
			if (!t) { t = this.list.find((x) => x.mid === null && x.byTrack && x.kind === s.kind); }
			if (!t) { t = this.make(s.kind, 'recvonly', false); t.dirty = false; }
			t.mid = s.mid;
			t.offered = false;
			t.theirs = s.dir;
			if (desc.type === 'answer' && sends(t.dir) && receives(s.dir)) { t.sent = true; }
			if (sends(s.dir) && !t.arriving) {
				t.arriving = true;
				t.receiver.from = s.sender;
				const stream = s.stream ? (this.streams[s.stream] = this.streams[s.stream] || new Stream([], s.stream)) : null;
				t.into = stream;
				if (stream) { stream.addTrack(t.receiver); }
				this.ontrack({ track: t.receiver, streams: stream ? [stream] : [] });
			} else if (!sends(s.dir) && t.arriving) {
				t.arriving = false;
				if (t.into) { t.into.removeTrack(t.receiver); if (t.into.onremovetrack) { t.into.onremovetrack({ track: t.receiver }); } }
			}
		});
		this.signalingState = desc.type === 'offer' ? 'have-remote-offer' : 'stable';
		if (desc.type === 'answer') { this.done(); }
	}
	done() {
		if (this.connectionState !== 'connected') { this.connectionState = 'connected'; setImmediate(() => this.onconnectionstatechange()); }
		if (this.list.some((t) => t.dirty)) { this.need(); }
	}
}

class El {
	constructor(tag, doc) { this.tag = tag; this.doc = doc; this.children = []; this.attrs = {}; this.on = {}; this.hidden = false; this.className = ''; this.textContent = ''; this.options = []; this.srcObject = null; this.classList = { toggle() {} }; }
	setAttribute(k, v) { this.attrs[k] = v; }
	getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
	addEventListener(t, f) { this.on[t] = f; }
	appendChild(c) { this.children.push(c); c.parent = this; return c; }
	remove() { this.parent.children = this.parent.children.filter((c) => c !== this); }
	querySelector(sel) {
		const m = /^(?:\.([\w-]+))?(\w+)?(?:\[data-id="(\d+)"\])?$/.exec(sel);
		const all = (e) => e.children.flatMap((c) => [c].concat(all(c)));
		return all(this === this.doc.root ? this.doc.ids['jcall-grid'] : this).find((c) => (!m[1] || c.className.split(' ').includes(m[1])) && (!m[2] || c.tag === m[2]) && (!m[3] || c.attrs['data-id'] === m[3])) || null;
	}
}

/** The site: who is there, and the messages each one has waiting. */
class Site {
	constructor() { this.browsers = []; }
	async join(name, has) {
		const site = this;
		const id = this.browsers.length + 1;
		const tracks = [];
		if (has.mic) { tracks.push(new Track('audio', name + ' microphone')); }
		if (has.camera) { tracks.push(new Track('video', name + ' camera')); }
		const doc = { ids: {}, getElementById(i) { return this.ids[i] || (this.ids[i] = new El('div', this)); }, createElement(t) { return new El(t, this); }, createTextNode(t) { return new El('#text', this); } };
		doc.root = doc.getElementById('jcall');
		doc.getElementById('jcall-grid');
		doc.getElementById('jcall-boot').textContent = '{"page":"call"}';
		delete doc.ids['jcall-signin'];
		const plain = doc.getElementById.bind(doc);
		doc.getElementById = (i) => (i === 'jcall-signin' || i === 'jcall-name') ? null : plain(i);
		const b = { id, name, doc, waiting: [], shares: 0 };
		const store = { getItem() { return null; }, setItem() {}, removeItem() {} };
		const ctx = {
			document: doc, console, JSON, Promise, Number, String, Object, Date, isNaN, encodeURIComponent, setTimeout: () => 0,
			location: { hash: '#abc', href: 'https://x.test/call#abc', pathname: '/call' }, performance: {}, localStorage: store, sessionStorage: store,
			MediaStream: Stream, RTCPeerConnection: Connection, FormData: class { append() {} },
			navigator: { mediaDevices: {
				async getUserMedia(want) {
					const got = tracks.filter((t) => want[t.kind]);
					if ((want.video && !has.camera) || !got.length) { throw new Error('NotFoundError'); }
					return new Stream(got);
				},
				async getDisplayMedia() { return new Stream([new Track('video', name + ' screen ' + (++b.shares))]); },
				async enumerateDevices() { return []; },
			} },
		};
		ctx.window = {
			addEventListener() {}, removeEventListener() {},
			joineryApi: { post: async () => ({ participant_id: id, token: 't' + id, room_id: 1, ice_servers: [], people: site.people(id) }) },
			joineryPoll: { create(o) { b.poll = o; return { start() { return this; }, stop() {}, poke() {} }; } },
		};
		vm.createContext(ctx);
		vm.runInContext(src, ctx);
		await settle();
		this.browsers.push(b);
		doc.getElementById('jcall-join').on.click();
		await settle();
		if (!b.poll) { throw new Error(name + ' could not join: ' + doc.getElementById('jcall-lobby-error').textContent); }
		await this.talk();
		return b;
	}
	people(me) { return this.browsers.map((b) => ({ id: b.id, name: b.name, you: b.id === me })); }
	/** Everyone polls until nobody has anything left to say. */
	async talk() {
		for (let round = 0; round < 12; round++) {
			for (const b of this.browsers) {
				const sent = b.poll.body();
				sent.signals.forEach((s) => this.browsers.find((x) => x.id === s.to).waiting.push({ from: b.id, kind: s.kind, payload: s.payload }));
				const mine = b.waiting;
				b.waiting = [];
				b.poll.onData({ people: this.people(b.id), left: [], signals: mine });
				await settle();
			}
		}
	}
	async press(b, id) { b.doc.getElementById(id).on.click(); await settle(); await this.talk(); }
}
/** What the tile of person `who` shows in browser b: the names of the tracks playing there. */
function tile(b, who) {
	const v = b.doc.root.querySelector('.jcall-tile[data-id="' + who.id + '"]').querySelector('video');
	const names = v.srcObject ? v.srcObject.getTracks().map((t) => (t.from ? (senders[t.from].track ? senders[t.from].track.name : 'frozen ' + t.kind) : t.name)) : [];
	return names.sort().join(', ') || 'nothing';
}

for (const [what, has, own] of [
	['a camera and a microphone', { camera: true, mic: true }, 'Ann camera, Ann microphone'],
	['a microphone and no camera', { mic: true }, 'Ann microphone'],
	['neither', {}, 'nothing'],
]) {
	const sound = has.mic ? 'Ann microphone, ' : '';
	// Ann joins second and first: which of the two gives way when offers cross changes with it.
	for (const order of ['second', 'first']) {
		const site = new Site();
		let ann, bob;
		if (order === 'second') { bob = await site.join('Bob', { camera: true, mic: true }); ann = await site.join('Ann', has); } else { ann = await site.join('Ann', has); bob = await site.join('Bob', { camera: true, mic: true }); }
		const label = what + ', joined ' + order + ': ';
		check(tile(bob, ann) === own && tile(ann, ann) === own, label + 'before, Bob sees and hears what Ann has', [tile(bob, ann), tile(ann, ann)]);
		await site.press(ann, 'jcall-screen');
		check(tile(bob, ann) === sound + 'Ann screen 1' && tile(ann, ann) === sound + 'Ann screen 1', label + 'her screen shows on her tile at both ends', [tile(bob, ann), tile(ann, ann)]);
		check(ann.doc.getElementById('jcall-screen').textContent === 'Stop sharing', label + 'and the button offers to stop');
		const cat = await site.join('Cat', {});
		check(tile(cat, ann) === sound + 'Ann screen 1', label + 'someone who joins meanwhile sees it too', tile(cat, ann));
		await site.press(ann, 'jcall-screen');
		check(tile(bob, ann) === own && tile(cat, ann) === own && tile(ann, ann) === own, label + 'stopped, the tile goes back at every end', [tile(bob, ann), tile(cat, ann), tile(ann, ann)]);
		await site.press(ann, 'jcall-screen');
		check(tile(bob, ann) === sound + 'Ann screen 2' && tile(cat, ann) === sound + 'Ann screen 2', label + 'shared again, it shows again', [tile(bob, ann), tile(cat, ann)]);
		check(tile(ann, bob) === 'Bob camera, Bob microphone', label + 'and Ann still sees and hears Bob', tile(ann, bob));
	}
}
process.exit(failed ? 1 : 0);
