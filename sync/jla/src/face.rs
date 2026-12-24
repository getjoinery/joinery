//! What the app shows a person: its menu and, on a Mac, its window. Both are
//! drawn from the same list, so they say and offer the same.

use crate::agent::{ExtraState, State, Status, WAITS_FOR_SIGN_INS};
use crate::ollama::truncate;

/// What a menu line or a button does.
#[derive(Clone, Debug, PartialEq)]
pub enum Act {
    Pair,
    Approve,
    /// Open this site's page of computers.
    Open(String),
    Leave(String),
    InstallExtra(String),
    RemoveExtra(String),
    OthersOn,
    CopyCodex,
    CopyKey,
    OthersOff,
    Remove,
    Quit,
}

#[derive(Clone, Debug, PartialEq)]
pub struct Button {
    pub label: String,
    pub act: Act,
    pub enabled: bool,
}

/// Words, what is wrong with them if anything, and what can be done.
#[derive(Clone, Debug, Default, PartialEq)]
pub struct Item {
    /// Set apart from what is above it.
    pub gap: bool,
    pub text: String,
    pub note: String,
    pub buttons: Vec<Button>,
}

impl Item {
    fn new(gap: bool, text: &str) -> Item {
        Item { gap, text: truncate(text, 90), ..Item::default() }
    }

    fn note(mut self, note: &str) -> Item {
        self.note = truncate(note, 90);
        self
    }

    fn button(self, label: &str, act: Act) -> Item {
        self.button_if(label, act, true)
    }

    fn button_if(mut self, label: &str, act: Act, enabled: bool) -> Item {
        self.buttons.push(Button { label: label.into(), act, enabled });
        self
    }
}

/// One line saying what the app is doing.
pub fn describe(s: &Status) -> String {
    match &s.state {
        State::NotPaired => "Not paired with a site".into(),
        State::Pairing { code, url } => format!("Approve code {code} at {url}"),
        State::Preparing { percent, detail } => format!("Getting ready: {detail} ({percent}%)"),
        State::Ready => format!(
            "Ready, running {}{}{}",
            s.model.as_deref().unwrap_or("the model"),
            if s.sites.len() > 1 { format!(" for {} sites", s.sites.len()) } else { String::new() },
            s.runner.as_deref().map(|r| format!(". {r}")).unwrap_or_default()
        ),
        State::Working => "Working on a request".into(),
        State::Problem(why) => format!("Needs attention: {why}"),
    }
}

/// The same in a few words, for the top of the window.
pub fn headline(state: &State) -> &'static str {
    match state {
        State::NotPaired => "Add your Joinery site to start",
        State::Pairing { .. } => "Waiting for your approval",
        State::Preparing { .. } => "Getting ready",
        State::Ready => "Your AI is ready",
        State::Working => "Your AI is answering",
        State::Problem(_) => "Needs your attention",
    }
}

/// What goes under the headline: `describe` without the words it repeats.
pub fn details(s: &Status) -> String {
    let line = describe(s);
    let rest = ["Ready, ", "Getting ready: ", "Needs attention: "].iter().find_map(|said| line.strip_prefix(said)).unwrap_or(&line);
    let mut letters = rest.chars();
    letters.next().map(|first| first.to_uppercase().chain(letters).collect()).unwrap_or_default()
}

/// Is it waiting for somebody to do something here before it can start? The
/// window opens by itself then.
pub fn waits_for_a_person(state: &State) -> bool {
    match state {
        State::NotPaired => true,
        State::Problem(why) => why == WAITS_FOR_SIGN_INS,
        _ => false,
    }
}

