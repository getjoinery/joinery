# Joinery Calls

Voice and video calls in the browser. A member starts a call on their Calls page, `/profile/call`, and sends the link; whoever opens it joins, signed in or not, with nothing to install. Audio and video go straight between the browsers. The site only passes the few setup messages the browsers swap at the start (the handshake), and keeps track of who is in the call.

## Using it

- **Start:** a signed-in member opens `/profile/call` (Calls in the member menu) and clicks **Start a call**. The page moves to `/call#CODE`, which is the call's link. The link is shown in the address bar and by **Copy link**; the site keeps only a hash of the code and cannot show it again.
- **From a conversation:** while Messages is on, a conversation's header has **Call**. It starts a call, sends `Join my call: LINK` into the conversation as an ordinary message (sealed like any other in a protected conversation), and opens the call. Messages finds it through `SiteLinkRegistry`'s `call` role, which Calls fills in `serve.php` for a member who may start a call; neither plugin names the other.
- **Join:** anyone opening the link sees a camera preview, types a name if they are not signed in, and clicks **Join**. A signed-in member joins under their own name. With `joinery_calls_guests_may_join` off, only signed-in members may join: someone else is asked to sign in, and the page keeps the code in the browser (never in the sign-in address) and picks the call up again after sign-in.
- **In the call:** mute, camera off, share the screen, pick the camera and microphone, copy the link, email the link (a `mailto:` link: the member's own mail program opens with the link filled in, and the link never passes through the site), leave. The member who started the call also has **End call for everyone**.
- **Open calls:** `/profile/call` lists the member's calls still open, with how many people are in each and an **End** button.
- A call ends when its starter ends it, or when nobody has used it for `joinery_calls_idle_hours` (24 by default). A tab in the background stays in the call.

## How it works

- **Two pages**, routed in `serve.php` and never cached:
  - `/call` (the `call` area, word `call`, fallback `meet`, at `/joinery_calls/call`): the call, for anyone holding its link. The code after `#` never reaches a server: the page's script reads it and posts it to `call_join`. The page sends `Referrer-Policy: no-referrer` and no analytics snippet. Opened with no code, it says to open the link that was sent.
  - `/profile/call` (the `home` area, profile scope, word `call`, fallback `calls`, at `/profile/joinery_calls/home`): the member's Calls page, to start a call and end their open ones. It sends a visitor who is not signed in to sign in.
- **Three actions**, all guest-reachable browser-session actions gated on `joinery_calls_active`:

| Action | Does |
|---|---|
| `joinery_calls/call_start` | Signed-in only. Starts a room (at most 5 open per member) and returns its link; with `end` and `room_id`, ends one the caller started. |
| `joinery_calls/call_join` | Takes the code and, for a guest, a name. Refuses an ended, idle or full room. Returns the participant id, a token for this tab, the STUN and TURN servers, and who is there. |
| `joinery_calls/call_poll` | Takes the token and the tab's queued handshake messages (`signals`: `to`, `kind`, `payload`). Stores them, returns who is there, who left on purpose (`left`) and the messages waiting for this tab, and deletes those. `leave` marks the tab gone. |

- **The rules** are in `includes/Calls.php`. A message's sender is always the token's participant. Each message is checked on its own: kind `offer`, `answer` or `candidate`; a recipient in the room; at most 16 KB; at most 100 waiting per sender. The site never reads a payload.
- **Presence:** a tab counts as present when it polled in the last 20 seconds. That is what the page shows and what "full" counts (`joinery_calls_max_people`, 2 to 6). It never closes a connection: a browser closes one only when the connection itself fails or closes, or the other person left on purpose.
- **Data:** `clr_call_rooms` (code hash, starter, times), `clp_call_participants` (token hash, name, member or null for a guest, seen and left times), `cls_call_signals` (waiting messages). Codes and tokens are 128 random bits; only their SHA-256 is stored. Deleting a room deletes its participants and messages.
- **The browser side** is `assets/js/joinery-calls.js`, using only the browser's `RTCPeerConnection` and `getUserMedia`. The handshake is the "perfect negotiation" pattern; of two people, the lower id gives way when offers cross. It polls with `joineryPoll` (`pauseWhenHidden: false`): every second while a handshake is under way (at most 30 seconds each), every four seconds otherwise. Messages ride on the next poll. A tab keeps its token in `sessionStorage`; a reloaded tab retires its old token and joins afresh, and a duplicated tab drops the copy it inherited.
- **Cleanup:** the hourly task `PruneCalls` deletes ended and idle rooms, and messages nobody fetched in five minutes.

## Request budget

A tab in a call makes about 900 requests an hour. Guests in calls have a budget of their own, `joinery_calls_guest_rate_limit_requests` per `joinery_calls_guest_rate_limit_window` (6,000 an hour), declared in each action's descriptor as `guest_rate_limit` ([API § Rate Limiting](../../../docs/api.md#rate-limiting)). A guest's check-ins (`call_poll`) are counted per person in the call (`'per' => 'Calls::budgetCaller'`), so guests behind one office address do not share a count; joining and starting, and a check-in whose token names no one, are counted per address. Signed-in members are counted on their own browser budget.

## STUN and TURN

Settings, under **Connecting (STUN and TURN)**:

- `joinery_calls_stun_urls`: STUN servers, one per line. Default `stun:stun.l.google.com:19302`. Google sees each caller's address when the call starts, and nothing of the call.
- `joinery_calls_turn_urls` and `joinery_calls_turn_secret`: the operator's own TURN relay (coturn with `use-auth-secret`). Each joiner gets a credential good for two hours: user name the expiry time, password `base64(HMAC-SHA1(secret, user name))`. The secret never reaches a browser.

Only lines of the shape `stun:host[:port]` (or `turn:`/`turns:host[:port][?transport=udp|tcp]`) are accepted on save and handed out.

The plugin does not install coturn. A starting `/etc/turnserver.conf` for coturn 4.6, with `turn.example.com` and the secret replaced:

```
listening-port=3478
tls-listening-port=5349
realm=turn.example.com
cert=/etc/letsencrypt/live/turn.example.com/fullchain.pem
pkey=/etc/letsencrypt/live/turn.example.com/privkey.pem
fingerprint
use-auth-secret
static-auth-secret=SAME_AS_THE_TURN_SHARED_SECRET_SETTING
min-port=49152
max-port=65535
no-cli
no-multicast-peers
no-loopback-peers
denied-peer-ip=0.0.0.0-0.255.255.255
denied-peer-ip=10.0.0.0-10.255.255.255
denied-peer-ip=100.64.0.0-100.127.255.255
denied-peer-ip=127.0.0.0-127.255.255.255
denied-peer-ip=169.254.0.0-169.254.255.255
denied-peer-ip=172.16.0.0-172.31.255.255
denied-peer-ip=192.0.0.0-192.0.0.255
denied-peer-ip=192.168.0.0-192.168.255.255
denied-peer-ip=198.18.0.0-198.19.255.255
denied-peer-ip=::1
denied-peer-ip=::ffff:0.0.0.0-::ffff:255.255.255.255
denied-peer-ip=fc00::-fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff
denied-peer-ip=fe80::-febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff
user-quota=12
total-quota=600
max-bps=500000
# Only when the server's own address is private (behind a router or a cloud NAT):
# external-ip=PUBLIC_ADDRESS/PRIVATE_ADDRESS
```

Then the settings: `turns:turn.example.com:5349` and `turn:turn.example.com:3478?transport=udp` as the relay addresses, and the same secret. Open 3478 (UDP and TCP), 5349 (TCP) and 49152-65535 (UDP) on the server's firewall.

- The `denied-peer-ip` lines and `no-loopback-peers` keep a call link from opening the relay onto the operator's internal network. Do not add the relay's own public address: two callers relayed through the same server reach each other at that address.
- `user-quota` and `total-quota` cap relayed sessions per credential and in all; `max-bps` caps each session's bytes per second (500000 is 4 Mbit/s, ample for one video stream). Raise them for a busy site.
- `external-ip` is for a server whose network card holds a private address, where the public one belongs to a router in front of it: without it, coturn hands callers an address they cannot reach.

A call already going through the relay outlasts its credential: coturn renews an allocation made with it after the two hours are up (checked with coturn 4.6.1), and only a new allocation needs a fresh one, which joining always hands out.

Without a relay, some calls between strict networks do not connect; the page says "Could not connect directly". An admin of the site (`config:write`) also sees a link to the Calls settings there. When a connection runs through the relay, the page says so.

## Limits

- Each caller's browser sees the others' internet addresses, as in any direct call. The page says so.
- The browsers encrypt the call between themselves. The site passes the handshake, so a site that altered it could put itself in the middle, as with every browser call service.
- Anyone holding the link can join until the call is full or ended (signed-in members only, with `joinery_calls_guests_may_join` off).
- Every browser sends to every other one, so calls stop at 6 people.

## Tests

- `tests/calls_test.php` (`joinery_calls`, db): starting, joining, the message rules, presence, leaving and ending, the TURN credential, the line shapes, the prune, and the guest budget rule.
- `tests/functional/api/guest_action_budget_test.php` (`api_guest_action_budget`, db, dev only): a guest's requests to a calls action are written under `action:joinery_calls`, a live token's check-ins under `action:joinery_calls:each` with that person's key, a member's under `api`.
