//! The Mac app's window, and what the Dock asks of the app. Everything here is
//! for the main thread.

use jla::face::{Act, Item};
use objc2::rc::Retained;
use objc2::runtime::{NSObject, NSObjectProtocol, ProtocolObject};
use objc2::{define_class, msg_send, sel, DefinedClass, MainThreadMarker, MainThreadOnly};
use objc2_app_kit::{
    NSAlert, NSAlertFirstButtonReturn, NSApplication, NSApplicationDelegate, NSApplicationTerminateReply, NSBackingStoreType, NSBox, NSBoxType,
    NSButton, NSColor, NSFont, NSImageView, NSLayoutAttribute, NSScrollView, NSStackView, NSTextField, NSUserInterfaceLayoutOrientation, NSView, NSWindow,
    NSWindowStyleMask,
};
use objc2_foundation::{NSEdgeInsets, NSPoint, NSRect, NSSize, NSString};
use std::cell::{Cell, RefCell};

const WIDTH: f64 = 600.0;
const EDGE: f64 = 24.0;

pub struct Asked {
    /// What the buttons in the window do, by the number each carries.
    acts: RefCell<Vec<Act>>,
    pressed: RefCell<Vec<Act>>,
    /// The app was opened while it runs, or its Dock icon clicked.
    open: Cell<bool>,
    /// Ends what the app runs. Set once the app has it.
    end: RefCell<Option<Box<dyn Fn()>>>,
}

define_class!(
    // SAFETY: NSObject asks nothing of its subclasses, and this has no Drop.
    #[unsafe(super(NSObject))]
    #[thread_kind = MainThreadOnly]
    #[name = "JoineryLocalAIDelegate"]
    #[ivars = Asked]
    pub struct Delegate;

    // SAFETY: NSObjectProtocol has no safety requirements.
    unsafe impl NSObjectProtocol for Delegate {}

    // SAFETY: the signatures are those of the protocol.
    unsafe impl NSApplicationDelegate for Delegate {
        #[unsafe(method(applicationShouldHandleReopen:hasVisibleWindows:))]
        fn reopen(&self, _app: &NSApplication, _visible: bool) -> bool {
            self.ivars().open.set(true);
            false
        }

        /// Quit in the Dock or the app's menu, and signing out or shutting down.
        #[unsafe(method(applicationShouldTerminate:))]
        fn terminate(&self, _app: &NSApplication) -> NSApplicationTerminateReply {
            if let Some(end) = self.ivars().end.borrow().as_ref() {
                end();
            }
            NSApplicationTerminateReply::TerminateNow
        }
    }

    impl Delegate {
        #[unsafe(method(pressed:))]
        fn pressed(&self, button: &NSButton) {
            if let Some(act) = self.ivars().acts.borrow().get(button.tag() as usize) {
                self.ivars().pressed.borrow_mut().push(act.clone());
            }
        }
    }
);

pub struct Window {
    delegate: Retained<Delegate>,
    window: Retained<NSWindow>,
}

impl Window {
    pub fn new(app: &NSApplication, mtm: MainThreadMarker) -> Window {
        let asked = Asked { acts: RefCell::default(), pressed: RefCell::default(), open: Cell::new(false), end: RefCell::new(None) };
        let this = Delegate::alloc(mtm).set_ivars(asked);
        // SAFETY: NSObject's init.
        let delegate: Retained<Delegate> = unsafe { msg_send![super(this), init] };
        app.setDelegate(Some(ProtocolObject::from_ref(&*delegate)));
        let style = NSWindowStyleMask::Titled | NSWindowStyleMask::Closable | NSWindowStyleMask::Miniaturizable;
        let frame = NSRect::new(NSPoint::new(0.0, 0.0), NSSize::new(WIDTH, 300.0));
        // SAFETY: a plain window; closing it only hides it, so this stays its owner.
        let window = unsafe {
            let w = NSWindow::initWithContentRect_styleMask_backing_defer(NSWindow::alloc(mtm), frame, style, NSBackingStoreType::Buffered, false);
            w.setReleasedWhenClosed(false);
            w
        };
        window.setTitle(&NSString::from_str("Joinery Local AI"));
        window.center();
        Window { delegate, window }
    }

    /// What ends the programs the app runs, for when the system ends the app.
    pub fn on_end(&self, end: Box<dyn Fn()>) {
        *self.delegate.ivars().end.borrow_mut() = Some(end);
    }

    pub fn open(&self, app: &NSApplication) {
        self.window.makeKeyAndOrderFront(None);
        #[allow(deprecated)]
        app.activateIgnoringOtherApps(true);
    }

