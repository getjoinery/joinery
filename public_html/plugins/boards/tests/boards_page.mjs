/**
 * assets/js/boards.js under Node: a board open in one browser. What a person
 * typed when a save fails, a mention picked before a redraw, Space on a button,
 * and the add boxes of a board that is archived or restored.
 *
 * The page, the site's answers and its poll are stand-ins.
 *
 * @version 1.0
 */
import fs from 'fs';
import vm from 'vm';
import path from 'path';
import { fileURLToPath } from 'url';
import { miniDom, gate } from '../../../tests/lib/mini_dom.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const src = fs.readFileSync(process.argv[2] || path.join(here, '../assets/js/boards.js'), 'utf8');
const { check, settle, finish } = gate();

const card = (id, title) => ({ id, title, list_id: 1, position: id, labels: [], members: [], checklist: null, is_done: false, is_template: false, archived: false, due: null });
const detail = (id, title, more) => ({ role: 'admin', labels: [], members: [], attachments: [], comments: [], activity: [], tickets: [], watching: false,
	card: Object.assign(card(id, title), { list_name: 'To do', description: 'Old words', description_html: '<p>Old words</p>' }),
	checklists: [{ id: 5, title: 'Steps', items: [] }], ...more });
const board = (archived) => ({ id: 3, name: 'Plans', visibility: 'invite_only', archived, is_template: false, background: 'blue' });

const { window, document, el, Event } = miniDom('https://site.test/profile/boards/board?id=3');
document.body.appendChild(el('div', { id: 'boards-app' }));
document.body.appendChild(el('div', { id: 'boards-live' }));
document.body.appendChild(el('script', { id: 'boards-boot' }, [JSON.stringify({
	page: 'board', user_id: 1, role: 'admin', board: board(false), settings: {}, labels: [{ id: 8, name: 'Bug', color: 'red' }],
	lists: [{ id: 1, name: 'To do', position: 1 }], cards: [card(10, 'One'), card(11, 'Two')],
	people: [{ id: 1, name: 'Me', role: 'admin' }, { id: 2, name: 'Ann Lee', role: 'editor' }],
})]));

/** Each request waits here until the test answers it; ok() and fail() answer the oldest one of an action. */
const asked = [];
window.joineryApi = { post(action, body) { return new Promise((yes, no) => asked.push({ action: action.replace('boards/', ''), body, yes, no })); }, csrf: () => '' };
const take = (action) => asked.splice(asked.findIndex((a) => a.action === action), 1)[0];
const ok = async (action, data) => { const a = take(action); a.yes(data); await settle(); return a.body; };
const fail = async (action) => { const a = take(action); a.no(new Error('No connection.')); await settle(); return a.body; };
let poll = null;
window.joineryPoll = { create(options) { poll = options; return { start() {}, stop() {} }; } };
vm.runInNewContext(src, { window, document, history: window.history, console, setTimeout, clearTimeout, URL, URLSearchParams, Intl, Event, navigator: {} });

const text = (label) => [...document.querySelectorAll('button')].filter((b) => b.textContent.trim() === label);
const button = (label) => text(label).pop();
const box = (label) => document.querySelector('[aria-label="' + label + '"]');
const said = () => { const t = document.querySelector('.jy-boards-toast'); return t ? t.textContent : null; };
const openCard = async (id, title, more) => { document.querySelector('[data-card-id="' + id + '"]').click(); await ok('boards_card', detail(id, title, more)); };
/** Something else on the open card is saved, which draws the card again. */
const redraw = async () => { box('Add an item to Steps').type('Item'); box('Add an item to Steps').press('Enter'); await ok('boards_checklist_save', { checklists: detail(10, 'One').checklists }); };
const pause = (ms) => new Promise((r) => setTimeout(r, ms));

// ---- a save that fails ----
button('Add a card').click();
box('Card title').type('A new card');
box('Card title').press('Enter');
await fail('boards_card_save');
check(box('Card title') && box('Card title').value === 'A new card' && !box('Card title').disabled, 'a card that was not saved keeps its title in the box', box('Card title') && box('Card title').value);
box('Card title').press('Enter');
await ok('boards_card_save', { card: card(12, 'A new card') });
check(box('Card title').value === '' && !!document.querySelector('[data-card-id="12"]'), 'saved, it is on the board and the box is empty for the next');
button('Cancel').click();

