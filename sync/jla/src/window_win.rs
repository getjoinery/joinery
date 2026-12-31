//! The Windows app's window, made of Windows' own labels and buttons. Its
//! counterpart on a Mac is `window.rs`. Everything here is for the main thread.
//!
//! Lengths are in pixels of a screen that enlarges nothing (96 to the inch);
//! `Window::px` turns them into this one's.

use jla::face::{Act, Item};
use std::cell::{Cell, RefCell};
use std::ptr::{null, null_mut};
use windows_sys::Win32::Foundation::{HWND, LPARAM, LRESULT, RECT, SIZE, WPARAM};
use windows_sys::Win32::Graphics::Gdi::{
    CreateFontIndirectW, DeleteObject, DrawTextW, GetDC, GetMonitorInfoW, GetSysColor, GetSysColorBrush, GetTextExtentPoint32W, MonitorFromWindow,
    RedrawWindow, ReleaseDC, SelectObject, SetBkColor, SetTextColor, COLOR_GRAYTEXT, COLOR_WINDOW, COLOR_WINDOWTEXT, DT_CALCRECT, DT_NOPREFIX,
    DT_EDITCONTROL, DT_WORDBREAK, HDC, HFONT, MONITORINFO, MONITOR_DEFAULTTONEAREST, RDW_ALLCHILDREN, RDW_ERASE, RDW_INVALIDATE,
};
use windows_sys::Win32::System::LibraryLoader::GetModuleHandleW;
use windows_sys::Win32::System::SystemServices::{SS_EDITCONTROL, SS_ETCHEDHORZ, SS_ICON, SS_NOPREFIX};
use windows_sys::Win32::UI::Controls::{InitCommonControlsEx, SetScrollInfo, ICC_STANDARD_CLASSES, INITCOMMONCONTROLSEX};
use windows_sys::Win32::UI::HiDpi::{AdjustWindowRectExForDpi, GetDpiForWindow, SystemParametersInfoForDpi};
use windows_sys::Win32::UI::Input::KeyboardAndMouse::{EnableWindow, GetFocus, SetFocus};
use windows_sys::Win32::UI::WindowsAndMessaging::*;

const WIDTH: i32 = 600;
const EDGE: i32 = 24;
/// The number of the first button; the next has the next. Windows' own, for
/// Return and Escape, are below.
const BUTTONS: usize = 100;
const PLAIN: usize = 10;
const QUIET: usize = 11;
const WORDS: WINDOW_STYLE = SS_NOPREFIX | SS_EDITCONTROL;

const STYLE: WINDOW_STYLE = WS_OVERLAPPED | WS_CAPTION | WS_SYSMENU | WS_MINIMIZEBOX | WS_VSCROLL | WS_CLIPCHILDREN;

thread_local! {
    // What the window's procedure and the app tell each other.
    static PRESSED: RefCell<Vec<usize>> = const { RefCell::new(Vec::new()) };
    /// How far down it is scrolled, how tall all of it is, how much shows.
    static SCROLL: Cell<(i32, i32, i32)> = const { Cell::new((0, 0, 0)) };
    /// It came to a screen that enlarges by another measure.
    static MOVED: Cell<bool> = const { Cell::new(false) };
    static WINDOW: Cell<HWND> = const { Cell::new(null_mut()) };
}

/// What a question belongs to: the window while it is out, so nothing in it can
/// be clicked meanwhile. None for a question asked from another thread.
pub fn owner() -> HWND {
    let window = WINDOW.get();
    // SAFETY: asks about a window, or about none.
    if !window.is_null() && unsafe { IsWindowVisible(window) } != 0 {
        window
    } else {
        null_mut()
    }
}

