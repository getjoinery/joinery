/*
 * /profile/calendar: the list of calendars, import and download, the entry form
 * dialog, occurrence scope, and a protection change carried on
 * (views/profile/calendar.php).
 *
 * #calendar-page-config: { tz, back_url, occurrence_date, level_remaining,
 * new_entry_date, viewer, list, colors }; list is what calendar_list answers.
 *
 * @version 1.3 - both forms have an end date, which moves along with the start date; an all-day entry is read in its own zone
 * @version 1.2 - the list of calendars, and the calendar an entry is on
 * @version 1.1 - "More options" takes what was typed along to the full form; the view popover says when an entry is cancelled or tentative
 * @version 1.0
 */
(function(){
    var CAL = (window.joineryPageData && joineryPageData('calendar-page-config')) || {};
    var USER_TZ = CAL.tz;

    // Something on the page failed; err, when given, may add "Report a problem".
    var pageErr = document.getElementById('cal-page-error');
    function showPageError(message, err){
        pageErr.textContent = message;
        var link = err ? joineryApi.reportLink(err) : null;
        if (link) { pageErr.appendChild(document.createTextNode(' ')); pageErr.appendChild(link); }
        pageErr.hidden = false;
    }

    // =========================================================================
    // The list of calendars. drawList() is the one way it gets onto the page:
    // from the page's data at first, then from what each change answers.
    //
    // Changes go out one at a time, each after the reply to the one before, and
    // the list is drawn when the last has answered. The server takes one
    // person's requests side by side: two boxes cleared quickly could otherwise
    // lose one, or the older reply tick a box again.
    // =========================================================================
    var list = CAL.list || { calendars: [], sources: [] };
    var listEl = document.getElementById('cal-list');
    var rowsEl = document.getElementById('cal-list-rows');
    var lastChange = Promise.resolve();
    var changesOut = 0;

    function changeList(action, body){
        changesOut++;
        var sent = lastChange.then(function(){ return joineryApi.post(action, body); });
        var settled = function(d){
            if (d && d.calendars) { list = d; }
            if (--changesOut > 0) { return; }
            drawList();
            window.dispatchEvent(new CustomEvent('calendarentrychanged'));
        };
        lastChange = sent.then(settled, function(){ settled(null); });
        return sent;
    }
    // An entry came, went or moved: the numbers, and a box a save ticked again.
    function refreshList(){
        changeList('calendar_list', {}).catch(function(){ /* the list stays as it was */ });
    }
    function changeFromRow(action, body){
        pageErr.hidden = true;
        changeList(action, body).catch(function(err){ showPageError((err && err.message) || 'That could not be saved. Please try again.', err); });
    }

    function node(tag, className, text){
        var n = document.createElement(tag);
        if (className) { n.className = className; }
        if (text) { n.textContent = text; }
        return n;
    }
    function listRow(name, hex, hidden, onChange){
        var row = node('li', 'cal-list-row');
        var label = node('label', 'cal-list-name');
        var box = document.createElement('input');
        box.type = 'checkbox';
        box.checked = !hidden;
        box.style.setProperty('--cal-color', hex);
        box.addEventListener('change', function(){ onChange(!box.checked); });
        label.appendChild(box);
        label.appendChild(node('span', '', name));
        row.appendChild(label);
        return row;
    }
    function calendarRow(c){
        var row = listRow(c.name, c.hex, c.hidden, function(hidden){ changeFromRow('calendar_save', { calendar_id: c.id, hidden: hidden }); });
        if (c.is_default) { row.appendChild(node('span', 'cal-list-default', 'Default')); }
        var menu = node('details', 'jy-actions-dropdown cal-list-menu');
        var button = node('summary', '', '\u22ef');
        button.setAttribute('aria-label', 'Actions for ' + c.name);
        menu.appendChild(button);
        var items = node('div', 'jy-actions-menu');
        var item = function(text, act, className){
            var b = node('button', className, text);
            b.type = 'button';
            b.addEventListener('click', act);
            items.appendChild(b);
        };
        item('Edit', function(){ editCalendar(c); });
        if (!c.is_default) { item('Make default', function(){ changeFromRow('calendar_save', { calendar_id: c.id, is_default: true }); }); }
        item('Download (.ics)', function(){ downloadCalendar(c.id); });
        if (!c.is_default) { item('Delete\u2026', function(){ deleteCalendar(c); }, 'jy-action-danger'); }
        menu.appendChild(items);
        row.appendChild(menu);
        return row;
    }
    function drawList(){
        if (!rowsEl) { return; }
        rowsEl.textContent = '';
        list.calendars.forEach(function(c){ rowsEl.appendChild(calendarRow(c)); });
        list.sources.forEach(function(s){
            rowsEl.appendChild(listRow(s.name, s.hex, s.hidden, function(hidden){ changeFromRow('calendar_source_save', { source: s.key, hidden: hidden }); }));
        });
        fillCalendars(importContent && importContent.querySelector('#import_into'));
    }

    // The member's calendars as the choices of a select. What is not one of them
    // ("Choose a calendar", "New calendar") stays where it is, and so does a
    // choice that is still there.
    function fillCalendars(select, without){
        if (!select) { return; }
        var chosen = select.value;
        var others = [];
        Array.prototype.slice.call(select.querySelectorAll('option')).forEach(function(o){
            if (/^\d+$/.test(o.value)) { o.parentNode.removeChild(o); } else { others.push(o); }
        });
        var last = others.filter(function(o){ return o.value !== ''; })[0] || null;
        list.calendars.forEach(function(c){
            if (c.id === without) { return; }
            var o = node('option', '', c.name);
            o.value = String(c.id);
            select.insertBefore(o, last);
        });
        if (Array.prototype.slice.call(select.querySelectorAll('option')).some(function(o){ return o.value === chosen; })) { select.value = chosen; }
    }
    function defaultCalendar(){ return list.calendars.filter(function(c){ return c.is_default; })[0] || null; }
    function calendarById(id){ return list.calendars.filter(function(c){ return String(c.id) === String(id); })[0] || null; }

    // A question about the list, asked in the kit's dialog over a form drawn by
    // the page. It stays open, and says why, when the answer is refused.
    function askAboutList(content, label, style, body){
        var error = content.querySelector('.cal-error');
        var form = content.querySelector('form');
        error.hidden = true;
        content.hidden = false;
        var busy = false;
        var opened;
        var go = function(){
            if (busy) { return false; }
            busy = true;
            error.hidden = true;
            var sent = body();
            changeList(sent[0], sent[1]).then(function(){ busy = false; opened.dialog.close(); }, function(err){
                busy = false;
                error.textContent = (err && err.message) || 'That could not be saved. Please try again.';
                error.hidden = false;
            });
            return false;
        };
        form.onsubmit = function(ev){ ev.preventDefault(); go(); };
        opened = JoineryModal.open(content, { buttons: [{ label: 'Cancel', style: 'secondary' }, { label: label, style: style, onClick: go }] });
    }

    // The three forms the page draws for the kit's dialog. That dialog throws out
    // what it held when anything else opens in it, so from then on a form is in
    // the document only while it is open: look inside these, never by id.
    var editContent = document.getElementById('cal-edit-content');
    var deleteContent = document.getElementById('cal-delete-content');
    var importContent = document.getElementById('cal-import-content');
    if (editContent) {
        editContent.querySelectorAll('[name="cal_color"]').forEach(function(radio){
            radio.style.setProperty('--cal-color', CAL.colors[radio.value]);
            radio.title = radio.value.charAt(0).toUpperCase() + radio.value.slice(1);
        });
    }
    // c: the calendar to edit; none for a new one.
    function editCalendar(c){
        var name = editContent.querySelector('[name="cal_name"]');
        var radios = Array.prototype.slice.call(editContent.querySelectorAll('[name="cal_color"]'));
        var taken = list.calendars.map(function(o){ return o.color; });
        var color = c ? c.color : (radios.filter(function(r){ return taken.indexOf(r.value) < 0; })[0] || radios[0]).value;
        editContent.querySelector('#cal-edit-title').textContent = c ? 'Edit calendar' : 'New calendar';
        name.value = c ? c.name : '';
        radios.forEach(function(r){ r.checked = r.value === color; });
        askAboutList(editContent, c ? 'Save' : 'Create', 'primary', function(){
            var body = { name: name.value, color: (radios.filter(function(r){ return r.checked; })[0] || { value: color }).value };
            if (c) { body.calendar_id = c.id; }
            return ['calendar_save', body];
        });
        name.focus();
    }
    function deleteCalendar(c){
        var standard = defaultCalendar();
        if (!c.entries) {
            JoineryModal.confirm('Delete the calendar ' + c.name + '? It has no entries.', function(){
                // An entry added elsewhere since the page was drawn is kept: the
                // member was not asked about it.
                changeFromRow('calendar_delete', { calendar_id: c.id, entries: 'move', move_to: standard.id });
            }, { confirmLabel: 'Delete' });
            return;
        }
        var to = deleteContent.querySelector('[name="del_move_to"]');
        deleteContent.querySelector('#cal-delete-title').textContent = 'Delete ' + c.name + '? It has ' + c.entries + (c.entries === 1 ? ' entry.' : ' entries.');
        fillCalendars(to, c.id);
        if (standard) { to.value = String(standard.id); }
        var choices = Array.prototype.slice.call(deleteContent.querySelectorAll('[name="del_entries"]'));
        choices.forEach(function(r){ r.checked = r.value === 'move'; });
        askAboutList(deleteContent, 'Delete calendar', 'danger', function(){
            var what = choices.filter(function(r){ return r.checked; })[0].value;
            return ['calendar_delete', what === 'move' ? { calendar_id: c.id, entries: 'move', move_to: to.value } : { calendar_id: c.id, entries: 'delete' }];
        });
        // The form's show/hide rule listens for this, and looks its field up by id.
        choices.filter(function(r){ return r.checked; })[0].dispatchEvent(new Event('change'));
    }

    if (listEl) {
        document.getElementById('cal-list-new').addEventListener('click', function(){ editCalendar(null); });
        // Beside the grid it is always open; above it, on a narrow screen, it
        // starts closed and opens with a tap.
        var wide = window.matchMedia ? window.matchMedia('(min-width: 900px)') : { matches: true };
        var fitList = function(){ listEl.open = wide.matches; };
        listEl.querySelector('summary').addEventListener('click', function(ev){ if (wide.matches) { ev.preventDefault(); } });
        if (wide.addEventListener) { wide.addEventListener('change', fitList); }
        fitList();
        drawList();
    }

    // =========================================================================
    // Import (.ics) — one form, two triggers: the Actions menu and the
    // first-run prompt. Delegated, so both work without per-trigger wiring.
    // JoineryModal.open() moves the node into the dialog; the reference here
    // keeps it valid across opens.
    // =========================================================================
    document.addEventListener('click', function(ev){
        var trigger = ev.target.closest ? ev.target.closest('[data-cal-import]') : null;
        if (!trigger || !importContent) { return; }
        ev.preventDefault();
        importContent.hidden = false;
        JoineryModal.open(importContent, {
            buttons: [{ label: 'Cancel', style: 'secondary' }]
        });
    });

    // =========================================================================
    // Download (.ics) — the member's own entries as one file, or one calendar
    // alone. A Private calendar read with the window closed answers locked: run
    // the unlock, then ask again.
    // =========================================================================
    var exportBtn = document.querySelector('[data-cal-export]');
    function downloadCalendar(id){
        if (exportBtn) { exportBtn.disabled = true; }
        pageErr.hidden = true;
        joineryApi.post('calendar_export', id ? { calendar_id: id } : {}).then(function(d){
            if (exportBtn) { exportBtn.disabled = false; }
            var url = URL.createObjectURL(new Blob([d.content], { type: d.content_type }));
            var a = document.createElement('a');
            a.href = url;
            a.download = d.filename;
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(function(){ URL.revokeObjectURL(url); }, 1000);
        }).catch(function(err){
            if (exportBtn) { exportBtn.disabled = false; }
            var message = (err && err.message) || 'Your calendar could not be downloaded.';
            if (err && err.data && err.data.locked && window.JoineryVaultLock) {
                JoineryVaultLock.unlock().then(function(ok){
                    if (ok) { downloadCalendar(id); } else { showPageError(message, null); }
                });
                return;
            }
            showPageError(message, err);
        });
    }
    if (exportBtn) {
        exportBtn.addEventListener('click', function(){
            var menu = exportBtn.closest('details');
            if (menu) { menu.open = false; }
            downloadCalendar();
        });
    }

    // =========================================================================
    // Scope choice — "this occurrence / this and future / all". One builder
    // serves the save dialog, the edit dialog's Delete… and the popover's
    // trash on a recurring occurrence. Returns the content node for
    // JoineryModal.open; read the choice with scopeChosen(node).
    // =========================================================================
    function scopeChoice(heading, date, withThis){
        var wrap = document.createElement('div');
        var h = document.createElement('h3'); h.className = 'cal-scope-heading'; h.textContent = heading; wrap.appendChild(h);
        var opts = document.createElement('div'); opts.className = 'cal-scope-options'; wrap.appendChild(opts);
        var choices = [];
        if (withThis) {
            choices.push(['this',   'This occurrence only',          'Just ' + date + '; other occurrences stay the same.']);
            choices.push(['future', 'This and future occurrences',   'From ' + date + ' onward.']);
        }
        choices.push(['all', 'All occurrences', 'Every occurrence in this series.']);
        choices.forEach(function(c, i){
            var label = document.createElement('label');
            var input = document.createElement('input'); input.type = 'radio'; input.name = 'scope_choice'; input.value = c[0]; input.checked = (i === 0);
            var span = document.createElement('span'); span.textContent = c[1];
            var small = document.createElement('small'); small.textContent = c[2]; span.appendChild(small);
            label.appendChild(input); label.appendChild(span); opts.appendChild(label);
        });
        return wrap;
    }
    function scopeChosen(node){
        var chosen = node.querySelector('input[name="scope_choice"]:checked');
        return chosen ? chosen.value : '';
    }

    // =========================================================================
    // Edit dialog — the full form, opened on load whenever the page carries it.
    // Closing it (Cancel, Esc) returns to the grid on the entry's month.
    // =========================================================================
    var formDialog = document.getElementById('cal-form-dialog');
    var fullForm   = document.getElementById('form1');
    var backUrl    = CAL.back_url || '/profile/calendar';

    if (formDialog) {
        formDialog.addEventListener('close', function(){ window.location.href = backUrl; });
        var cancelBtn = document.getElementById('cal-form-cancel');
        if (cancelBtn) { cancelBtn.addEventListener('click', function(){ formDialog.close(); }); }
        // A locked entry's dialog offers the unlock in place of the form; once
        // the window is open the page reloads with the form filled in.
        var formUnlock = document.getElementById('cal-form-unlock');
        if (formUnlock) {
            formUnlock.addEventListener('click', function(){
                if (!window.JoineryVaultLock) { window.location.href = '/profile/security'; return; }
                formUnlock.disabled = true;
                JoineryVaultLock.unlock().then(function(ok){
                    if (ok) { window.location.reload(); } else { formUnlock.disabled = false; }
                });
            });
        }
        // A click on the backdrop is Cancel. The backdrop reports the dialog
        // itself as the target, so the test is "outside the dialog's box" —
        // a click in its padding stays put. A question stacked on top (the
        // kit dialog) owns its own backdrop, so this never fires under it.
        formDialog.addEventListener('click', function(ev){
            if (ev.target !== formDialog) { return; }
            var r = formDialog.getBoundingClientRect();
            var inside = ev.clientX >= r.left && ev.clientX <= r.right && ev.clientY >= r.top && ev.clientY <= r.bottom;
            if (!inside) { formDialog.close(); }
        });
        formDialog.showModal();
    }

    // =========================================================================
    // Both forms: a new start date moves the end date by as many days, so the
    // length stays. A browser reports a date while its year is still being typed
    // (0002, 0020, 0202); read as ISO text, such a year is itself.
    // =========================================================================
    function shiftDate(iso, ms){
        var d = new Date(Date.parse(iso + 'T00:00:00Z') + ms);
        return isNaN(d) ? '' : d.toISOString().slice(0, 10);
    }
    function pairDates(f){
        var start = f && f.querySelector('[name="entry_date"]');
        var end = f && f.querySelector('[name="entry_end_date"]');
        if (!start || !end) { return; }
        var was = start.value;
        start.addEventListener('focus', function(){ was = start.value || was; });
        start.addEventListener('change', function(){
            if (!start.value) { return; }   // not a whole date yet
            var length = Date.parse(end.value) - Date.parse(was);
            end.value = shiftDate(start.value, length > 0 ? length : 0) || end.value;
            was = start.value;
        });
    }
    pairDates(fullForm);

    // =========================================================================
    // "More options": what was typed in the create popover comes along to the
    // full form through this tab's own storage. A title is private, so it never
    // goes into the address. Read once and gone, whichever calendar page opens
    // next; a new entry started any other way is empty.
    // =========================================================================
    var CARRY_KEY = 'calNewEntry';

    function carryToFullForm(typed){
        typed.viewer = CAL.viewer;
        try { sessionStorage.setItem(CARRY_KEY, JSON.stringify(typed)); } catch (e) { /* no storage: the form opens on the date alone */ }
    }

    // The form's times are half-hour lists; a 9:15 typed in the popover is added.
    function chooseTime(select, time){
        if (!select || !time) { return; }
        var value = time.slice(0, 5) + ':00';
        var options = Array.prototype.slice.call(select.querySelectorAll('option'));
        if (!options.some(function(o){ return o.value === value; })) {
            var hour = parseInt(value, 10);
            var added = document.createElement('option');
            added.value = value;
            added.textContent = ((hour % 12) || 12) + value.slice(2, 5) + (hour < 12 ? ' AM' : ' PM');
            select.insertBefore(added, options.filter(function(o){ return o.value > value; })[0] || null);
        }
        select.value = value;
    }

    (function(){
        var typed = null;
        try {
            typed = JSON.parse(sessionStorage.getItem(CARRY_KEY) || 'null');
            sessionStorage.removeItem(CARRY_KEY);
        } catch (e) { /* no storage, nothing carried */ }
        if (!typed || !fullForm || typed.viewer !== CAL.viewer || typed.date !== CAL.new_entry_date) { return; }
        var field = function(name){ return fullForm.querySelector('[name="' + name + '"]'); };
        field('entry_title').value = typed.title;
        field('entry_location').value = typed.location;
        field('entry_end_date').value = typed.end_date || typed.date;
        // Before the form's show/hide rules start (DOMContentLoaded), which read the box.
        field('entry_all_day').checked = typed.all_day;
        field('entry_blocks').checked = typed.blocks;
        chooseTime(field('entry_start'), typed.start);
        chooseTime(field('entry_end'), typed.end);
        var calendars = field('entry_calendar');
        if (calendars && Array.prototype.slice.call(calendars.querySelectorAll('option')).some(function(o){ return o.value === typed.calendar; })) { calendars.value = typed.calendar; }
    })();

    // Occurrence edit: the first submit is stopped here and the question asked
    // on top; the choice fills the hidden scope field and requestSubmit() runs
    // the real submit (validator included). The submit event fires again on
    // that re-submit, and again on the validator's own re-dispatch, so the
    // guard is the scope field already holding a value.
    var scopeField = document.getElementById('cal-scope-field');
    var occDate    = CAL.occurrence_date || '';

    if (scopeField && fullForm) {
        fullForm.addEventListener('submit', function(ev){
            if (scopeField.value) { return; }
            ev.preventDefault();   // the kit validator stands aside once a listener owns the submit
            var content = scopeChoice('Save changes to…', occDate, true);
            JoineryModal.open(content, {
                buttons: [
                    { label: 'Cancel', style: 'secondary' },
                    { label: 'Save', style: 'primary', onClick: function(){
                        var v = scopeChosen(content);
                        if (!v) { return false; }
                        scopeField.value = v;
                        fullForm.requestSubmit();
                    } }
                ]
            });
        });
    }

    // Delete… on a recurring entry: which occurrences.
    var delScopeField = document.getElementById('del-scope-field');
    var delRecBtn     = document.getElementById('btn-delete-rec');

    if (delRecBtn && delScopeField) {
        delRecBtn.addEventListener('click', function(ev){
            ev.preventDefault();
            var content = scopeChoice('Delete…', occDate, !!occDate);
            JoineryModal.open(content, {
                buttons: [
                    { label: 'Cancel', style: 'secondary' },
                    { label: 'Delete', style: 'danger', onClick: function(){
                        var v = scopeChosen(content);
                        if (!v) { return false; }
                        delScopeField.value = v;
                        var delForm = document.getElementById('delform');
                        if (delForm) { delForm.requestSubmit(); }
                    } }
                ]
            });
        });
    }

    // The full-form all-day toggle and the entire recurrence section are
    // declarative FormWriter inputs driven by visibility_rules — no toggle JS,
    // and "after N occurrences" is converted to an end date server-side
    // (CalendarEntry::nth_occurrence_date). The popover below is a separate
    // surface and keeps its own lightweight all-day handling.
    // =========================================================================
    // Popover — view mode for an existing entry, create mode for an empty day
    // =========================================================================
    var popup    = document.getElementById('cal-popup');
    var titleEl  = document.getElementById('cal-popup-title');
    var errEl    = document.getElementById('cal-popup-error');
    var editBtn  = document.getElementById('cal-popup-edit');
    var deleteBtn= document.getElementById('cal-popup-delete');
    var moreBtn  = document.getElementById('cal-popup-more');
    var closeBtn = document.getElementById('cal-popup-close');
    var form     = document.getElementById('cal-pop-form');
    var viewEl   = document.getElementById('cal-popup-view');
    var timesEl  = document.getElementById('cal-pop-times');
    var allDayEl = form ? form.querySelector('[name="entry_all_day"]') : null;
    var viewed   = null;   // the feed item currently shown in view mode
    var STATUS_WORDS = { cancelled: 'Cancelled', tentative: 'Tentative' };

    if (form) { form.submit = function(){}; pairDates(form); }

    function parseUTCDate(s){ return s ? new Date(String(s).replace(' ','T')+'Z') : null; }

    function utcToUserTz(d){
        var fmt = new Intl.DateTimeFormat('en-CA', {
            timeZone: USER_TZ,
            year:'numeric',month:'2-digit',day:'2-digit',
            hour:'2-digit',minute:'2-digit',second:'2-digit',hour12:false
        });
        var parts = fmt.formatToParts(d), p = {};
        parts.forEach(function(x){ p[x.type] = x.value; });
        var h = p.hour === '24' ? '00' : p.hour;
        return {date:p.year+'-'+p.month+'-'+p.day, time:h+':'+p.minute+':'+p.second};
    }
    function fmtDay(d, tz){ return new Intl.DateTimeFormat([], {timeZone: tz || USER_TZ, weekday:'short', month:'short', day:'numeric'}).format(d); }
    function fmtClock(d, tz){ return new Intl.DateTimeFormat([], {timeZone: tz || USER_TZ, hour:'numeric', minute:'2-digit'}).format(d); }

    // "9:00 AM – 10:00 AM in Los Angeles (PDT)" — only when the entry was
    // written for a zone other than the viewer's, and only for timed entries
    // (an all-day entry has no clock to shift).
    function zoneText(it){
        if (!it.timezone || it.timezone === USER_TZ || it.all_day) { return ''; }
        var s = parseUTCDate(it.start), e = parseUTCDate(it.end);
        if (!s) { return ''; }
        var abbr = '';
        try {
            var parts = new Intl.DateTimeFormat('en-US', {timeZone: it.timezone, timeZoneName: 'short'}).formatToParts(s);
            parts.forEach(function(x){ if (x.type === 'timeZoneName') { abbr = x.value; } });
            var text = fmtClock(s, it.timezone) + (e ? ' \u2013 ' + fmtClock(e, it.timezone) : '');
        } catch (err) { return ''; }   // a zone this browser does not know
        var city = String(it.timezone).split('/').pop().replace(/_/g, ' ');
        return text + ' in ' + city + (abbr ? ' (' + abbr + ')' : '');
    }

    // "Tue, Sep 22 · 9:00 AM – 10:00 AM", "Tue, Sep 22 · All day",
    // "Tue, Sep 22 – Thu, Sep 24 · All day" (all-day end is exclusive). An
    // all-day entry is on its own days wherever the viewer is, so it is read in
    // the zone it was written in.
    function whenText(it){
        var s = parseUTCDate(it.start), e = parseUTCDate(it.end);
        if (!s) { return ''; }
        if (it.all_day) {
            var last = e && e > s ? new Date(e.getTime() - 60000) : s;
            var a, b;
            try { a = fmtDay(s, it.timezone); b = fmtDay(last, it.timezone); }
            catch (err) { a = fmtDay(s); b = fmtDay(last); }   // a zone this browser does not know
            return (a === b ? a : a + ' – ' + b) + ' · All day';
        }
        var sd = fmtDay(s), text = sd + ' · ' + fmtClock(s);
        if (e) { text += ' – ' + (fmtDay(e) === sd ? '' : fmtDay(e) + ' ') + fmtClock(e); }
        return text;
    }

    function positionPopup(rect){
        popup.style.visibility = 'hidden'; popup.style.display = 'block';
        var pw=popup.offsetWidth, ph=popup.offsetHeight, vpW=window.innerWidth, vpH=window.innerHeight;
        var left=rect.left, top=rect.bottom+8;
        if(left+pw>vpW-8) left=vpW-pw-8; if(left<8) left=8;
        if(top+ph>vpH-8) top=Math.max(8,rect.top-ph-8); if(top<8) top=8;
        popup.style.left=left+'px'; popup.style.top=top+'px'; popup.style.visibility='visible';
    }

    function syncAllDay(){
        if(!allDayEl||!timesEl) return;
        timesEl.classList.toggle('is-allday', allDayEl.checked);
    }

    function setField(name,val){
        var el=form?form.querySelector('[name="'+name+'"]'):null;
        if(!el) return;
        if(el.type==='checkbox'){ el.checked=!!val; } else { el.value=val; }
    }
    function getField(name){
        var el=form?form.querySelector('[name="'+name+'"]'):null;
        if(!el) return '';
        if(el.type==='checkbox') return el.checked?'1':'';
        return el.value;
    }
    // err: the rejected call; a recorded server error adds a "Report a problem" link.
    function showError(msg, err){
        errEl.textContent=msg;
        var link=joineryApi.reportLink(err);
        if(link){ errEl.appendChild(document.createTextNode(' ')); errEl.appendChild(link); }
        errEl.style.display='block';
    }
    function clearError(){ errEl.textContent=''; errEl.style.display='none'; }

    function setLine(id, text){
        var el = document.getElementById(id);
        el.textContent = text || '';
        el.hidden = !text;
    }

    // Where an edit happens: the page reloads with the entry in the URL and
    // the full form opens in its dialog.
    function editUrl(it){
        return it.occurrence_date
            ? '/profile/calendar/entry/' + encodeURIComponent(it.entry_id) + '/occurrence/' + encodeURIComponent(it.occurrence_date)
            : '/profile/calendar?edit_entry=' + encodeURIComponent(it.entry_id);
    }

    function openView(it, rect){
        clearError();
        viewed = it;
        titleEl.textContent = it.title || 'Busy';
        setLine('cal-popup-when', whenText(it));
        setLine('cal-popup-status', STATUS_WORDS[it.status]);
        setLine('cal-popup-zone', zoneText(it));
        setLine('cal-popup-repeats', '');
        var on = list.calendars.length > 1 ? calendarById(it.calendar_id) : null;
        setLine('cal-popup-calendar', on ? 'Calendar: ' + on.name : '');
        setLine('cal-popup-location', it.location || '');
        setLine('cal-popup-notes', '');
        var linkEl = document.getElementById('cal-popup-link');
        linkEl.textContent = '';
        if (it.link) {
            var a = document.createElement('a'); a.href = it.link; a.target = '_blank'; a.rel = 'noopener'; a.textContent = it.link;
            linkEl.appendChild(a);
        }
        linkEl.hidden = !it.link;
        var lockedEl = document.getElementById('cal-popup-locked');
        lockedEl.hidden = !it.locked;
        viewEl.hidden = false; form.hidden = true;
        // A locked entry shows its time and the unlock; editing waits for the window.
        editBtn.hidden = !!it.locked; deleteBtn.hidden = !!it.locked;
        positionPopup(rect);
        if (it.locked) { return; }
        // Repeats + notes stay off the feed; fetch them for the one entry shown.
        joineryApi.post('calendar_entry', {entry_id: it.entry_id}).then(function(data){
            var e = data && data.entry;
            if (!e || viewed !== it) { return; }
            setLine('cal-popup-repeats', e.recurrence_description || '');
            setLine('cal-popup-notes', e.notes || '');
            positionPopup(rect);
        }).catch(function(){ /* the feed already told the reader what this is */ });
    }

    function openCreate(opts, rect){
        clearError();
        viewed = null;
        titleEl.textContent = 'New entry';
        setField('action', 'save'); setField('entry_id', '');
        setField('entry_title', ''); setField('entry_date', opts.date||''); setField('entry_end_date', opts.date||'');
        setField('entry_all_day', true);
        setField('entry_start', ''); setField('entry_end', '');
        setField('entry_blocks', false);
        setField('entry_location', '');
        // Which calendar is a question only for a member with more than one.
        var pick = form.querySelector('[name="entry_calendar"]');
        if (pick) {
            fillCalendars(pick);
            var standard = defaultCalendar();
            pick.value = standard ? String(standard.id) : '';
            pick.parentNode.hidden = list.calendars.length < 2;
        }
        syncAllDay();
        viewEl.hidden = true; form.hidden = false;
        editBtn.hidden = true; deleteBtn.hidden = true;
        positionPopup(rect);
        var ti = form.querySelector('[name="entry_title"]');
        if(ti){ ti.focus(); ti.select(); }
    }

    function closePopup(){ popup.style.display='none'; viewed = null; clearError(); }

    if(!popup||!form) return;

    // The unlock, from a locked entry's popover: the platform's one ceremony,
    // then the grid redraws from the feed (the lock-chip event below).
    var popUnlock = document.getElementById('cal-popup-unlock');
    if (popUnlock) {
        popUnlock.addEventListener('click', function(){
            if (!window.JoineryVaultLock) { window.location.href = '/profile/security'; return; }
            popUnlock.disabled = true;
            JoineryVaultLock.unlock().then(function(){ popUnlock.disabled = false; });
        });
    }
    // An unlock or lock made anywhere on the page (the lock chip, the popover)
    // changes what the feed may show: redraw the grid and drop a stale popover.
    ['joinery:vault-unlocked', 'joinery:vault-locked'].forEach(function(name){
        document.addEventListener(name, function(){
            closePopup();
            window.dispatchEvent(new CustomEvent('calendarentrychanged'));
        });
    });

    // A level change that stopped part-way (the tab closed mid-way) carries
    // on here, quietly; the grid redraws once it has.
    var levelRemaining = CAL.level_remaining | 0;
    function convergeLevel(){
        if (levelRemaining <= 0) { return; }
        joineryApi.post('calendar_level_batch', {}).then(function(d){
            levelRemaining = (d && d.remaining) | 0;
            if (levelRemaining > 0 && ((d && d.converted) | 0) > 0) { convergeLevel(); return; }
            window.dispatchEvent(new CustomEvent('calendarentrychanged'));
        }).catch(function(){ /* a closed window or a stuck row: the deferred work carries on */ });
    }
    convergeLevel();

    if(allDayEl) allDayEl.addEventListener('change', syncAllDay);
    closeBtn.addEventListener('click', closePopup);
    document.addEventListener('mousedown', function(ev){
        if(popup.style.display==='block'&&!popup.contains(ev.target)) closePopup();
    });
    document.addEventListener('keydown', function(ev){ if(ev.key==='Escape') closePopup(); });

    form.addEventListener('submit', function(ev){
        ev.preventDefault();
        var parsed = titleInputEl ? parseTimePrefix(titleInputEl.value.trim()) : null;
        if(parsed) applyParsedTime(parsed);
        clearError();
        var saveBtn=form.querySelector('.cal-popup-save');
        if(saveBtn){ saveBtn.disabled=true; saveBtn.textContent='Saving…'; }
        // Map the popover fields onto the calendar_entry_save action's names.
        // all_day is sent only when checked; blocks is always sent, because
        // the action treats a missing flag as true and the box starts unchecked.
        var blocksEl = form.querySelector('[name="entry_blocks"]');
        var body = {
            entry_id:   getField('entry_id'),
            date:       getField('entry_date'),
            end_date:   getField('entry_end_date'),
            title:      getField('entry_title'),
            start_time: getField('entry_start'),
            end_time:   getField('entry_end'),
            blocks:     !!(blocksEl && blocksEl.checked),
            // Location only: link and notes live under "More options", and
            // the save action touches only the fields it is sent.
            location:   getField('entry_location'),
            calendar_id: getField('entry_calendar')
        };
        if (allDayEl && allDayEl.checked) { body.all_day = true; }
        if(parsed){
            body.title = parsed.title;
            body.start_time = pad2(parsed.h)+':'+pad2(parsed.min);
            body.end_time   = pad2(parsed.h+1<24?parsed.h+1:23)+':'+pad2(parsed.h+1<24?parsed.min:59);
            delete body.all_day;
        }
        joineryApi.post('calendar_entry_save', body)
        .then(function(){
            if(saveBtn){saveBtn.disabled=false;saveBtn.textContent='Save';}
            closePopup(); refreshList();
        })
        .catch(function(err){
            if(saveBtn){saveBtn.disabled=false;saveBtn.textContent='Save';}
            showError(err.message||'Save failed. Please try again.', err);
        });
    });

    editBtn.addEventListener('click', function(){
        if (viewed) { window.location.href = editUrl(viewed); }
    });

    deleteBtn.addEventListener('click', function(){
        var it = viewed;
        if(!it || !it.entry_id) return;
        var done = function(){ closePopup(); refreshList(); };
        var fail = function(err){ showError(err.message||'Delete failed.', err); };
        if (it.occurrence_date) {
            var content = scopeChoice('Delete…', it.occurrence_date, true);
            JoineryModal.open(content, {
                buttons: [
                    { label: 'Cancel', style: 'secondary' },
                    { label: 'Delete', style: 'danger', onClick: function(){
                        var v = scopeChosen(content);
                        if (!v) { return false; }
                        joineryApi.post('calendar_entry_delete', {entry_id: it.entry_id, scope: v, occurrence_date: it.occurrence_date}).then(done).catch(fail);
                    } }
                ]
            });
            return;
        }
        JoineryModal.confirm('Delete this entry?', function(){
            joineryApi.post('calendar_entry_delete', {entry_id: it.entry_id}).then(done).catch(fail);
        },{confirmLabel:'Delete'});
    });

    moreBtn.addEventListener('click', function(){
        carryToFullForm({
            date:     getField('entry_date'),
            end_date: getField('entry_end_date'),
            title:    getField('entry_title'),
            all_day:  !!getField('entry_all_day'),
            start:    getField('entry_start'),
            end:      getField('entry_end'),
            location: getField('entry_location'),
            blocks:   !!getField('entry_blocks'),
            calendar: getField('entry_calendar')
        });
        window.location.href = '/profile/calendar?d=' + encodeURIComponent(getField('entry_date'));
    });

    // Day cell click → create popover
    document.addEventListener('calendardayclick', function(ev){
        openCreate({date:ev.detail.date}, ev.detail.targetRect);
    });

    // Native chip click → view popover
    document.addEventListener('calendarchipclick', function(ev){
        openView(ev.detail.item || {}, ev.detail.targetRect);
    });

    function parseTimePrefix(str){
        var m=str.match(/^(\d{1,2})(?::(\d{2}))?\s*(am|pm)\s+(.+)$/i);
        if(m){ var h=parseInt(m[1],10),min=m[2]?parseInt(m[2],10):0,ap=m[3].toLowerCase();
               if(ap==='pm'&&h!==12)h+=12; if(ap==='am'&&h===12)h=0;
               if(h>23||min>59) return null; return{h:h,min:min,title:m[4].trim()}; }
        var m2=str.match(/^([01]?\d|2[0-3]):([0-5]\d)\s+(.+)$/);
        if(m2) return{h:parseInt(m2[1],10),min:parseInt(m2[2],10),title:m2[3].trim()};
        return null;
    }
    function pad2(n){ return String(n).padStart(2,'0'); }
    function applyParsedTime(parsed){
        var eh=parsed.h+1,em=parsed.min; if(eh>=24){eh=23;em=59;}
        setField('entry_title',parsed.title); setField('entry_start',pad2(parsed.h)+':'+pad2(parsed.min));
        setField('entry_end',  pad2(eh)+':'+pad2(em)); setField('entry_all_day',false); syncAllDay();
    }

    var titleInputEl = form ? form.querySelector('[name="entry_title"]') : null;

    // Quick-add as you type: once the title reads "1pm dentist" / "13:00
    // dentist", the time moves into the Start/End fields, All day comes off,
    // and the title keeps just the words. The submit handler parses again, so
    // a pasted title still works.
    if (titleInputEl) {
        titleInputEl.addEventListener('input', function(){
            var parsed = parseTimePrefix(titleInputEl.value.trim());
            if (parsed) { applyParsedTime(parsed); }
        });
    }

})();