document.querySelector('.jy-boards-bar-name').click();
const nameBox = document.querySelector('dialog input');
nameBox.value = 'Spring plans';
button('Save').click();
button('Save').click();
check(asked.length === 1, 'a second press while it is saved sends nothing more', asked.length);
await fail('boards_board_save');
const open = document.querySelector('dialog');
check(!!open && open.contains(nameBox) && nameBox.value === 'Spring plans', 'a name that was not saved is still in its dialog', nameBox.value);
check(!!open && !!open.querySelector('.jy-boards-toast') && said() === 'No connection.', 'which says what went wrong, over the page it covers', said());
button('Save').click();
await ok('boards_board_save', { board: Object.assign(board(false), { name: 'Spring plans' }) });
check(!document.querySelector('dialog') && document.querySelector('.jy-boards-bar-name').textContent === 'Spring plans', 'saved, the dialog closes and the board has its name');

await openCard(10, 'One');
button('Edit').click();
box('Description').type(' and new');
button('Save').click();
await fail('boards_card_save');
await redraw();
check(box('Description') && box('Description').value === 'Old words and new' && !box('Description').disabled, 'a description that was not saved is still in its box, also when the card is drawn again', box('Description') && box('Description').value);
button('Save').click();
let body = await ok('boards_card_save', { card: card(10, 'One'), detail: detail(10, 'One') });
check(body.description === 'Old words and new' && !box('Description'), 'saved, its box closes', body);

// ---- mentions ----
const mention = (label) => { box(label).type('@ann'); box(label).press('Enter'); };
mention('Write a comment');
check(box('Write a comment').value === '@Ann Lee ', 'picking a person writes the name', box('Write a comment').value);
await redraw();
button('Save comment').click();
body = await ok('boards_comment_save', { card: card(10, 'One'), comments: [] });
check(body.body === '@Ann Lee' && JSON.stringify(body.mentions) === '[2]', 'a person picked in a comment is told, though the card was drawn again since', body);
await ok('boards_card', detail(10, 'One'));
box('Write a comment').type('Hello Ann Lee, not @Ann Lee');
button('Save comment').click();
body = await ok('boards_comment_save', { card: card(10, 'One'), comments: [] });
check(JSON.stringify(body.mentions) === '[]', 'and is not carried to the next comment', body);
await ok('boards_card', detail(10, 'One'));
button('Edit').click();
box('Description').type(' ');
mention('Description');
await redraw();
button('Save').click();
body = await ok('boards_card_save', { card: card(10, 'One'), detail: detail(10, 'One') });
check(JSON.stringify(body.mentions) === '[2]', 'the same in the description', body);

// ---- Space on a button ----
button('Watch').focus();
button('Watch').press(' ');
check(asked.length === 1 && asked[0].body.op === 'watch', 'Space on a button presses it', asked.map((a) => a.body.op));
asked.length = 0;
document.body.press(' ');
check(asked.length === 1 && asked[0].body.op === 'add_member', 'and elsewhere it still adds me to the card', asked.map((a) => a.body.op));
asked.length = 0;

// ---- a comment sent as its card is closed ----
box('Write a comment').type('Last words');
button('Save comment').click();
document.querySelector('[aria-label="Close card"]').click();
let thrown = null;
const caught = (e) => { thrown = e; };
process.on('unhandledRejection', caught);
const late = take('boards_comment_save');
await openCard(11, 'Two');
box('Write a comment').type('Another draft');
late.yes({ card: card(10, 'One'), comments: [] });
await settle();
await redraw();
check(thrown === null && box('Write a comment').value === 'Another draft', 'a comment that arrives late leaves the next card\'s draft alone', [String(thrown), box('Write a comment').value]);
button('Save comment').click();
document.querySelector('[aria-label="Close card"]').click();
await ok('boards_comment_save', { card: card(11, 'Two'), comments: [] });
await pause(5);
check(thrown === null, 'and with no card open nothing breaks', String(thrown));

// ---- archived and restored ----
const adds = () => [text('Add a card').length, text('Add a list').length];
const news = (archived) => poll.onData({ role: 'admin', board: board(archived), people_stamp: '', labels: null });
check(adds().join() === '1,1', 'a live board has its add boxes', adds());
news(true);
check(adds().join() === '0,0', 'archived by someone else, it loses them', adds());
news(false);
check(adds().join() === '1,1', 'restored by someone else, it has them again', adds());
news(true);
button('Restore').click();
await ok('boards_board_save', { board: board(false), role: 'admin' });
check(adds().join() === '1,1', 'and with the banner\'s own Restore', adds());
finish();