/// Do `work`, which waits for a person in another program's box, on a thread of
/// its own. The window goes on being drawn, or Windows would call the app
/// stuck and offer to end it, but takes no clicks. On any other thread there is
/// no window to look after.
pub fn meanwhile<T: Send>(work: impl FnOnce() -> T + Send) -> T {
    let window = WINDOW.get();
    if window.is_null() {
        return work();
    }
    std::thread::scope(|threads| {
        let working = threads.spawn(work);
        // SAFETY: the window is this app's, MSG is plain data, and every call
        // gets a pointer to this one live, writable value.
        unsafe {
            EnableWindow(window, 0);
            while !working.is_finished() {
                MsgWaitForMultipleObjects(0, null(), 0, 50, QS_ALLINPUT);
                let mut message: MSG = std::mem::zeroed();
                while PeekMessageW(&mut message, null_mut(), 0, 0, PM_REMOVE) != 0 {
                    TranslateMessage(&message);
                    DispatchMessageW(&message);
                }
            }
            EnableWindow(window, 1);
            if IsWindowVisible(window) != 0 {
                SetForegroundWindow(window);
            }
        }
        working.join().expect("the work ends in its result")
    })
}

/// Let the copy that runs put its window in front: only the program a person
/// just started may, and may pass that on.
pub fn let_another_come_forward() {
    // SAFETY: no pointers.
    unsafe { AllowSetForegroundWindow(ASFW_ANY) };
}

#[derive(Clone, Copy, PartialEq)]
enum Kind {
    Icon,
    Rule,
    Title,
    Plain,
    Quiet,
    Button { enabled: bool },
}

/// One label or button, where it stands.
#[derive(Clone, PartialEq)]
struct Part {
    kind: Kind,
    text: String,
    at: (i32, i32, i32, i32),
}

struct Fonts {
    dpi: u32,
    plain: HFONT,
    title: HFONT,
}

pub struct Window {
    window: HWND,
    fonts: RefCell<Fonts>,
    acts: RefCell<Vec<Act>>,
    parts: RefCell<Vec<(Part, HWND)>>,
    /// Drawn last, to be drawn again on another screen.
    drawn: RefCell<(String, String, Vec<Item>)>,
    placed: Cell<bool>,
}

fn wide(s: &str) -> Vec<u16> {
    s.encode_utf16().chain(std::iter::once(0)).collect()
}

fn low(v: usize) -> usize {
    v & 0xFFFF
}

fn high(v: usize) -> usize {
    (v >> 16) & 0xFFFF
}

unsafe extern "system" fn procedure(window: HWND, message: u32, w: WPARAM, l: LPARAM) -> LRESULT {
    match message {
        WM_COMMAND if low(w) >= BUTTONS && high(w) == BN_CLICKED as usize => {
            PRESSED.with_borrow_mut(|p| p.push(low(w) - BUTTONS));
            0
        }
        // Escape, and the X: the app goes on.
        WM_COMMAND if low(w) == IDCANCEL as usize => {
            ShowWindow(window, SW_HIDE);
            0
        }
        WM_CLOSE => {
            ShowWindow(window, SW_HIDE);
            0
        }
        WM_CTLCOLORSTATIC | WM_CTLCOLORBTN => {
            let quiet = GetDlgCtrlID(l as HWND) == QUIET as i32;
            SetTextColor(w as HDC, GetSysColor(if quiet { COLOR_GRAYTEXT } else { COLOR_WINDOWTEXT }));
            SetBkColor(w as HDC, GetSysColor(COLOR_WINDOW));
            GetSysColorBrush(COLOR_WINDOW) as LRESULT
        }
        WM_DPICHANGED => {
            // SAFETY: with this message Windows points at the rectangle it proposes.
            let r = &*(l as *const RECT);
            SetWindowPos(window, null_mut(), r.left, r.top, r.right - r.left, r.bottom - r.top, SWP_NOZORDER | SWP_NOACTIVATE);
            MOVED.set(true);
            0
        }
        WM_VSCROLL => {
            let (_, _, page) = SCROLL.get();
            match low(w) as i32 {
                SB_LINEUP => scroll(window, -40),
                SB_LINEDOWN => scroll(window, 40),
                SB_PAGEUP => scroll(window, -page),
                SB_PAGEDOWN => scroll(window, page),
                SB_THUMBTRACK | SB_THUMBPOSITION => scroll(window, high(w) as i32 - SCROLL.get().0),
                _ => {}
            }
            0
        }
        WM_MOUSEWHEEL => {
            scroll(window, -i32::from(high(w) as u16 as i16) * 2 / 3);
            0
        }
        _ => DefWindowProcW(window, message, w, l),
    }
}

