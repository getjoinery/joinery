/*
 * The calendar grid component (views/components/calendar_grid.php): every
 * .joinery-calgrid on the page, each reading its items and settings from its
 * own markup.
 *
 * Which days an item is on is worked out once per drawing (spanOf()). In the
 * month an item over several days is one bar per week, laid over the days' cells
 * in the same CSS grid; the week lists it under each of its days.
 *
 * A grid names its feed (data-feed), and only a feed on this file's list is
 * asked. A plugin that draws a grid from a feed of its own adds the action in
 * its own script: joineryCalendarFeeds['my_plugin/my_feed'] = true;
 *
 * @version 1.4 - a feed is one of a fixed list (joineryCalendarFeeds)
 * @version 1.3 - an item over several days is a bar in the month and under each of its days in the week; an all-day one is read in its own zone
 * @version 1.2 - of two replies from the feed only the one asked for last is drawn
 * @version 1.1 - a cancelled item is struck through and pale, a tentative one has a dashed outline, and both say so in words
 * @version 1.0
 */
(function(){
    if (window.__joineryCalGridInit) { return; }

    // The API actions a grid may ask. The page only says which of them.
    var ACTIONS = window.joineryCalendarFeeds = { calendar_feed: true, availability_preview: true };
    function parseUTC(s){ return s ? new Date(String(s).replace(' ', 'T') + 'Z') : null; }
    // Grid cells are plain calendar dates (built with new Date(y, m, d)); ymd()
    // reads those components back. Instants — item times and "now" — go
    // through the calendar's timezone: tzYmd() and fmtTime().
    function ymd(d){ return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0'); }
    var TZ = '';
    function tzOpts(extra, zone){ var o = extra || {}; if (zone || TZ) { o.timeZone = zone || TZ; } return o; }
    function tzYmd(d, zone){
        try { return new Intl.DateTimeFormat('en-CA', tzOpts({year:'numeric', month:'2-digit', day:'2-digit'}, zone)).format(d); }
        catch (e) { return zone ? tzYmd(d) : ymd(d); }   // a zone this browser does not know
    }
    function fmtTime(d){
        try { return new Intl.DateTimeFormat([], tzOpts({hour: 'numeric', minute: '2-digit'})).format(d); }
        catch (e) { return d.toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'}); }
    }
    function startOfWeek(d){ var x = new Date(d); x.setDate(x.getDate() - x.getDay()); x.setHours(0,0,0,0); return x; }
    var DOW = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
    // An item that is not going to happen, or may not (the feed's `status`).
    var STATUS_WORDS = { cancelled: 'Cancelled', tentative: 'Tentative' };
    var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    function dayName(s){ return MONTHS[+s.slice(5, 7) - 1] + ' ' + (+s.slice(8, 10)); }

    /**
     * An item with its first and last day (Y-m-d): the day it starts and the day
     * of its last moment, so one that ends at midnight is not on the day after.
     * A timed item is read in the calendar's zone, an all-day one in its own:
     * January 12 is January 12 wherever the reader is.
     */
    function spanOf(it){
        var s = parseUTC(it.start), e = parseUTC(it.end);
        if (!s) { return null; }
        var zone = it.all_day ? it.timezone : '';
        var first = tzYmd(s, zone), last = e && e > s ? tzYmd(new Date(e - 1), zone) : first;
        if (last < first) { last = first; }
        // In the month a night shift stays a label on the day it starts: as bars,
        // a week of them would take two lines of every day.
        return { it: it, start: s, end: e, first: first, last: last, isBar: last > first && (it.all_day || e - s >= 86400000) };
    }
    // The time a day of the week view shows for an item that is on it.
    function timeOn(span, day){
        if (span.it.all_day) { return 'All day'; }
        if (day === span.first) { return fmtTime(span.start); }
        return day === span.last ? 'until ' + fmtTime(span.end) : 'All day';
    }

    function CalGrid(root){
        this.root = root;
        this.view = root.dataset.view || 'month';
        this.feed = joineryApi.listed(ACTIONS, root.dataset.feed);
        TZ = root.dataset.timezone || '';
        var init = root.dataset.initial;
        this.cursor = init ? new Date(init + 'T12:00:00') : new Date();
        var raw = root.querySelector('.calgrid-items');
        this.items = raw ? JSON.parse(raw.textContent || '[]') : [];
        this.bind();
        // With a feed, fetch the current range on load; otherwise render static items.
        this.refresh();
    }
    CalGrid.prototype.bind = function(){
        var self = this;
        this.root.querySelectorAll('.calgrid-nav').forEach(function(b){
            b.addEventListener('click', function(){ self.shift(parseInt(b.dataset.dir,10)); });
        });
        this.root.querySelector('.calgrid-today').addEventListener('click', function(){ self.cursor = new Date(tzYmd(new Date()) + 'T12:00:00'); self.refresh(); });
        this.root.querySelectorAll('.calgrid-view').forEach(function(b){
            b.addEventListener('click', function(){ self.view = b.dataset.v; self.refresh(); });
        });
        // Native chip clicks open the popover instead of navigating.
        this.root.addEventListener('click', function(ev){
            var chip = ev.target.closest('.calgrid-chip[data-native]');
            if (!chip) return;
            ev.preventDefault();
            var it; try { it = JSON.parse(chip.dataset.item || '{}'); } catch(e) { it = {}; }
            self.root.dispatchEvent(new CustomEvent('calendarchipclick', {
                detail: { item: it, targetRect: chip.getBoundingClientRect() },
                bubbles: true
            }));
        });
        // Refresh the grid when a popover save/delete completes.
        window.addEventListener('calendarentrychanged', function(){ self.refresh(); });
    };
    CalGrid.prototype.shift = function(dir){
        if (this.view === 'month') { this.cursor.setMonth(this.cursor.getMonth() + dir); }
        else { this.cursor.setDate(this.cursor.getDate() + dir * 7); }
        this.refresh();
    };
    CalGrid.prototype.rangeFor = function(){
        if (this.view === 'month') {
            var first = new Date(this.cursor.getFullYear(), this.cursor.getMonth(), 1);
            var gridStart = startOfWeek(first);
            var gridEnd = new Date(gridStart); gridEnd.setDate(gridEnd.getDate() + 42);
            return [gridStart, gridEnd];
        }
        var ws = startOfWeek(this.cursor);
        var we = new Date(ws); we.setDate(we.getDate() + 7);
        return [ws, we];
    };
    CalGrid.prototype.refresh = function(){
        var self = this;
        if (this.feed) {
            var r = this.rangeFor();
            // The feed is an /api/v1 action: POST the range, items from data.items.
            // The bounds are calendar dates sent as UTC midnights, so pad a day
            // each side: an item near midnight in the calendar's zone can sit up
            // to 14 hours outside the same date in UTC.
            var lo = new Date(r[0]); lo.setDate(lo.getDate() - 1);
            var hi = new Date(r[1]); hi.setDate(hi.getDate() + 1);
            // Replies may come back in another order than they were asked for.
            var asked = this.asked = (this.asked || 0) + 1;
            joineryApi.post(this.feed, { start: ymd(lo) + ' 00:00:00', end: ymd(hi) + ' 00:00:00' })
                .then(function(data){
                    if (asked !== self.asked) { return; }
                    self.items = (data && data.items) ? data.items : [];
                    if (data && data.timezone) { TZ = data.timezone; }
                    self.render();
                })
                .catch(function(){ if (asked === self.asked) { self.render(); } });
        } else {
            this.render();
        }
    };
    /** One item as a label or a bar; `time` is what stands before its title, '' for nothing. */
    CalGrid.prototype.chip = function(span, time){
        var it = span.it, s = span.start, e = span.end;
        var days = span.last > span.first ? dayName(span.first) + ' to ' + dayName(span.last) : '';
        var color = it.color || '#2563eb';
        var isNative = it.source_key && String(it.source_key).indexOf('native:') === 0;
        var el = document.createElement(isNative ? 'button' : (it.url ? 'a' : 'span'));
        el.className = 'calgrid-chip';
        // A locked native entry (a Private calendar, vault window closed): the
        // time is real, the title is the placeholder; the chip says so and
        // the popover offers the unlock.
        if (it.locked) { el.className += ' is-locked'; }
        // Past items render grey with the colour kept on the left handle
        // (all-day items stay current until their last day is over).
        var isPast = it.all_day ? span.last < tzYmd(new Date()) : (e || s) < new Date();
        if (isPast) { el.className += ' is-past'; }
        el.style.setProperty('--chip-color', color);
        var word = STATUS_WORDS[it.status];
        if (word) { el.className += ' is-' + it.status; }
        el.title = [(it.all_day ? '' : fmtTime(s) + ' ') + (it.title || 'Busy'), days, it.location, word].filter(Boolean).join(' \u00b7 ');
        // The strike, the dashes and the width of a bar are for the eye: a screen
        // reader gets the words.
        if (word || days) {
            var said = document.createElement('span');
            said.className = 'jy-sr-only';
            said.textContent = [word, days].filter(Boolean).join(': ') + ': ';
            el.appendChild(said);
        }
        if (time) {
            var tspan = document.createElement('span');
            tspan.className = 'calgrid-chip-time';
            tspan.textContent = time;
            el.appendChild(tspan);
        }
        el.appendChild(document.createTextNode(it.title || 'Busy'));
        if (!isNative && it.url) { el.href = it.url; }
        if (isNative) {
            el.type = 'button';
            el.dataset.native = '1';
            el.dataset.item = JSON.stringify(it);
        }
        return el;
    };
    CalGrid.prototype.render = function(){
        var titleEl = this.root.querySelector('.calgrid-title');
        var body = this.root.querySelector('.calgrid-body');
        body.innerHTML = '';
        this.spans = this.items.map(spanOf).filter(Boolean)
            .sort(function(a, b){ return String(a.it.start).localeCompare(String(b.it.start)); });
        this.root.querySelectorAll('.calgrid-view').forEach(function(b){
            b.classList.toggle('is-active', b.dataset.v === this.view);
        }, this);
        if (this.view === 'month') { this.renderMonth(titleEl, body); }
        else { this.renderWeek(titleEl, body); }
    };
    /**
     * The bars of one week (its seven days, Y-m-d), put into the grid at `row`.
     * Sorted by first day, then the longest first, each takes the highest line
     * free on all its days. Returns how many lines each day has to leave free.
     */
    CalGrid.prototype.drawBars = function(grid, row, week){
        var taken = [];   // taken[line][day]: a bar is there
        var lines = [0, 0, 0, 0, 0, 0, 0];
        this.spans.filter(function(b){ return b.isBar && b.first <= week[6] && b.last >= week[0]; })
            .sort(function(a, b){ return a.first.localeCompare(b.first) || b.last.localeCompare(a.last); })
            .forEach(function(b){
                var from = Math.max(0, week.indexOf(b.first));
                var to = b.last > week[6] ? 6 : week.indexOf(b.last);
                var line = 0;
                while ((taken[line] || []).slice(from, to + 1).some(Boolean)) { line++; }
                taken[line] = taken[line] || [];
                for (var d = from; d <= to; d++) { taken[line][d] = true; lines[d] = Math.max(lines[d], line + 1); }
                var bar = this.chip(b, !b.it.all_day && b.first >= week[0] ? fmtTime(b.start) : '');
                bar.className += ' calgrid-bar' + (b.first < week[0] ? ' is-from-before' : '') + (b.last > week[6] ? ' is-going-on' : '');
                bar.style.gridRow = String(row);
                bar.style.gridColumn = (from + 1) + ' / span ' + (to - from + 1);
                bar.style.setProperty('--line', line);
                grid.appendChild(bar);
            }, this);
        return lines;
    };
    CalGrid.prototype.renderMonth = function(titleEl, body){
        titleEl.textContent = MONTHS[this.cursor.getMonth()] + ' ' + this.cursor.getFullYear();
        var grid = document.createElement('div'); grid.className = 'calgrid-grid';
        // Every cell has its row and column written out: the bars share the grid,
        // and would otherwise push the days along.
        var place = function(el, row, column){ el.style.gridRow = String(row); el.style.gridColumn = String(column); grid.appendChild(el); };
        DOW.forEach(function(d, i){ var h = document.createElement('div'); h.className = 'calgrid-dow'; h.textContent = d; place(h, 1, i + 1); });
        var r = this.rangeFor(); var day = new Date(r[0]); var todayStr = tzYmd(new Date());
        var month = this.cursor.getMonth();
        var lines = [];
        for (var i = 0; i < 42; i++) {
            var row = 2 + Math.floor(i / 7);
            if (i % 7 === 0) {
                // A week's bars stand before its days, for the Tab key and a screen reader.
                var week = DOW.map(function(name, n){ return ymd(new Date(day.getFullYear(), day.getMonth(), day.getDate() + n)); });
                lines = this.drawBars(grid, row, week);
            }
            var cell = document.createElement('div'); cell.className = 'calgrid-cell';
            if (day.getMonth() !== month) { cell.className += ' is-other'; }
            var ds = ymd(day);
            if (ds === todayStr) { cell.className += ' is-today'; }
            var num = document.createElement('span'); num.className = 'calgrid-daynum'; num.textContent = day.getDate(); cell.appendChild(num);
            if (lines[i % 7]) {
                var room = document.createElement('div'); room.className = 'calgrid-bars'; room.style.setProperty('--lines', lines[i % 7]);
                cell.appendChild(room);
            }
            this.spans.forEach(function(s){
                if (!s.isBar && s.first === ds) { cell.appendChild(this.chip(s, s.it.all_day ? '' : fmtTime(s.start))); }
            }, this);
            (function(self, key){
                cell.addEventListener('click', function(ev){
                    if (ev.target.closest('.calgrid-chip')) { return; }
                    self.root.dispatchEvent(new CustomEvent('calendardayclick', {
                        detail: { date: key, targetRect: ev.currentTarget.getBoundingClientRect() },
                        bubbles: true
                    }));
                });
            })(this, ds);
            cell.style.cursor = 'pointer';
            place(cell, row, i % 7 + 1);
            day.setDate(day.getDate() + 1);
        }
        body.appendChild(grid);
    };
    CalGrid.prototype.renderWeek = function(titleEl, body){
        var r = this.rangeFor();
        titleEl.textContent = 'Week of ' + r[0].toLocaleDateString([], {month:'short', day:'numeric', year:'numeric'});
        var todayStr = tzYmd(new Date());
        var day = new Date(r[0]);
        for (var i = 0; i < 7; i++) {
            var ds = ymd(day);
            var rowEl = document.createElement('div'); rowEl.className = 'calgrid-week-day';
            var dlabel = document.createElement('div'); dlabel.className = 'calgrid-week-date';
            dlabel.textContent = DOW[day.getDay()] + ' ' + day.getDate();
            if (ds === todayStr) { dlabel.style.fontWeight = '700'; }
            var evs = document.createElement('div'); evs.className = 'calgrid-week-events';
            var dayEvents = this.spans.filter(function(s){ return s.first <= ds && s.last >= ds; });
            if (!dayEvents.length) { var em = document.createElement('span'); em.className = 'calgrid-empty'; em.textContent = '—'; evs.appendChild(em); }
            dayEvents.forEach(function(s){ evs.appendChild(this.chip(s, timeOn(s, ds))); }, this);
            rowEl.appendChild(dlabel); rowEl.appendChild(evs);
            body.appendChild(rowEl);
            day.setDate(day.getDate() + 1);
        }
    };

    var registry = {};
    window.__joineryCalGridInit = function(id){
        var el = document.getElementById(id);
        if (el && !registry[id]) { registry[id] = new CalGrid(el); }
    };

    function initAll(){ document.querySelectorAll('.joinery-calgrid[id]').forEach(function(el){ window.__joineryCalGridInit(el.id); }); }
    // Once every deferred file has run (base.js sets joineryDomReady): a plugin's feed is on the list by then.
    if (window.joineryDomReady || document.readyState === 'complete') { initAll(); } else { document.addEventListener('DOMContentLoaded', initAll); }
})();
