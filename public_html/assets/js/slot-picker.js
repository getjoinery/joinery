/*
 * The slot picker component (views/components/slot_picker.php): every
 * .joinery-slotpicker on the page.
 *
 * A picker names its source of open times (data-slots, e.g.
 * bookings/booking_slots?slug=intro), and only one on this file's list is
 * asked, with the fields the list gives it. A plugin with open times of its own
 * adds its action in its own script:
 * joinerySlotSources['my_plugin/open_times'] = ['room'];
 *
 * @version 1.3 - the source of the times is one of a fixed list (joinerySlotSources)
 * @version 1.2 - the last evening of a month shows its times: days are the visitor's, so the slots
 *                are asked for a day past the month at both ends; the next month is the next
 *                month on the 31st too
 * @version 1.1 - the visitor's zone goes by its current name
 * @version 1.0
 */
(function(){
    if (window.__joinerySlotPickerInit) { return; }

    // The API actions a picker may ask, each with the fields it sends besides
    // start and end. The page only says which of them.
    var ACTIONS = window.joinerySlotSources = { 'bookings/booking_slots': ['slug'] };
    function parseUTC(s){ return s ? new Date(String(s).replace(' ', 'T') + 'Z') : null; }
    function ymdInTz(d, tz){
        // Y-m-d of instant d as seen in tz.
        var parts = new Intl.DateTimeFormat('en-CA', {timeZone: tz, year:'numeric', month:'2-digit', day:'2-digit'}).format(d);
        return parts; // en-CA gives YYYY-MM-DD
    }
    function timeInTz(d, tz){
        return new Intl.DateTimeFormat([], {timeZone: tz, hour:'numeric', minute:'2-digit'}).format(d);
    }
    var DOW = ['Su','Mo','Tu','We','Th','Fr','Sa'];
    var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    var COMMON_TZ = ['America/New_York','America/Chicago','America/Denver','America/Los_Angeles','UTC','Europe/London','Europe/Paris','Europe/Berlin','Asia/Kolkata','Asia/Singapore','Asia/Tokyo','Australia/Sydney'];

    function SlotPicker(root){
        this.root = root;
        this.source = joineryApi.listed(ACTIONS, root.dataset.slots);
        this.asks = {};           // what the source is asked besides the range
        var given = new URLSearchParams(String(root.dataset.slots || '').split('?')[1] || '');
        (ACTIONS[this.source] || []).forEach(function(f){ if (given.has(f)) { this.asks[f] = given.get(f); } }, this);
        this.field = root.querySelector('.slotpick-value');
        this.tz = joineryBrowserZone() || 'UTC';   // base.js
        // The month shown, as its first day: every month has one.
        var day = root.dataset.initial || ymdInTz(new Date(), this.tz);
        this.cursor = new Date(day.slice(0, 8) + '01T12:00:00Z');
        this.slots = [];          // {start,end} UTC strings for the loaded month
        this.byDay = {};          // 'Y-m-d' (in tz) -> [slot,...]
        this.selectedDay = null;
        this.initTz();
        this.bind();
        this.loadMonth();
    }
    SlotPicker.prototype.initTz = function(){
        var sel = this.root.querySelector('.slotpick-tz');
        var list = COMMON_TZ.slice();
        if (list.indexOf(this.tz) < 0) { list.unshift(this.tz); }
        var self = this;
        list.forEach(function(tz){
            var o = document.createElement('option'); o.value = tz; o.textContent = tz.replace(/_/g,' ');
            if (tz === self.tz) { o.selected = true; }
            sel.appendChild(o);
        });
        sel.addEventListener('change', function(){ self.tz = sel.value; self.regroup(); self.renderMonth(); self.renderTimes(); });
    };
    SlotPicker.prototype.bind = function(){
        var self = this;
        this.root.querySelectorAll('.slotpick-nav').forEach(function(b){
            b.addEventListener('click', function(){ self.cursor.setUTCMonth(self.cursor.getUTCMonth() + parseInt(b.dataset.dir,10)); self.loadMonth(); });
        });
    };
    // The month in UTC and a day either side: its first and last day begin and
    // end at other times where the visitor is.
    SlotPicker.prototype.monthRange = function(){
        var first = new Date(Date.UTC(this.cursor.getUTCFullYear(), this.cursor.getUTCMonth(), 0));
        var next = new Date(Date.UTC(this.cursor.getUTCFullYear(), this.cursor.getUTCMonth() + 1, 2));
        function f(d){ return d.getUTCFullYear() + '-' + String(d.getUTCMonth()+1).padStart(2,'0') + '-' + String(d.getUTCDate()).padStart(2,'0') + ' 00:00:00'; }
        return [f(first), f(next)];
    };
    SlotPicker.prototype.loadMonth = function(){
        var self = this;
        var r = this.monthRange();
        // A source not on the list is not asked: a month with no open times.
        if (!this.source) { this.slots = []; this.regroup(); this.renderMonth(); this.renderTimes(); return; }
        // The source is a sessionless /api/v1 action (POST-only, no CSRF
        // header); the slots come from data.slots.
        joineryApi.post(this.source, Object.assign({}, this.asks, { start: r[0], end: r[1] }))
            .then(function(j){
                self.slots = (j && j.slots) ? j.slots : []; self.regroup(); self.renderMonth(); self.autoSelect();
            })
            .catch(function(){ self.slots = []; self.regroup(); self.renderMonth(); });
    };
    SlotPicker.prototype.regroup = function(){
        this.byDay = {};
        var self = this;
        this.slots.forEach(function(s){
            var d = parseUTC(s.start); if (!d) return;
            var key = ymdInTz(d, self.tz);
            (self.byDay[key] = self.byDay[key] || []).push(s);
        });
    };
    SlotPicker.prototype.autoSelect = function(){
        var month = this.cursor.toISOString().slice(0, 8);
        var keys = Object.keys(this.byDay).filter(function(k){ return k.slice(0, 8) === month; }).sort();
        if (keys.indexOf(this.selectedDay) >= 0) { this.renderTimes(); return; }
        this.selectedDay = keys.length ? keys[0] : null;
        this.renderMonth();
        this.renderTimes();
    };
    SlotPicker.prototype.renderMonth = function(){
        this.root.querySelector('.slotpick-month').textContent = MONTHS[this.cursor.getUTCMonth()] + ' ' + this.cursor.getUTCFullYear();
        var grid = this.root.querySelector('.slotpick-grid');
        grid.innerHTML = '';
        DOW.forEach(function(d){ var h = document.createElement('div'); h.className = 'slotpick-dow'; h.textContent = d; grid.appendChild(h); });
        var year = this.cursor.getUTCFullYear(), month = this.cursor.getUTCMonth();
        var first = new Date(Date.UTC(year, month, 1));
        var startPad = first.getUTCDay();
        var daysInMonth = new Date(Date.UTC(year, month + 1, 0)).getUTCDate();
        for (var i = 0; i < startPad; i++) { grid.appendChild(document.createElement('div')); }
        var self = this;
        for (var day = 1; day <= daysInMonth; day++) {
            var key = year + '-' + String(month+1).padStart(2,'0') + '-' + String(day).padStart(2,'0');
            var btn = document.createElement('button');
            btn.type = 'button'; btn.className = 'slotpick-day'; btn.textContent = day;
            if (this.byDay[key] && this.byDay[key].length) {
                btn.className += ' has-slots';
                if (key === this.selectedDay) { btn.className += ' is-selected'; }
                (function(k){ btn.addEventListener('click', function(){ self.selectedDay = k; self.renderMonth(); self.renderTimes(); }); })(key);
            }
            grid.appendChild(btn);
        }
    };
    SlotPicker.prototype.renderTimes = function(){
        var label = this.root.querySelector('.slotpick-daylabel');
        var list = this.root.querySelector('.slotpick-timelist');
        list.innerHTML = '';
        if (!this.selectedDay || !this.byDay[this.selectedDay]) {
            label.textContent = '';
            var em = document.createElement('div'); em.className = 'slotpick-empty'; em.textContent = 'No open times this month.';
            list.appendChild(em);
            return;
        }
        var d0 = parseUTC(this.byDay[this.selectedDay][0].start);
        label.textContent = new Intl.DateTimeFormat([], {timeZone: this.tz, weekday:'long', month:'long', day:'numeric'}).format(d0);
        var self = this;
        var chosen = this.field.value;
        this.byDay[this.selectedDay].sort(function(a,b){ return a.start.localeCompare(b.start); }).forEach(function(s){
            var d = parseUTC(s.start);
            var btn = document.createElement('button');
            btn.type = 'button'; btn.className = 'slotpick-slot'; btn.textContent = timeInTz(d, self.tz);
            if (s.start === chosen) { btn.className += ' is-chosen'; }
            btn.addEventListener('click', function(){
                self.field.value = s.start;
                list.querySelectorAll('.slotpick-slot').forEach(function(x){ x.classList.remove('is-chosen'); });
                btn.classList.add('is-chosen');
                self.root.dispatchEvent(new CustomEvent('slotchosen', {detail: s, bubbles: true}));
            });
            list.appendChild(btn);
        });
    };

    var registry = {};
    window.__joinerySlotPickerInit = function(id){
        var el = document.getElementById(id);
        if (el && !registry[id]) { registry[id] = new SlotPicker(el); }
    };

    function initAll(){ document.querySelectorAll('.joinery-slotpicker[id]').forEach(function(el){ window.__joinerySlotPickerInit(el.id); }); }
    // Once every deferred file has run (base.js sets joineryDomReady): a plugin's source is on the list by then.
    if (window.joineryDomReady || document.readyState === 'complete') { initAll(); } else { document.addEventListener('DOMContentLoaded', initAll); }
})();