/// Move what the window shows by `by`, as far as there is something.
fn scroll(window: HWND, by: i32) {
    let (at, tall, page) = SCROLL.get();
    let to = (at + by).clamp(0, (tall - page).max(0));
    if to == at {
        return;
    }
    SCROLL.set((to, tall, page));
    // SAFETY: the window is this app's, and nothing is written through the nulls.
    unsafe {
        ScrollWindowEx(window, 0, at - to, null(), null(), null_mut(), null_mut(), SW_SCROLLCHILDREN | SW_INVALIDATE | SW_ERASE);
    }
    bar(window);
}

/// Have the scroll bar show where that is. It hides when all of it fits.
fn bar(window: HWND) {
    let (at, tall, page) = SCROLL.get();
    let info = SCROLLINFO { cbSize: size_of::<SCROLLINFO>() as u32, fMask: SIF_RANGE | SIF_PAGE | SIF_POS, nMin: 0, nMax: tall - 1, nPage: page as u32, nPos: at, nTrackPos: 0 };
    // SAFETY: the structure is whole and lives for the call.
    unsafe { SetScrollInfo(window, SB_VERT, &info, 1) };
}

/// Windows' own letters for messages, and the same larger and bold.
fn fonts(dpi: u32) -> Fonts {
    // SAFETY: plain data, its size set as the call asks; the fonts are deleted
    // when others take their place.
    unsafe {
        let mut m: NONCLIENTMETRICSW = std::mem::zeroed();
        m.cbSize = size_of::<NONCLIENTMETRICSW>() as u32;
        SystemParametersInfoForDpi(SPI_GETNONCLIENTMETRICS, m.cbSize, (&raw mut m).cast(), 0, dpi);
        let plain = CreateFontIndirectW(&m.lfMessageFont);
        let mut large = m.lfMessageFont;
        large.lfHeight = large.lfHeight * 5 / 3;
        large.lfWeight = 600;
        Fonts { dpi, plain, title: CreateFontIndirectW(&large) }
    }
}

impl Window {
    pub fn new() -> Option<Window> {
        let class = wide("JoineryLocalAI");
        let title = wide("Joinery Local AI");
        // SAFETY: every string is NUL-terminated and lives for the calls, the
        // structures are whole, and the procedure lives as long as the program.
        unsafe {
            let controls = INITCOMMONCONTROLSEX { dwSize: size_of::<INITCOMMONCONTROLSEX>() as u32, dwICC: ICC_STANDARD_CLASSES };
            InitCommonControlsEx(&controls);
            let program = GetModuleHandleW(null());
            let mut c: WNDCLASSEXW = std::mem::zeroed();
            c.cbSize = size_of::<WNDCLASSEXW>() as u32;
            c.lpfnWndProc = Some(procedure);
            c.hInstance = program;
            // The program's own icon is the first in it.
            c.hIcon = LoadIconW(program, 1 as _);
            c.hCursor = LoadCursorW(null_mut(), IDC_ARROW);
            c.hbrBackground = GetSysColorBrush(COLOR_WINDOW);
            c.lpszClassName = class.as_ptr();
            RegisterClassExW(&c);
            let window = CreateWindowExW(
                WS_EX_CONTROLPARENT,
                class.as_ptr(),
                title.as_ptr(),
                STYLE,
                CW_USEDEFAULT,
                CW_USEDEFAULT,
                WIDTH,
                300,
                null_mut(),
                null_mut(),
                program,
                null(),
            );
            if window.is_null() {
                return None;
            }
            WINDOW.set(window);
            let fonts = RefCell::new(fonts(GetDpiForWindow(window)));
            Some(Window { window, fonts, acts: RefCell::default(), parts: RefCell::default(), drawn: RefCell::default(), placed: Cell::new(false) })
        }
    }

    pub fn open(&self) {
        if !self.placed.replace(true) {
            self.to_the_middle();
        }
        // SAFETY: the window is this app's.
        unsafe {
            ShowWindow(self.window, if IsIconic(self.window) != 0 { SW_RESTORE } else { SW_SHOW });
            // The first time in a program Windows does what whoever started it
            // asked for, which may be to stay hidden.
            if IsWindowVisible(self.window) == 0 {
                ShowWindow(self.window, SW_SHOW);
            }
            SetForegroundWindow(self.window);
        }
    }