    /// Can somebody see it, or have it back as it is, from the Dock or by
    /// going back to an app they hid?
    pub fn is_out(&self) -> bool {
        self.window.isVisible() || self.window.isMiniaturized() || NSApplication::sharedApplication(self.window.mtm()).isHidden()
    }

    /// Was the app opened since the last time this was asked?
    pub fn wanted(&self) -> bool {
        self.delegate.ivars().open.replace(false)
    }

    pub fn has_news(&self) -> bool {
        self.delegate.ivars().open.get() || !self.delegate.ivars().pressed.borrow().is_empty()
    }

    pub fn pressed(&self) -> Vec<Act> {
        self.delegate.ivars().pressed.take()
    }

    /// Fill the window anew, its top edge staying where it is.
    pub fn draw(&self, app: &NSApplication, headline: &str, details: &str, items: &[Item]) {
        let mtm = self.window.mtm();
        let mut acts = Vec::new();
        let all = stack(mtm, NSUserInterfaceLayoutOrientation::Vertical, 10.0);
        all.setAlignment(NSLayoutAttribute::Leading);
        all.setEdgeInsets(NSEdgeInsets { top: EDGE, left: EDGE, bottom: EDGE, right: EDGE });

        let words = stack(mtm, NSUserInterfaceLayoutOrientation::Vertical, 4.0);
        words.setAlignment(NSLayoutAttribute::Leading);
        let top = label(mtm, headline, WIDTH - 2.0 * EDGE - 80.0);
        top.setFont(Some(&NSFont::boldSystemFontOfSize(20.0)));
        words.addArrangedSubview(&top);
        words.addArrangedSubview(&quiet(mtm, details, WIDTH - 2.0 * EDGE - 80.0));
        let head = stack(mtm, NSUserInterfaceLayoutOrientation::Horizontal, 16.0);
        if let Some(picture) = app.applicationIconImage() {
            picture.setSize(NSSize::new(64.0, 64.0));
            head.addArrangedSubview(&NSImageView::imageViewWithImage(&picture, mtm));
        }
        head.addArrangedSubview(&words);
        all.addArrangedSubview(&head);

        for item in items {
            if item.gap {
                let rule = NSBox::new(mtm);
                rule.setBoxType(NSBoxType::Separator);
                all.addArrangedSubview(&rule);
                rule.widthAnchor().constraintEqualToConstant(WIDTH - 2.0 * EDGE).setActive(true);
            }
            let row = stack(mtm, NSUserInterfaceLayoutOrientation::Horizontal, 8.0);
            let mut buttons = Vec::new();
            for b in &item.buttons {
                // SAFETY: the delegate lives as long as the window, and `pressed:` takes the button.
                let button = unsafe { NSButton::buttonWithTitle_target_action(&NSString::from_str(&b.label), Some(&self.delegate), Some(sel!(pressed:)), mtm) };
                button.setTag(acts.len() as isize);
                button.setEnabled(b.enabled);
                acts.push(b.act.clone());
                buttons.push(button);
            }
            if !item.text.is_empty() {
                // Beside up to two buttons that fit there; others go under the words.
                let wide: f64 = buttons.iter().map(|b| b.fittingSize().width + 8.0).sum();
                let beside = !buttons.is_empty() && buttons.len() < 3 && 300.0 + wide <= WIDTH - 2.0 * EDGE;
                let text = label(mtm, &item.text, if beside { 300.0 } else { WIDTH - 2.0 * EDGE });
                if beside {
                    text.widthAnchor().constraintEqualToConstant(300.0).setActive(true);
                    row.addArrangedSubview(&text);
                } else {
                    all.addArrangedSubview(&text);
                }
            }
            for button in &buttons {
                row.addArrangedSubview(button);
            }
            if !item.buttons.is_empty() {
                all.addArrangedSubview(&row);
            }
            if !item.note.is_empty() {
                all.addArrangedSubview(&quiet(mtm, &item.note, WIDTH - 2.0 * EDGE));
            }
        }
        all.addArrangedSubview(&quiet(mtm, "You can close this window: the app keeps running. To see it again, click the Joinery Local AI icon in the Dock, the row of icons at the edge of the screen.", WIDTH - 2.0 * EDGE));
        *self.delegate.ivars().acts.borrow_mut() = acts;
        self.show(&all);
    }

