# Joinery Markets

A live price chart on a member's own site: candles, a watchlist, drawings the member makes, and a fixed set of built-in indicators. The page is `/profile/joinery_markets`.

Everything on the chart belongs to the member looking at it. Layout, watchlist and lines are saved per member, and no member can read or change another's.

## What the member sees

- **The bar across the top** — the symbol box, the interval buttons (1m, 5m, 15m, 30m, 1h, 4h, D, W), the extended-hours switch, the Indicators menu, the time-zone switch, a jump to the newest bar, the watchlist switch, and a chip naming the price source.
- **The drawing toolbar down the left** — the cursor, the line tools, the Fibonacci and Gann tools, the patterns, the forecasting and measuring tools, the brushes, arrows and shapes, the measure tool, the magnet, stay in drawing mode, lock all, hide all, and remove all. See [Drawings](#drawings).
- **The chart** — a price pane with candles, and one pane underneath for each indicator that wants its own. Wheel zooms, drag pans, dragging the price axis stretches it (double-click the axis to fit again), and the dividers between panes drag.
- **The watchlist** — symbol, last price, change, percent change and the extended-hours move. Click a row to open it; drag rows to reorder.
- **Demo data** — until a price source is connected the chart runs on made-up prices. A banner says so and the chart carries a DEMO watermark.

## Files

| File | What it is |
|---|---|
| `views/profile/index.php` | The page: app chrome, the starting state as JSON, the scripts |
| `assets/js/markets-math.js` | The arithmetic: the exchange clock, bar slots, every indicator's numbers. Pure functions; runs under node in the tests |
| `assets/js/markets-indicators.js` | The indicator list: each one's name, settings, numbers and what to draw; the default layout |
| `assets/js/markets-chart.js` | The canvas chart: panes, scales, candles, crosshair, zoom and pan |
| `assets/js/markets-tools.js` | The drawing tools: each one's anchors, defaults, levels, settings, icon, and the shapes it draws |
| `assets/js/markets-drawings.js` | The drawing engine every tool shares: placing, selecting, moving, the magnet, the style bar and settings dialog, undo, saving |
| `assets/js/markets-sidebar.js` | The toolbar down the left: groups, their menus, favourites, shortcuts |
| `assets/js/markets-app.js` | The page shell: the only file that talks to the server |
| `assets/css/markets.css` | Styles, scoped under `.jy-ui.jy-markets` |
| `includes/Markets.php` | Shared rules: who is asking, what a symbol is, cleaning what the page sends |
| `includes/MarketsAction.php` | The wrapper every action runs inside |
| `includes/MarketSessions.php` | The exchange clock on the server |
| `includes/sources/` | The price-source interface, the demo source and the Charles Schwab driver |
| `includes/MarketSavedBars.php` | 1-minute bars past the source's reach: what is missing, filling it, reading kept days back |
| `tasks/MarketsSaveBars.php` | The scheduled task that keeps finished days |
| `includes/MarketConnections.php` | A member's brokerage sign-in: its state, a fresh token, lapsing, disconnecting |
| `includes/oauth_consumers/MarketConnectionConsumer.php` | Receives a granted sign-in from the site's OAuth callback |
| `includes/oauth_providers/SchwabOAuthProvider.php` | The brokerage sign-in, offered through the core OAuth registry |
| `data/` | `MarketWorkspace`, `MarketDrawing`, `MarketConnection`, `MarketBarDay` |
| `logic/` | The page logic and the API actions |

The scripts are plain files loaded in order, each adding to one `JoineryMarkets` global. There is no build step and no chart library.

## Data

| Table | Holds |
|---|---|
| `mkw_market_workspaces` | One row per member: `mkw_layout` (symbol, interval, indicators and their settings, pane heights) and `mkw_watchlist`, both JSON |
| `mkd_market_drawings` | One row per drawing: member, symbol, `mkd_kind`, `mkd_points`, `mkd_style`. A drawing shows on every interval of its symbol |
| `mkc_market_connections` | One row per member and source: status (`active`, `reconnect_needed`, `disconnected`), when they connected, and the sealed tokens |
| `mkb_market_bar_days` | One row per member, source, symbol, interval and exchange day: that day's bars as JSON (`mkb_bars`, every session) and `mkb_bar_count`, 0 for a holiday. Written by the `MarketsSaveBars` task only |

A member deletes a line as a soft delete. Undoing that on the page saves the line again as a new row.

## API actions

All are `POST /api/v1/action/joinery_markets/{action}`, for a signed-in member, and are off when `joinery_markets_active` is off.

| Action | Input | Answer |
|---|---|---|
| `markets_bars` | `symbol`, `interval` (1m, 5m, 15m, 30m, D, W), `extended`, and either `count` with optional `to`, or `from` | `bars`, `more`, `source`, `demo` |
| `markets_quotes` | `symbols` (up to 51) | `quotes` keyed by symbol, `connection`, `demo`, `server_time` |
| `markets_workspace_save` | `layout` and/or `watchlist` | `ok` |
| `markets_drawings` | `symbol` | `drawings` |
| `markets_drawing_save` | `id` to change one, or `symbol` and `kind` to add one; `points`, `style` | `drawing` |
| `markets_drawing_delete` | `id` | `ok` |
| `markets_connect` | none | `url`, the brokerage's sign-in address |
| `markets_disconnect` | none | `connection`, `demo` |

`markets_bars` with `count` answers the newest `count` bars ending at `to` (now when absent) and says in `more` whether older ones may exist (true until an answer comes back empty, since a quiet symbol can have fewer bars than asked for in the window searched); the page pages back by asking again with `to` set just before its oldest bar. With `from` it answers every bar from that time on, which is how the page refreshes the newest few.

A request the member can fix (not a symbol, a full watchlist) comes back as an error with a sentence to show. A lapsed sign-in to the price source comes back as a normal answer, `{ ok: false, reason: 'reconnect' }`. A source that is busy or down comes back as an error carrying `reason`, so the page's poll loop backs off.

## Bars and time

A bar is `[t, open, high, low, close, volume]`, `t` in epoch seconds UTC at the bar's open. A daily bar is stamped 09:30 New York on its trading day; a weekly bar carries its first trading day's stamp.

The exchange clock is New York's: pre-market 04:00–09:30, regular 09:30–16:00, after hours 16:00–20:00, Monday to Friday. `MarketSessions.php` and `markets-math.js` carry the same daylight-saving rule, and `markets_math_test` checks they agree across a year. Exchange holidays are not modelled: a source simply has no bars for one.

The chart's time axis counts bars, not minutes, so nights and weekends take no room. Positions right of the newest bar are the slots where the next bars will open.

**1h and 4h are built in the browser** from 30-minute bars. Each session is cut from its own start, so regular-session hours open at 09:30, 10:30 and so on, and pre-market hours at 04:00, 05:00.

## Kept bars

A source serves 1-minute bars only so far back: `minuteReachDays()` on the source, 36 for Schwab, whose extended-hours history ends at 40,000 bars (about 40 days now that some symbols trade overnight). To scroll further, the site keeps finished days.

**The task.** `MarketsSaveBars` (Admin → System → Scheduled Tasks; not active until an admin activates it, since it spends the brokerage's request allowance) runs hourly. For each member with an `active` connection it takes the symbol their chart was left on and their watchlist, works out from the table which finished weekdays inside the reach are not kept, and fetches them with extended hours, about ten trading days per request, paced (`seconds_between_requests`, default 2) and capped (`requests_per_run`, default 60). What a run does not reach, the next does. A member with nothing missing costs no request at all, not even a token renewal. A lapsed sign-in is skipped; Schwab asking for fewer requests ends the run.

**Holidays.** A weekday with no bars between days that have them is kept with no bars, so it is not asked for again. Empty days before the first bar, with nothing kept before them, are not kept: the source's history may end there, and they are asked for again.

**Reading.** `markets_bars` for 1-minute bars from a connected source (`MarketSavedBars::bars()`) serves kept days from the table and asks the source only from the first weekday in the window that is not kept. Past the reach, a window holding no kept day steps back to the newest kept days before it, so paging back never stalls on a gap; `more` stays true while older bars or kept days may exist. Extended hours off drops a kept day's pre-market and after-hours bars. Demo data is never kept.

## Live prices

The page asks `markets_quotes` again every `joinery_markets_poll_seconds` (through `joinery-poll.js`, which pauses in a hidden tab and backs off on failure). Between answers it forms the newest bar itself from the latest price. Each time a bar closes it fetches the newest few bars again, so what stays on the chart is the source's own bar.

## Indicators

Each indicator is one entry in `markets-indicators.js`: its name, its settings, a `compute()` that calls `markets-math.js`, and a `plots()` that returns what the chart should draw.

| Indicator | Where | Settings |
|---|---|---|
| Moving average | on price | length, simple or exponential, source |
| VWAP | on price | restarts each trading day, regular open, week or month; source; up to three deviation bands |
| Day average level | on price | days; whether today counts at the current price. Drawn as one level with a label showing how far price is from it |
| Volume | on price, along the bottom | none |
| ADX trend strength | own pane | direction length, smoothing, the three thresholds, direction tint |
| MACD | own pane | fast, slow, signal lengths; source; average types |
| RSI | own pane | length, source, an average of the RSI, the two guide lines |

RSI and ADX use Wilder's smoothing. The VWAP band is the volume-weighted standard deviation of price around VWAP since the anchor. The day average is taken over daily closes whatever interval is on screen.

A member who has saved nothing starts with: MA 50, VWAP with one band, 5-day and 200-day levels, volume, ADX, MACD 12/26/9, RSI 14 with a 14 simple average.

### Adding an indicator

Add an entry to `defs` in `markets-indicators.js`. `pane` is `'price'` or `'own'`; `params` lists the settings (the settings dialog is built from it); `compute(ctx, params)` returns the numbers; `plots(params, out)` returns a list of things to draw, from the kinds listed at the top of `markets-chart.js` (`line`, `band`, `histogram`, `level`, `background`, `zone`, `guides`, `tag`, `volume`); `values(params, out, i)` returns the legend numbers at bar `i`. Put the arithmetic in `markets-math.js` and pin it in `markets_math_test.php`.

## Drawings

The toolbar down the left of the chart holds the drawing tools in groups. A group's button shows the tool last picked from it and a click arms that tool; the narrow arrow on its right opens the group's menu, by section, with each tool's keyboard shortcut and a star that puts the tool on the favourites bar floating over the bottom of the chart.

| Group | Section | Tools (stored kind, anchors) |
|---|---|---|
| Cursor | | Cross, Dot, Arrow, Eraser (a click removes the drawing under it) |
| Lines | Lines | Trendline, Ray, Extended line (`line`, 2; told apart by `style.extend_left` / `extend_right`), Info line (`info`, 2), Trend angle (`angle`, 2), Horizontal line (`hline`, 1 price), Horizontal ray (`hray`, 1), Vertical line (`vline`, 1), Crossline (`cross`, 1) |
| | Channels | Parallel channel (`channel`, 3), Regression trend (`regression`, 2), Flat top/bottom (`flat`, 3), Disjoint channel (`disjoint`, 3) |
| | Pitchforks | Pitchfork (`pitchfork`), Schiff (`schiff`), Modified Schiff (`mschiff`), Inside (`ipitchfork`), 3 each |
| Fibonacci and Gann | Fibonacci | Fib retracement (`fib`, 2), Trend-based fib extension (`fibext`, 3), Fib channel (`fibchannel`, 3), Fib time zone (`fibtime`, 2), Fib speed resistance fan (`fibfan`, 2), Trend-based fib time (`fibtrendtime`, 3), Fib circles (`fibcircles`, 2), Fib spiral (`fibspiral`, 2), Fib speed resistance arcs (`fibarcs`, 2), Fib wedge (`fibwedge`, 3), Pitchfan (`pitchfan`, 3) |
| | Gann | Gann box (`gannbox`, 2), Gann square fixed (`gannfixed`, 2), Gann square (`gannsquare`, 2), Gann fan (`gannfan`, 2) |
| Patterns | Chart patterns | XABCD pattern (`xabcd`, 5), Cypher pattern (`cypher`, 5), Head and shoulders (`headshoulders`, 7), ABCD pattern (`abcd`, 4), Triangle pattern (`trianglepattern`, 4), Three drives pattern (`threedrives`, 7) |
| | Elliott waves | Impulse (`elliottimpulse`, 6), Correction (`elliottcorrect`, 4), Triangle (`elliotttriangle`, 6), Double combo (`elliottdouble`, 4), Triple combo (`elliotttriple`, 6) |
| | Cycles | Cyclic lines (`cycliclines`, 2), Time cycles (`timecycles`, 2), Sine line (`sineline`, 2) |
| Forecasting | Forecasting | Long position (`long`) and Short position (`short`), one click and 3 anchors each; Position forecast (`forecast`, 2), Bars pattern (`barspattern`, 2 clicks, 3 anchors), Ghost feed (`ghostfeed`, any number), Sector (`sector`, 3) |
| | Volume-based | Anchored VWAP (`avwap`, 1), Fixed range volume profile (`fixedvp`, 2), Anchored volume profile (`anchoredvp`, 1) |
| | Measurers | Price range (`pricerange`, 2), Date range (`daterange`, 2), Date and price range (`datepricerange`, 2) |
| Brushes | Brushes | Brush (`brush`), Highlighter (`highlighter`), any number of points each |
| | Arrows | Arrow marker (`arrowmarker`, 2), Arrow (`arrowline`, 2), Arrow mark up (`arrowmarkup`, 1), Arrow mark down (`arrowmarkdown`, 1) |
| | Shapes | Rectangle (`rectangle`, 2), Rotated rectangle (`rotatedrect`, 3), Path (`path`, any number), Circle (`circle`, 2), Ellipse (`ellipse`, 3), Polyline (`polyline`, any number), Triangle (`triangle`, 3), Arc (`arc`, 3), Curve (`curve`, 2 clicks, 3 anchors), Double curve (`doublecurve`, 2 clicks, 4 anchors) |

A drawing of "any number" of points holds from 2 to 2,000 (`MarketDrawing::MAX_POINTS`; `MarketDrawing::KINDS` lists it as 0).

Below the groups: the magnet (weak pulls an anchor to a bar's open, high, low or close when it is within 30 pixels; strong always does), stay in drawing mode (the tool stays armed after a drawing is finished), lock all drawings, hide all drawings, and remove all drawings (one step, which Ctrl+Z undoes). The member's choices live in `layout.tools`.

Shortcuts, with Alt (Option on a Mac): T trendline and F Fib retracement arm the tool; H horizontal line, J horizontal ray, V vertical line and C crossline drop one where the mouse is. Alt+Shift+R arms the rectangle.

A drawing is placed click by click, or by pressing and dragging out its first two anchors. The brushes draw while the mouse is held down and dragged. The path, polyline and ghost feed take a point a click until a double click or Enter; a click on a polyline's first point closes it. An anchor is a time and a price (the horizontal line's is a price alone); it sits on the bar that contains its time (a brush point also records where it sits within the bar, `f`, so a stroke stays smooth), and everything between and beyond anchors is worked out by bar count, so drawings keep their shape across nights and weekends. Click a drawing to select it: its handles show, its anchors are marked on both axes, and a bar offers colour, width, dash, **Settings…** and Delete. The settings dialog holds what the tool lists: extension, text, background, middle line, deviations, reverse, labels, prices, grid, fans, arcs and the level table (each level a ratio, on or off, and a colour). Delete or Backspace removes the selected drawing, Ctrl+Z and Ctrl+Y undo and redo, Esc drops the tool. Every change saves when the mouse is released.

How the tools measure:

- **Fib retracement**: level 0 on the second click, 1 on the first; Reverse swaps them. **Trend-based extension**: the first move, times each level, out from the third click. **Fib channel**: parallels to the first two clicks at ratios of the third click's distance.
- **Fib time zone**: vertical lines at Fibonacci multiples (0, 1, 2, 3, 5, 8, …) of the bars between the two clicks. **Trend-based fib time**: ratios of the first span, counted from the third click.
- **Speed resistance fan**: rays from the first click through each price ratio on the far side of the box and each time ratio along its far edge. **Circles**: the two clicks span the level-1 circle's diameter. **Arcs**: round the first click, the level-1 arc through the second, opening the way the move went. **Spiral**: a golden spiral round the first click through the second. **Wedge**: arcs at each ratio of the first two clicks' distance, between the rays to the second and third. **Pitchfan**: rays from the first click through the middle of the other two and each ratio out towards them.
- **Pitchforks**: the median line runs from the origin through the middle of the second and third clicks, and the tines start at those clicks (and each level's ratio of the way out) parallel to it. The origin is the first click (Pitchfork), the first click's time halfway up to the second click's price (Schiff), or halfway between the first two clicks in time and price (Modified Schiff and Inside).
- **Regression trend**: a least-squares line through the closes between the two clicks, with lines the set number of standard deviations above and below, and Pearson's R.
- **Disjoint channel**: the second line starts at the third click and mirrors the first. **Flat top/bottom**: a level at the third click's price under the trendline's span.
- **Gann box**: price and time divided at its levels. **Gann fan**: the 1x1 line through the second click, the others steeper or shallower by their ratio. **Gann square**: a grid at levels 0 to 5, fans from the first corner and arcs; the fixed square keeps the price per bar it was drawn with, so dragging changes only its size.

- **Harmonic patterns**: each point is named above a high and below a low; dashed lines carry the ratios of price moves. XABCD: AB of XA, BC of AB, CD of BC, AD of XA. Cypher: AB of XA, XC of XA, CD of XC. ABCD: BC of AB, CD of BC. Three drives: a lead-in move, then drive 1, pullback A, drive 2, pullback C and drive 3; each pullback is measured against the drive before it and each drive against the pullback before it.
- **Head and shoulders**: seven points; the neckline runs through the two troughs either side of the head, from the first point to the last. **Triangle pattern**: the sides through A-C and B-D run to where they meet, when that is ahead of D and within three widths of the pattern, else to D.
- **Elliott waves**: the first point is the start and has no label; the rest are numbered or lettered in the degree chosen in Settings: Cycle (IV, B), Primary (④, Ⓑ), Intermediate (4), (B), the default, Minor (4, B), Minute ((iv), (b)), Minuette (iv, b).
- **Cycles**: cyclic lines repeat the clicked interval from the first click to the right edge. Time cycles stand half-ellipses on the first click's price, one interval wide and as tall as the second click, repeated both ways. The sine line crests at the first click and troughs at the second, carried across the chart.
- **Long and short position**: one click is the entry; the target and stop start 15% of the visible prices away and the box about 160 pixels wide. Handles move the entry, the target, the stop and the right edge. The labels show each level's distance and amount, the quantity (account size times risk percent, over the distance to the stop) and the risk/reward ratio. Over the bars inside the box, the first to reach the target or the stop closes the trade (a bar reaching both counts as stopped) and the closed P&L shows; until then it shows the open P&L at the last close.
- **Position forecast**: an arrow from the first click to the second, with the change, bars and time. It reads Success once the price reaches the target, or Failure when the target's time passes first.
- **Bars pattern**: the bars between the two clicks copied to a third anchor, first placed just after them; drag it anywhere. Mirrored runs the copy backwards, Flipped turns it upside down.
- **Ghost feed**: made-up candles along the clicked path, one a bar, each opening at the one before's close and closing on the path, with wicks a third of the body (or a tenth of the move per bar) past it; green rising, red falling.
- **Sector**: round the first click, out to the second, ending at the third's angle.
- **Anchored VWAP**: the volume-weighted typical price from the clicked bar to the newest. **Volume profiles**: the volume between two clicks (fixed) or from the clicked bar to the newest (anchored), in rows from the lowest low to the highest high, each bar's volume spread evenly over the rows it touched and split into up and down volume; the busiest row is the point of control and the value area grows from it until it holds the set share (70% unless changed).
- **Measurers**: price range, date range (bars, time and volume), or both, blue going up or forward and red going down or back.
- **Measure** (the ruler button, or Shift and a click anywhere on the chart): the date and price range box, never saved. The first click starts it and it follows the mouse; the second holds it; the next click, Escape or the cursor button puts it away. Pressing, dragging and letting go measures in one stroke.
- **Brush**: a smoothed freehand stroke; Background fills its outline. **Highlighter**: a wide see-through yellow stroke, 10 to 40 pixels. Their handles move the two ends.
- **Arrows**: the arrow marker is a solid block arrow from the first click to the second; the arrow a line with a head on the second click; the arrow marks a fixed-size arrow pointing at the click, up (green) from below or down (red) from above. Each can carry text.
- **Rectangle**: the two clicks are opposite corners; its corner handles move a corner and its side handles one side; it can be extended left or right. **Rotated rectangle**: the first two clicks are one side and the far side runs parallel through the third. **Circle**: centred on the first click, through the second. **Ellipse**: the first two clicks are the ends of one axis and the third sets how far the other reaches. **Triangle**: through the three clicks. **Arc**: half an ellipse on the line between the first two clicks, bulging toward the third.
- **Path**: lines through the clicks with an arrow head at the last. **Polyline**: lines through the clicks, closed and filled when finished on its first point.
- **Curve**: from the first click to the second, bowed up halfway; its middle handle bends it to pass where it is let go. **Double curve**: two curves meeting halfway, the first bowed up and the second down, each with its own middle handle.

### Adding a tool

Add a `tool()` to `markets-tools.js`: its label, group and section, `clicks` (and `anchors` with an `expand()` when it stores more than are clicked, or `many: 'drag'` or `'click'` for any number of points), a `dragHandle()` when a handle stands for something other than one anchor, `widths` when the width choices are not 1 to 4 pixels, defaults (levels as `{ v, on, c }`), the `settings` its dialog shows (names, `{ num, label, min, max, step }` for a number, or `{ pick, label, options }` for a choice), an icon, and `build(P, s, g)`, which returns the shapes to draw (the list is at the top of the file). Add its kind and anchor count to `MarketDrawing::KINDS`; `markets_tools_test` fails until the two lists match. A new style key also needs a place in `Markets::cleanStyle()`.

## Price sources

A source implements `MarketDataSource`: `bars()`, `quotes()` and `minuteReachDays()` (null for a source whose bars are not worth keeping). `Markets::sourceFor($user_id)` picks the one a member's requests use. `SampleMarketSource` is the demo: a symbol's price at any instant is a pure function of the symbol and the time, so the same question always gets the same answer and tests can pin it.

`SchwabMarketSource` is the Charles Schwab driver: `GET /marketdata/v1/pricehistory` for bars and `GET /marketdata/v1/quotes` for quotes, each with the member's access token as a bearer. It is handed a token that is already fresh and only asks and translates. Schwab's times are milliseconds; a daily candle is restamped to 09:30 New York on its trading day; outside the regular session a quote's `last` is the regular session's price and `ext_last` the latest trade. A quote's day change comes from Schwab's regular-session block, because after the close Schwab's `closePrice` is that day's own close; an index has no such block, so after the close its previous close is read from its daily bars and kept in APCu for that day. A future asked for by its root (`/ES`) comes back under its contract (`/ESZ26`) and is matched through `reference.product`. A 401 becomes `reconnect`, a 429 `slow_down`, a 400 or 404 `no_history`, anything else `unavailable`.

### Adding a source

Implement `MarketDataSource` in `includes/sources/`, and have `Markets::sourceFor()` return it for the members it serves (`Markets::CONNECTED_SOURCE` names the class a brokerage connection uses). Bars are oldest first in the shape above; quotes are keyed by symbol and leave out symbols the source does not know. Throw `MarketSourceException` with one of its four reasons and nothing else.

## Connecting a brokerage account

The site's OAuth2 core does the sign-in ([OAuth2 Core](../../../docs/oauth2.md)); the plugin supplies a provider and a consumer.

1. **An admin registers the brokerage app once.** `SchwabOAuthProvider` (in `includes/oauth_providers/`, which the core registry scans for an active plugin) puts Charles Schwab on Admin → System → OAuth Providers, with the registration steps and the callback address. The app key and secret are the settings `joinery_markets_schwab_client_id` and `joinery_markets_schwab_client_secret`, declared in the `oauth` group so that page draws them; the secret is sealed. Register the app for market data only: a token issued through it cannot place a trade.
2. **A member presses Connect.** The button calls the `markets_connect` action, which starts the consent flow with purpose `market_connection` and answers with the brokerage's sign-in address; the page sends the browser there. Until an app is registered there is no button, and the banner says an admin has to register one.
3. **The brokerage sends the member back** to `/oauth_callback`, which hands the token to `MarketConnectionConsumer`. It is stored on the member's row in `mkc_market_connections`, both tokens sealed, and the member lands on the chart.

**Keeping the token fresh.** The access token is short-lived. `MarketConnections::accessToken()` renews it when it has run out and stores the result, under a Postgres advisory lock for the row so two tabs do not both renew. This happens only inside the API actions; opening the page reads the connection's state and saves nothing.

**When the sign-in ends.** The brokerage's refresh token lasts `MarketConnections::REFRESH_DAYS` (7) and is not extended by use. When a renewal is refused (the token request answers 400 or 401), or a price request answers 401, the row becomes `reconnect_needed` and its tokens are dropped. The actions then answer `{ ok: false, reason: 'reconnect' }`; the page keeps the bars it has, stops asking for prices, and shows "Sign in to Charles Schwab again". A renewal that merely fails (a timeout, a 5xx) changes nothing and the next request tries again. The chip counts the days left from when the member connected, as an estimate.

**Disconnect** erases both tokens and sets the row to `disconnected`. The member's chart returns to demo data; their layout, watchlist and lines are untouched.

The three sealed values (the app secret and the two token columns) are declared under `sealed_secrets` in `plugin.json`.

## Settings

| Setting | Default | What it does |
|---|---|---|
| `joinery_markets_active` | on | The page, its menu item and its actions |
| `joinery_markets_poll_seconds` | 3 | Seconds between price requests, 2 to 60 |
| `joinery_markets_schwab_client_id`, `joinery_markets_schwab_client_secret` | empty | The brokerage app's key and secret, entered on the OAuth Providers page |

## Tests

| Suite | Tier | Pins |
|---|---|---|
| `markets_math` | safe (needs node) | Every indicator's numbers against longhand working, the exchange clock against the server's, bar slots, rolling up |
| `markets_sample_source` | safe | The demo source behaves like a feed |
| `markets_tools` | safe (needs node) | Where each drawing tool puts its lines, against the rule it follows; trade outcomes, VWAP and the volume profile against longhand working; pattern ratios, Elliott labels and cycles; the server's kinds match the page's |
| `markets_actions` | test-db | Each action, per-member isolation, the OAuth provider's discovery |
| `markets_schwab_source` | safe | What the Schwab driver asks and how it translates canned answers; each way Schwab can say no |
| `markets_saved_bars` | test-db | Filling within a budget, holidays, a source whose history ends early, reading kept days past the reach, stepping over a gap, the task's per-member behaviour |
| `markets_reach` | safe | The window asked of a source holds the bars wanted of it, on every day of 28 years of the exchange's own calendar |
| `markets_paging` | test-db | Paging back through a quiet symbol reaches its first bar and stops there |
| `markets_connection` | test-db | A sign-in's life: granted, kept fresh, refused, ended, disconnected; the page view saves nothing |