    /// Can somebody see it, or have it back from the taskbar as it is?
    pub fn is_out(&self) -> bool {
        // SAFETY: the window is this app's.
        unsafe { IsWindowVisible(self.window) != 0 }
    }

    pub fn has_news(&self) -> bool {
        PRESSED.with_borrow(|p| !p.is_empty())
    }

    pub fn pressed(&self) -> Vec<Act> {
        // Here because it is asked every turn: the screen it came to has its
        // own measure, and all of it is drawn anew.
        if MOVED.replace(false) {
            let (headline, details, items) = self.drawn.borrow().clone();
            self.draw(&headline, &details, &items);
        }
        let acts = self.acts.borrow();
        PRESSED.take().into_iter().filter_map(|i| acts.get(i).cloned()).collect()
    }

    /// Tab, Return, Space and Escape in the window; true when `message` was one.
    pub fn takes(&self, message: &MSG) -> bool {
        // SAFETY: the message is whole, and the window is this app's.
        self.is_out() && unsafe { IsDialogMessageW(self.window, message) } != 0
    }

    fn px(&self, length: i32) -> i32 {
        (length * self.fonts.borrow().dpi as i32 + 48) / 96
    }

    /// How large `text` is in one of the two letters, broken at `width`: between
    /// words, or inside one that is wider, as an address can be (EDITCONTROL).
    fn size(&self, text: &str, title: bool, width: i32) -> (i32, i32) {
        let text = wide(text);
        let f = self.fonts.borrow();
        // SAFETY: what is taken here, the drawing context and its font, is given
        // back before it ends; the string is NUL-terminated.
        unsafe {
            let dc = GetDC(self.window);
            let before = SelectObject(dc, if title { f.title } else { f.plain });
            let mut r = RECT { left: 0, top: 0, right: width, bottom: 0 };
            DrawTextW(dc, text.as_ptr(), -1, &mut r, DT_CALCRECT | DT_WORDBREAK | DT_EDITCONTROL | DT_NOPREFIX);
            let mut line = SIZE { cx: 0, cy: 0 };
            GetTextExtentPoint32W(dc, text.as_ptr(), text.len() as i32 - 1, &mut line);
            SelectObject(dc, before);
            ReleaseDC(self.window, dc);
            (line.cx.min(r.right.max(1)).max(r.right), r.bottom)
        }
    }

    /// Where everything goes, and how tall it is together. The same order as on
    /// a Mac: words beside up to two buttons that fit there, above others.
    fn plan(&self, headline: &str, details: &str, items: &[Item]) -> (Vec<Part>, i32) {
        let mut parts: Vec<Part> = Vec::new();
        let (edge, all) = (self.px(EDGE), self.px(WIDTH - 2 * EDGE));
        let picture = self.px(64);
        let words = |parts: &mut Vec<Part>, kind: Kind, text: &str, x: i32, y: i32, width: i32| -> i32 {
            if text.is_empty() {
                return 0;
            }
            let (_, height) = self.size(text, kind == Kind::Title, width);
            parts.push(Part { kind, text: text.into(), at: (x, y, width, height) });
            height
        };

        let mut y = edge;
        parts.push(Part { kind: Kind::Icon, text: String::new(), at: (edge, y, picture, picture) });
        let (x, width) = (edge + picture + self.px(16), all - picture - self.px(16));
        let (_, title) = self.size(headline, true, width);
        let (_, below) = self.size(details, false, width);
        let mut line = y + ((picture - title - self.px(4) - below) / 2).max(0);
        line += words(&mut parts, Kind::Title, headline, x, line, width) + self.px(4);
        line += words(&mut parts, Kind::Quiet, details, x, line, width);
        y = line.max(y + picture) + self.px(14);

        for item in items {
            if item.gap {
                parts.push(Part { kind: Kind::Rule, text: String::new(), at: (edge, y, all, 2) });
                y += self.px(14);
            }
            let tall = self.px(30);
            let mut x = edge;
            let mut row = tall;
            let widths: Vec<i32> = item.buttons.iter().map(|b| (self.size(&b.label, false, all).0 + self.px(28)).max(self.px(90))).collect();
            if !item.text.is_empty() {
                let wide: i32 = widths.iter().map(|w| w + self.px(8)).sum();
                if !widths.is_empty() && widths.len() < 3 && self.px(290) + self.px(10) + wide <= all + self.px(8) {
                    let width = self.px(290);
                    let (_, height) = self.size(&item.text, false, width);
                    row = tall.max(height);
                    words(&mut parts, Kind::Plain, &item.text, x, y + (row - height) / 2, width);
                    x += width + self.px(10);
                } else {
                    y += words(&mut parts, Kind::Plain, &item.text, x, y, all) + self.px(8);
                }
            }
            for (b, width) in item.buttons.iter().zip(widths) {
                if x > edge && x + width > edge + all {
                    x = edge;
                    y += row + self.px(8);
                    row = tall;
                }
                parts.push(Part { kind: Kind::Button { enabled: b.enabled }, text: b.label.clone(), at: (x, y + (row - tall) / 2, width, tall) });
                x += width + self.px(8);
            }
            if !item.buttons.is_empty() {
                y += row + self.px(8);
            }
            if !item.note.is_empty() {
                y += words(&mut parts, Kind::Quiet, &item.note, edge, y, all) + self.px(8);
            }
            y += self.px(4);
        }
        let last = "You can close this window: the app keeps running. To see it again, click the J near the clock, at the end of the taskbar, or open Joinery Local AI again.";
        y += words(&mut parts, Kind::Quiet, last, edge, y, all);
        (parts, y + edge)
    }