/// Everything under the line that says what the app is doing. `others` is the
/// line about other computers while they are let in; `computer` is Mac or PC.
pub fn items(s: &Status, others: Option<&str>, computer: &str) -> Vec<Item> {
    let mut out = Vec::new();
    if matches!(s.state, State::Pairing { .. }) {
        out.push(Item::default().button("Open the approval page", Act::Approve));
    }
    for site in &s.sites {
        out.push(
            Item::new(true, &site.base)
                .note(&site.trouble)
                .button("Open Your Computers", Act::Open(site.id.clone()))
                .button("Leave", Act::Leave(site.id.clone())),
        );
    }
    out.push(Item::new(true, "").button(if s.sites.is_empty() { "Pair with a site…" } else { "Add a site…" }, Act::Pair));
    for (i, e) in s.extras.iter().enumerate() {
        let gap = i == 0;
        out.push(match &e.state {
            ExtraState::Ask | ExtraState::Available => {
                Item::new(gap, "").button(&format!("Install {} ({} GB)…", e.label, e.download_gb), Act::InstallExtra(e.model.clone()))
            }
            ExtraState::NoRoom(gb) => Item::new(gap, &format!("{} needs {gb} GB of free disk", e.label)),
            ExtraState::Installing { percent, detail } => Item::new(gap, &format!("Installing {}: {detail} ({percent}%)", e.label)),
            ExtraState::Failed(why) => Item::new(gap, &format!("{} could not be installed: {why}", e.label)),
            ExtraState::Installed => Item::new(gap, "").button(&format!("Remove {}…", e.label), Act::RemoveExtra(e.model.clone())),
        });
    }
    out.push(match others {
        Some(line) => Item::new(true, line)
            .button("Copy the address for Codex", Act::CopyCodex)
            .button("Copy the address and key", Act::CopyKey)
            .button("Stop letting them in…", Act::OthersOff),
        None => Item::new(true, "").button("Let other computers use this AI…", Act::OthersOn),
    });
    out.push(Item::new(true, "").button(&format!("Remove from this {computer}…"), Act::Remove).button("Quit Joinery Local AI", Act::Quit));
    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::agent::{first_status, Extra, SiteStatus};

    fn acts(items: &[Item]) -> Vec<Act> {
        items.iter().flat_map(|i| i.buttons.iter().map(|b| b.act.clone())).collect()
    }

    #[test]
    fn it_offers_what_can_be_done_now() {
        let mut s = first_status().lock().unwrap().clone();
        s.state = State::NotPaired;
        assert_eq!(acts(&items(&s, None, "Mac")), [Act::Pair, Act::OthersOn, Act::Remove, Act::Quit]);
        s.state = State::Pairing { code: "ABCD".into(), url: "https://a.example/x".into() };
        assert_eq!(acts(&items(&s, None, "Mac"))[0], Act::Approve);

        s.state = State::Ready;
        s.sites = vec![SiteStatus { id: "1".into(), base: "https://a.example".into(), name: None, trouble: "cannot be reached".into() }];
        s.extras = vec![Extra { model: "m".into(), label: "Muse".into(), about: String::new(), download_gb: 9, state: ExtraState::Available }];
        let on = items(&s, Some("Other computers can use this AI"), "Mac");
        assert_eq!(
            acts(&on),
            [
                Act::Open("1".into()),
                Act::Leave("1".into()),
                Act::Pair,
                Act::InstallExtra("m".into()),
                Act::CopyCodex,
                Act::CopyKey,
                Act::OthersOff,
                Act::Remove,
                Act::Quit
            ]
        );
        assert_eq!((on[0].text.as_str(), on[0].note.as_str()), ("https://a.example", "cannot be reached"));
    }

    #[test]
    fn the_window_says_nothing_twice() {
        let mut s = first_status().lock().unwrap().clone();
        let mut said = |state: State| {
            s.state = state;
            format!("{}. {}", headline(&s.state), details(&s))
        };
        assert_eq!(said(State::Ready), "Your AI is ready. Running the model");
        assert_eq!(said(State::Problem("the disk is full".into())), "Needs your attention. The disk is full");
        assert_eq!(said(State::Preparing { percent: 5, detail: "Starting".into() }), "Getting ready. Starting (5%)");
        assert_eq!(said(State::NotPaired), "Add your Joinery site to start. Not paired with a site");
    }

    #[test]
    fn it_opens_by_itself_only_when_somebody_has_to_act() {
        assert!(waits_for_a_person(&State::NotPaired));
        assert!(waits_for_a_person(&State::Problem(WAITS_FOR_SIGN_INS.into())));
        assert!(!waits_for_a_person(&State::Problem("the site is down".into())));
        assert!(!waits_for_a_person(&State::Ready));
    }
}