    /// Put `all` into the window. What is taller than the screen scrolls, and
    /// stays as far down as it was. A window that grows past the screen's lower
    /// edge moves up; one a person put there stays.
    fn show(&self, all: &NSStackView) {
        let (old, tall) = (self.window.frame(), all.fittingSize().height);
        let bar = self.window.frameRectForContentRect(NSRect::ZERO).size.height;
        let room = self.window.screen().map_or(f64::MAX, |s| s.visibleFrame().size.height - bar);
        if tall <= room {
            self.window.setContentView(Some(all));
            self.window.setContentSize(NSSize::new(WIDTH, tall));
        } else {
            let scrolled = self.window.contentView().and_then(|v| v.downcast::<NSScrollView>().ok()).map_or(0.0, |v| {
                let seen = v.documentVisibleRect();
                v.documentView().map_or(0.0, |d| d.frame().size.height - seen.origin.y - seen.size.height)
            });
            let scroll = NSScrollView::new(self.window.mtm());
            scroll.setHasVerticalScroller(true);
            scroll.setDrawsBackground(false);
            all.setFrameSize(NSSize::new(WIDTH, tall));
            scroll.setDocumentView(Some(all));
            self.window.setContentView(Some(&scroll));
            self.window.setContentSize(NSSize::new(WIDTH, room));
            // Counted from the bottom.
            all.scrollPoint(NSPoint::new(0.0, tall - room - scrolled));
        }
        let height = self.window.frame().size.height;
        let mut top = old.origin.y + old.size.height;
        if let Some(screen) = self.window.screen().filter(|_| height > old.size.height) {
            top = top.max(screen.visibleFrame().origin.y + height);
        }
        self.window.setFrameTopLeftPoint(NSPoint::new(old.origin.x, top));
    }
}

fn stack(mtm: MainThreadMarker, way: NSUserInterfaceLayoutOrientation, spacing: f64) -> Retained<NSStackView> {
    let s = NSStackView::new(mtm);
    s.setOrientation(way);
    s.setSpacing(spacing);
    s
}

/// Words that wrap at `width`, and can be marked and copied.
fn label(mtm: MainThreadMarker, text: &str, width: f64) -> Retained<NSTextField> {
    let l = NSTextField::wrappingLabelWithString(&NSString::from_str(text), mtm);
    l.setPreferredMaxLayoutWidth(width);
    l
}

fn quiet(mtm: MainThreadMarker, text: &str, width: f64) -> Retained<NSTextField> {
    let l = label(mtm, text, width);
    l.setTextColor(Some(&NSColor::secondaryLabelColor()));
    l
}

/// Show `text`, its first sentence or paragraph as the heading. True when the
/// first of `buttons` was chosen. With two, Return does nothing and Escape
/// means the second, Cancel.
fn alert(text: &str, buttons: &[&str], field: Option<&NSView>) -> bool {
    let Some(mtm) = MainThreadMarker::new() else { return false };
    let alert = NSAlert::new(mtm);
    let (head, rest) = match text.split_once("\n\n") {
        Some(parts) => parts,
        None => text.find("? ").map_or((text, ""), |i| (&text[..=i], &text[i + 2..])),
    };
    alert.setMessageText(&NSString::from_str(head));
    alert.setInformativeText(&NSString::from_str(rest));
    // An open question does not keep the Mac from shutting down.
    alert.window().setPreventsApplicationTerminationWhenModal(false);
    let made: Vec<_> = buttons.iter().map(|b| alert.addButtonWithTitle(&NSString::from_str(b))).collect();
    if let (Some(field), window) = (field, alert.window()) {
        alert.setAccessoryView(Some(field));
        alert.layout();
        window.makeFirstResponder(Some(field));
    } else if let [act, _cancel] = &made[..] {
        act.setKeyEquivalent(&NSString::from_str(""));
    }
    #[allow(deprecated)]
    NSApplication::sharedApplication(mtm).activateIgnoringOtherApps(true);
    alert.runModal() == NSAlertFirstButtonReturn
}

pub fn confirm(question: &str, button: &str) -> bool {
    alert(question, &[button, "Cancel"], None)
}

pub fn tell(what: &str) {
    alert(what, &["OK"], None);
}

/// Ask for one line of text; None when it was left as it was or cancelled.
pub fn ask_line(question: &str, start: &str, button: &str) -> Option<String> {
    let mtm = MainThreadMarker::new()?;
    let field = NSTextField::textFieldWithString(&NSString::from_str(start), mtm);
    field.setFrame(NSRect::new(NSPoint::new(0.0, 0.0), NSSize::new(300.0, 24.0)));
    if !alert(question, &[button, "Cancel"], Some(&field)) {
        return None;
    }
    let text = field.stringValue().to_string().trim().to_string();
    (!text.is_empty() && text != start).then_some(text)
}