    /// Fill the window anew, its top left corner staying where it is.
    pub fn draw(&self, headline: &str, details: &str, items: &[Item]) {
        *self.drawn.borrow_mut() = (headline.into(), details.into(), items.to_vec());
        // SAFETY: the window is this app's.
        let dpi = unsafe { GetDpiForWindow(self.window) };
        if dpi != self.fonts.borrow().dpi {
            let old = self.fonts.replace(fonts(dpi));
            self.clear();
            // SAFETY: nothing is drawn with them any more.
            unsafe {
                DeleteObject(old.plain);
                DeleteObject(old.title);
            }
        }
        *self.acts.borrow_mut() = items.iter().flat_map(|i| i.buttons.iter().map(|b| b.act.clone())).collect();

        let (parts, tall) = self.plan(headline, details, items);
        let same_places = {
            let there = self.parts.borrow();
            there.len() == parts.len() && there.iter().zip(&parts).all(|((old, _), new)| old.kind == new.kind && old.at == new.at)
        };
        if same_places {
            // A percentage that went on: only its words change, and nothing flickers.
            for ((old, control), new) in self.parts.borrow_mut().iter_mut().zip(parts) {
                if old.text != new.text {
                    let text = wide(&new.text);
                    // SAFETY: a NUL-terminated string for a control of this window.
                    unsafe { SetWindowTextW(*control, text.as_ptr()) };
                    *old = new;
                }
            }
            return;
        }

        // SAFETY: the window and the controls in it are this app's.
        unsafe {
            let focused = GetFocus();
            let focused = self.parts.borrow().iter().find(|(_, c)| *c == focused).map(|(p, _)| p.text.clone());
            SendMessageW(self.window, WM_SETREDRAW, 0, 0);
            self.clear();
            self.fit(tall);
            let up = SCROLL.get().0;
            let mut buttons = BUTTONS;
            let made: Vec<(Part, HWND)> = parts.into_iter().map(|p| (p.clone(), self.make(&p, up, &mut buttons))).collect();
            if let Some((_, c)) = focused.and_then(|text| made.iter().find(|(p, _)| p.text == text)) {
                SetFocus(*c);
            }
            *self.parts.borrow_mut() = made;
            SendMessageW(self.window, WM_SETREDRAW, 1, 0);
            RedrawWindow(self.window, null(), null_mut(), RDW_ERASE | RDW_INVALIDATE | RDW_ALLCHILDREN);
        }
    }

    fn clear(&self) {
        for (_, control) in self.parts.take() {
            // SAFETY: a control of this window, made here and not kept elsewhere.
            unsafe { DestroyWindow(control) };
        }
    }

