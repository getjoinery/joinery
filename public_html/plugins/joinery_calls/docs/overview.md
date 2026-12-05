# Joinery Calls

Voice and video calls in the browser. A member starts a call at `/call` and sends the link; whoever opens it joins, signed in or not, with nothing to install. Audio and video go straight between the browsers. The site only passes the few setup messages the browsers swap at the start (the handshake), and keeps track of who is in the call.

## Using it

- **Start:** a signed-in member opens `/call` (Calls in the member menu) and clicks **Start a call**. The page moves to `/call#CODE`, which is the call's link. The link is shown in the address bar and by **Copy link**; the site keeps only a hash of the code and cannot show it again.
- **Join:** anyone opening the link sees a camera preview, types a name if they are not signed in, and clicks **Join**. A signed-in member joins under their own name.
- **In the call:** mute, camera off, share the screen, pick the camera and microphone, copy the link, leave. The member who started the call also has **End call for everyone**.
- **Open calls:** `/call` lists the member's calls still open, with how many people are in each and an **End** button.
- A call ends when its starter ends it, or when nobody has used it for `joinery_calls_idle_hours` (24 by default). A tab in the background stays in the call.

## How it works

- **One page, `/call`** (the `call` area, word `call`, fallback `meet`), routed in `serve.php` at `/joinery_calls/call`, never cached. The code after `#` never reaches a server: the page's script reads it and posts it to `call_join`. The page sends `Referrer-Policy: no-referrer` and no analytics snippet.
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

A tab in a call makes about 900 requests an hour. Guests in calls are counted on a budget of their own per address, `joinery_calls_guest_rate_limit_requests` per `joinery_calls_guest_rate_limit_window` (6,000 an hour), declared in each action's descriptor as `guest_rate_limit` ([API § Rate Limiting](../../../docs/api.md#rate-limiting)). Signed-in members are counted on their own browser budget.

## STUN and TURN

Settings, under **Connecting (STUN and TURN)**:

- `joinery_calls_stun_urls`: STUN servers, one per line. Default `stun:stun.l.google.com:19302`. Google sees each caller's address when the call starts, and nothing of the call.
- `joinery_calls_turn_urls` and `joinery_calls_turn_secret`: the operator's own TURN relay (coturn with `use-auth-secret`). Each joiner gets a credential good for two hours: user name the expiry time, password `base64(HMAC-SHA1(secret, user name))`. The secret never reaches a browser.

Only lines of the shape `stun:host[:port]` (or `turn:`/`turns:host[:port][?transport=udp|tcp]`) are accepted on save and handed out.

The plugin does not install coturn. A hand install needs `denied-peer-ip` for every private address range and `no-loopback-peers` (without them a call link opens the relay onto the operator's internal network), and `user-quota`, `total-quota` and `max-bps`. Do not deny the relay's own public address: two callers relayed through the same server reach each other at that address.

A call already going through the relay outlasts its credential: coturn renews an allocation made with it after the two hours are up (checked with coturn 4.6.1), and only a new allocation needs a fresh one, which joining always hands out.

Without a relay, some calls between strict networks do not connect; the page says "Could not connect directly". When a connection runs through the relay, the page says so.

## Limits

- Each caller's browser sees the others' internet addresses, as in any direct call. The page says so.
- The browsers encrypt the call between themselves. The site passes the handshake, so a site that altered it could put itself in the middle, as with every browser call service.
- Anyone holding the link can join until the call is full or ended.
- Every browser sends to every other one, so calls stop at 6 people.

## Tests

- `tests/calls_test.php` (`joinery_calls`, db): starting, joining, the message rules, presence, leaving and ending, the TURN credential, the line shapes, the prune, and the guest budget rule.
- `tests/functional/api/guest_action_budget_test.php` (`api_guest_action_budget`, db, dev only): a guest's requests to a calls action are written under `action:joinery_calls`, a member's under `api`.