    /// Make one label or button. A `button` has the next number.
    unsafe fn make(&self, part: &Part, up: i32, button: &mut usize) -> HWND {
        let f = self.fonts.borrow();
        let (class, style, id, font) = match part.kind {
            Kind::Icon => ("STATIC", SS_ICON, PLAIN, f.plain),
            Kind::Rule => ("STATIC", SS_ETCHEDHORZ, PLAIN, f.plain),
            Kind::Title => ("STATIC", WORDS, PLAIN, f.title),
            Kind::Plain => ("STATIC", WORDS, PLAIN, f.plain),
            Kind::Quiet => ("STATIC", WORDS, QUIET, f.plain),
            Kind::Button { enabled } => {
                *button += 1;
                ("BUTTON", WS_TABSTOP | if enabled { 0 } else { WS_DISABLED }, *button - 1, f.plain)
            }
        };
        let (class, text, program) = (wide(class), wide(&part.text), GetModuleHandleW(null()));
        let (x, y, width, height) = part.at;
        let control =
            CreateWindowExW(0, class.as_ptr(), text.as_ptr(), WS_CHILD | WS_VISIBLE | style, x, y - up, width, height, self.window, id as HMENU, program, null());
        SendMessageW(control, WM_SETFONT, font as WPARAM, 0);
        if part.kind == Kind::Icon {
            // Shared, so Windows keeps one and frees it.
            let icon = LoadImageW(program, 1 as _, IMAGE_ICON, width, height, LR_SHARED);
            SendMessageW(control, STM_SETIMAGE, IMAGE_ICON as WPARAM, icon as LPARAM);
        }
        control
    }

    /// The part of the screen the window is on that the taskbar leaves.
    fn screen(&self) -> RECT {
        // SAFETY: the structure is whole and lives for the call.
        unsafe {
            let mut info: MONITORINFO = std::mem::zeroed();
            info.cbSize = size_of::<MONITORINFO>() as u32;
            GetMonitorInfoW(MonitorFromWindow(self.window, MONITOR_DEFAULTTONEAREST), &mut info);
            info.rcWork
        }
    }

    /// Make the window as tall as what is in it, or as the screen allows: then
    /// it scrolls, and stays as far down as it was. One that grows past the
    /// screen's lower edge moves up.
    fn fit(&self, tall: i32) {
        let screen = self.screen();
        let dpi = self.fonts.borrow().dpi;
        // SAFETY: the rectangles live for the calls, and the window is this app's.
        unsafe {
            let mut outer = RECT { left: 0, top: 0, right: self.px(WIDTH), bottom: 0 };
            AdjustWindowRectExForDpi(&mut outer, STYLE & !WS_VSCROLL, 0, WS_EX_CONTROLPARENT, dpi);
            let frame = outer.bottom - outer.top;
            let page = tall.min(screen.bottom - screen.top - frame);
            let mut now: RECT = std::mem::zeroed();
            GetWindowRect(self.window, &mut now);
            let height = page + frame;
            let top = if now.bottom - now.top < height { now.top.min(screen.bottom - height).max(screen.top) } else { now.top };
            if IsIconic(self.window) == 0 {
                SetWindowPos(self.window, null_mut(), now.left, top, outer.right - outer.left, height, SWP_NOZORDER | SWP_NOACTIVATE);
            }
            let at = SCROLL.get().0.clamp(0, tall - page);
            SCROLL.set((at, tall, page));
        }
        bar(self.window);
    }

    fn to_the_middle(&self) {
        let screen = self.screen();
        // SAFETY: the rectangle lives for the call, and the window is this app's.
        unsafe {
            let mut now: RECT = std::mem::zeroed();
            GetWindowRect(self.window, &mut now);
            let (width, height) = (now.right - now.left, now.bottom - now.top);
            let (x, y) = (screen.left + (screen.right - screen.left - width) / 2, screen.top + (screen.bottom - screen.top - height) / 3);
            SetWindowPos(self.window, null_mut(), x, y.max(screen.top), 0, 0, SWP_NOSIZE | SWP_NOZORDER | SWP_NOACTIVATE);
        }
    }
}
