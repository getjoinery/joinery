//! What the app shows a person: its menu and its window. Both are drawn from
//! the same list, so they say and offer the same.

use crate::agent::{ExtraState, Given, ProgramAddress, SiteStatus, State, Status, WAITS_FOR_SIGN_INS};
use crate::ollama::truncate;
use crate::others::Address;
use crate::update::{Offer, OfferState, What};

/// What a menu line or a button does.
#[derive(Clone, Debug, PartialEq)]
pub enum Act {
    Pair,
    Approve,
    /// Open this site's page of computers, where one is added that uses this AI.
    Open(String),
    Leave(String),
    /// Copy the address this site gives for programs.
    CopySite(String),
    /// Have this site give another, or one again.
    NewSiteAddress(String),
    InstallExtra(String),
    RemoveExtra(String),
    /// Let programs use the AI, those of the network too.
    AddressOn,
    Copy,
    NewAddress,
    AddressOff,
    /// Open this site's settings, where web searches are switched on.
    SearchSite(String),
    /// Ask for a key for them.
    SearchKey,
    SearchKeyRemove,
    /// Update to this version.
    Update(What, String),
    PutOff(What),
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

    /// An address is shown whole, however long: it wraps in the window.
    fn address(shown: &str) -> Item {
        Item { gap: true, text: shown.into(), ..Item::default() }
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

/// Under the first site that is all right: it is the same for each.
const FROM_ANYWHERE: &str = "Another computer you add to the site can use this AI on any network.";

/// One line saying what the app is doing.
pub fn describe(s: &Status) -> String {
    match &s.state {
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
        State::TooSmall(why) => why.clone(),
    }
}

/// The same in a few words, for the top of the window.
pub fn headline(state: &State) -> &'static str {
    match state {
        State::Pairing { .. } => "Waiting for your approval",
        State::Preparing { .. } => "Getting ready",
        State::Ready => "Your AI is ready",
        State::Working => "Your AI is answering",
        State::Problem(_) => "Needs your attention",
        State::TooSmall(_) => "This computer cannot run this AI",
    }
}

/// What goes under the headline: `describe` without the words it repeats.
pub fn details(s: &Status) -> String {
    let line = describe(s);
    let rest = ["Ready, ", "Getting ready: ", "Needs attention: "].iter().find_map(|said| line.strip_prefix(said)).unwrap_or(&line);
    if rest.starts_with("http") {
        return rest.into();
    }
    let mut letters = rest.chars();
    letters.next().map(|first| first.to_uppercase().chain(letters).collect()).unwrap_or_default()
}

/// Is it waiting for somebody to do something here before it can start? The
/// window opens by itself then.
pub fn waits_for_a_person(state: &State) -> bool {
    matches!(state, State::Problem(why) if why == WAITS_FOR_SIGN_INS)
}

/// The address a site gives for programs, which works from anywhere. `first`
/// says what it is for.
fn site_address_item(site: &SiteStatus, given: &Given, first: bool) -> Item {
    let what_for = if first { "For any program that lets you add your own AI. Works at home and away." } else { "" };
    Item::address(&given.shown)
        .note(if site.trouble.is_empty() { what_for } else { &site.trouble })
        .button("Copy the address", Act::CopySite(site.id.clone()))
        .button("New address…", Act::NewSiteAddress(site.id.clone()))
        .button(LEAVE, Act::Leave(site.id.clone()))
}

const LEAVE: &str = "Leave this site";

/// A site with no address to show.
fn site_item(site: &SiteStatus, first: bool) -> Item {
    let item = Item::new(true, &site.base);
    let item = match &site.address {
        ProgramAddress::OnItsPage => item.note(if first { FROM_ANYWHERE } else { "" }).button("Use it from anywhere…", Act::Open(site.id.clone())),
        ProgramAddress::Gone { why, .. } => item.note(why).button("Get the address…", Act::NewSiteAddress(site.id.clone())),
        _ => item,
    };
    let item = if site.trouble.is_empty() { item } else { item.note(&site.trouble) };
    item.button(LEAVE, Act::Leave(site.id.clone()))
}

/// The address at home, to be copied into a program: once the AI can answer.
/// It is the `alternate` where a site gives one that works from anywhere.
fn address_item(s: &Status, address: Option<&Result<Address, String>>, computer: &str, alternate: bool) -> Option<Item> {
    if s.models.is_empty() {
        let first = s.sites.is_empty() && matches!(s.state, State::Preparing { .. });
        return first.then(|| Item::new(true, "Once this is done, you copy the address for your programs here."));
    }
    let stop = |item: Item| item.button("Stop…", Act::AddressOff);
    Some(match address {
        None if alternate => Item::new(true, "An alternate address, for your home network only.").button("Get the address…", Act::AddressOn),
        None => Item::new(true, "Other programs can use this AI too.").button("Get the address…", Act::AddressOn),
        Some(Err(why)) if alternate => stop(Item::new(true, &format!("The address for your home network does not work: {why}"))),
        Some(Err(why)) => stop(Item::new(true, &format!("Other programs cannot use this AI: {why}"))),
        Some(Ok(a)) => {
            let item = Item::address(&a.shown).button("Copy the address", Act::Copy);
            let note = if a.changed {
                format!("This {computer} has a new network address. Copy it into your programs again.")
            } else if !a.theirs.is_empty() {
                format!("Not at {}: another program here answers there.", a.theirs.join(" and "))
            } else if a.offline {
                format!("This {computer} is on no network now, so only programs on it can use this AI.")
            } else if alternate {
                format!("Alternate, {} only.", if a.alone { format!("for programs on this {computer}") } else { "home network".into() })
            } else if !a.alone {
                "For any program that lets you add your own AI. Works on your home network.".into()
            } else {
                format!("For any program on this {computer} that lets you add your own AI.")
            };
            let item = item.note(&note);
            stop(if a.network { item.button("New address…", Act::NewAddress) } else { item.button("Other computers too…", Act::AddressOn) })
        }
    })
}

/// Who searches the web for programs, and how to have that: a site first, a key second.
fn search_item(s: &Status) -> Option<Item> {
    let search = s.search.as_ref().filter(|_| !s.models.is_empty())?;
    let remove = |item: Item| if search.key { item.button("Remove the key…", Act::SearchKeyRemove) } else { item };
    if let Some(site) = &search.site {
        let item = Item::new(true, &format!("Programs search the web through {site}."));
        let item = if search.key { item.note("Your Brave key is used when the site cannot.") } else { item };
        return Some(remove(item.button("Settings…", Act::SearchSite(site.clone()))));
    }
    if search.key {
        let item = Item::new(true, "Programs search the web with your Brave key.");
        return Some(remove(match &search.away {
            Some(site) => item.note(&format!("{site} cannot be reached now.")),
            None => item,
        }));
    }
    if let Some(site) = &search.away {
        let item = Item::new(true, &format!("Programs search the web through {site}.")).note("It cannot be reached now, so they cannot search.");
        return Some(item.button("Settings…", Act::SearchSite(site.clone())).button("Paste a Brave key…", Act::SearchKey));
    }
    let item = Item::new(true, "Programs cannot search the web yet.");
    let item = match (&search.could, &search.too_old) {
        (Some(site), _) => item.note(SEARCHES_GO).button(USE_YOUR_SITE, Act::SearchSite(site.clone())),
        (None, Some(site)) => item.note(&format!("{site} cannot do this until it is updated.")),
        (None, None) => item.note(SEARCHES_GO).button(USE_YOUR_SITE, Act::Pair),
    };
    Some(item.button("Paste a Brave key…", Act::SearchKey))
}

const SEARCHES_GO: &str = "Searches go to Brave, a search service.";
const USE_YOUR_SITE: &str = "Use your Joinery site…";

/// Where a site's web searches are switched on.
pub fn search_settings(base: &str) -> String {
    format!("{base}/admin/admin_settings_plugins?plugin=joinery_ai")
}

/// What is asked for a key.
pub const SEARCH_KEY_QUESTION: &str = "With a key from Brave, programs that use this AI can search the web. What they search for goes to Brave.\n\n\
     1. Make an account at api-dashboard.search.brave.com. Brave asks for a card.\n\
     2. Choose the Search plan. $5 a month are free, about 1,000 searches.\n\
     3. Set a monthly usage limit of 1,000, so it stays free.\n\
     4. Make a key under API keys and paste it here. It is tried with one search.\n\n\
     Your Brave key:";

/// What is asked for a site to pair with. Whoever has none learns here what it is for.
pub fn site_question(first: bool, computer: &str) -> String {
    let what = format!(
        "Your own Joinery site makes this AI reachable from anywhere: your programs ask the site, and the site asks this {computer}. The site can use the AI too.\n\n\
         A Joinery site is your own website, mail and files on a server of yours. No site yet? getjoinery.com shows how to get one.\n\n"
    );
    format!("{}The address of your Joinery site:", if first { &what } else { "" })
}

/// How large a download is, in words.
fn size(bytes: u64) -> String {
    match bytes {
        0..=999_999_999 => format!("{} MB", bytes.div_ceil(1_000_000)),
        _ => format!("{:.1} GB", bytes as f64 / 1e9),
    }
}

/// A newer version, and how far it got.
fn update_item(o: &Offer, computer: &str) -> Item {
    let (name, version, have) = (o.what.name(), &o.version, &o.have);
    let act = Act::Update(o.what, version.clone());
    match &o.state {
        OfferState::Offered => Item::new(true, &format!("{name} {version} is ready. You have {have}."))
            .note(&match (o.what, computer) {
                (What::Ollama, _) => format!("The program that runs your AI. {} to download.", size(o.size)),
                (What::App, "Mac") => format!("{} to download. Then macOS asks for your password.", size(o.size)),
                (What::App, _) => format!("{} to download. Then this app restarts.", size(o.size)),
            })
            .button(&format!("Update {name}"), act)
            .button("Later", Act::PutOff(o.what)),
        // Minutes for Ollama on Windows: 2.4 GB unpacked, and the signature of every program.
        OfferState::Downloading(100) => Item::new(true, &format!("Updating {name}: unpacking and checking it")),
        OfferState::Downloading(percent) => Item::new(true, &format!("Updating {name}: downloading ({percent}%)")),
        OfferState::Starting => Item::new(true, &format!("Updating {name}: starting {version} once to see that it works")),
        OfferState::Waiting => Item::new(true, &format!("Updating {name}: it goes on once nothing else is under way")),
        OfferState::Installing if o.what == What::Ollama => Item::new(true, &format!("Updating {name}: trying {version}")),
        OfferState::Installing if computer == "Mac" => Item::new(true, &format!("Updating {name}: macOS asks for your password")),
        OfferState::Installing => Item::new(true, &format!("Updating {name}: this app restarts")),
        OfferState::Failed(why) => Item::new(true, &format!("{name} {version} could not be installed"))
            .note(why)
            .button("Try again", act)
            .button("Later", Act::PutOff(o.what)),
        OfferState::Undone(why) => Item::new(true, &format!("{name} {version} did not work here, so {have} stays in use."))
            .note(why)
            .button("OK", Act::PutOff(o.what)),
    }
}

/// The updates in one line without what changes every moment, for app.log.
pub fn updates_line(s: &Status) -> Option<String> {
    let said = s.updates.iter().map(|o| {
        let how = match &o.state {
            OfferState::Offered => "ready".into(),
            OfferState::Downloading(_) => "downloading".into(),
            OfferState::Starting => "starting it beside the old one".into(),
            OfferState::Waiting => "waiting".into(),
            OfferState::Installing => "installing".into(),
            OfferState::Failed(why) => format!("failed: {why}"),
            OfferState::Undone(why) => format!("did not work, {} stays in use: {why}", o.have),
        };
        format!("Update of {} to {}: {how}", o.what.name(), o.version)
    });
    let said = said.collect::<Vec<_>>().join("; ");
    (!said.is_empty()).then_some(said)
}

/// Is there an update to look at?
pub fn offers_update(s: &Status) -> bool {
    s.updates.iter().any(|o| o.state == OfferState::Offered)
}

/// Everything under the line that says what the app is doing. `address` is
/// what `Others::address` says; `computer` is Mac or PC.
pub fn items(s: &Status, address: Option<&Result<Address, String>>, computer: &str) -> Vec<Item> {
    let mut out = Vec::new();
    if matches!(s.state, State::Pairing { .. }) {
        out.push(Item::default().button("Open the approval page", Act::Approve));
    }
    out.extend(s.updates.iter().map(|o| update_item(o, computer)));
    if s.app_unchecked {
        out.push(Item::new(true, "A newer Joinery Local AI may be ready. Get it at getjoinery.com."));
    }
    // The addresses that work from anywhere first, then the one at home.
    let given = |site: &SiteStatus| match &site.address {
        ProgramAddress::Known(given) if !s.models.is_empty() => Some(given.clone()),
        _ => None,
    };
    let known: Vec<Item> = s.sites.iter().filter_map(|site| given(site).map(|g| (site, g))).enumerate().map(|(i, (site, g))| site_address_item(site, &g, i == 0)).collect();
    let alternate = !known.is_empty();
    out.extend(known);
    out.extend(address_item(s, address, computer, alternate));
    out.extend(search_item(s));
    let by_hand = |site: &SiteStatus| site.address == ProgramAddress::OnItsPage && site.trouble.is_empty() && !s.models.is_empty();
    let first = s.sites.iter().position(by_hand);
    out.extend(s.sites.iter().enumerate().filter(|(_, site)| given(site).is_none()).map(|(i, site)| site_item(site, first == Some(i))));
    match (s.sites.is_empty(), &s.state) {
        // Nothing to offer a site.
        (true, State::TooSmall(_)) => {}
        (true, _) => out.push(Item::new(true, "To use this AI away from home too, connect your own Joinery site.").button("Use it from anywhere…", Act::Pair)),
        _ => out.push(Item::new(true, "").button("Add a site…", Act::Pair)),
    }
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
    out.push(Item::new(true, "").button(&format!("Remove from this {computer}…"), Act::Remove).button("Quit Joinery Local AI", Act::Quit));
    out
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::agent::{first_status, Extra, Searching, SiteStatus};

    fn acts(items: &[Item]) -> Vec<Act> {
        items.iter().flat_map(|i| i.buttons.iter().map(|b| b.act.clone())).collect()
    }

    fn found(network: bool, changed: bool) -> Result<Address, String> {
        Ok(Address { whole: "http://192.168.1.167:11441/SECRET/v1".into(), shown: "http://192.168.1.167:11441/••••••••/v1".into(), place: "192.168.1.167:11441".into(), network, offline: false, changed, tailscale: None, alone: !network, theirs: vec![] })
    }

    #[test]
    fn it_offers_what_can_be_done_now() {
        let mut s = first_status().lock().unwrap().clone();
        let first = items(&s, Some(&found(true, false)), "Mac");
        assert_eq!(acts(&first), [Act::Pair, Act::Remove, Act::Quit], "no address before the AI can answer");
        assert_eq!(first[0].text, "Once this is done, you copy the address for your programs here.");
        s.state = State::TooSmall("This Mac needs 16 GB".into());
        assert_eq!(acts(&items(&s, None, "Mac")), [Act::Remove, Act::Quit]);
        s.state = State::Pairing { code: "ABCD".into(), url: "https://a.example/x".into() };
        assert_eq!(acts(&items(&s, None, "Mac"))[0], Act::Approve);

        s.state = State::Ready;
        s.models = vec!["m".into()];
        assert_eq!(acts(&items(&s, None, "Mac")), [Act::AddressOn, Act::Pair, Act::Remove, Act::Quit]);
        s.sites = vec![SiteStatus { id: "1".into(), base: "https://a.example".into(), name: None, trouble: "cannot be reached".into(), address: ProgramAddress::OnItsPage }];
        s.extras = vec![Extra { model: "m".into(), label: "Muse".into(), about: String::new(), download_gb: 9, state: ExtraState::Available }];
        let on = items(&s, Some(&found(true, false)), "Mac");
        assert_eq!(
            acts(&on),
            [
                Act::Copy,
                Act::NewAddress,
                Act::AddressOff,
                Act::Open("1".into()),
                Act::Leave("1".into()),
                Act::Pair,
                Act::InstallExtra("m".into()),
                Act::Remove,
                Act::Quit
            ]
        );
        assert_eq!((on[1].text.as_str(), on[1].note.as_str()), ("https://a.example", "cannot be reached"));
        s.sites[0].trouble.clear();
        assert_eq!(items(&s, None, "Mac")[1].note, FROM_ANYWHERE, "and what it is good for once nothing is wrong");
        s.sites.push(s.sites[0].clone());
        let notes: Vec<String> = items(&s, None, "Mac")[1..3].iter().map(|i| i.note.clone()).collect();
        assert_eq!(notes, [FROM_ANYWHERE, ""], "said once");
        s.sites.pop();
        s.models.clear();
        assert_eq!(items(&s, None, "Mac")[0].note, "", "not before the AI can answer");
        assert!(site_question(true, "PC").contains("this PC") && !site_question(false, "PC").contains("getjoinery"));
    }

    #[test]
    fn a_sites_address_comes_first_and_the_one_at_home_is_the_alternate() {
        let mut s = first_status().lock().unwrap().clone();
        s.models = vec!["m".into()];
        let known = |base: &str| ProgramAddress::Known(Given::new(base, "jm-name-SECRET"));
        let site = |id: &str, base: &str, address| SiteStatus { id: id.into(), base: base.into(), name: None, trouble: String::new(), address };
        let long = format!("https://{}.example", "a-long-name.".repeat(9).trim_end_matches('.'));
        s.sites = vec![site("1", "https://old.example", ProgramAddress::OnItsPage), site("2", "https://a.example", known("https://a.example")), site("3", &long, known(&long))];
        let home = found(true, false);
        let all = items(&s, Some(&home), "Mac");
        let line = |i: usize| (all[i].text.as_str(), all[i].note.as_str());
        assert_eq!(line(0), ("https://a.example/joinery_ai/use/••••••••/v1", "For any program that lets you add your own AI. Works at home and away."));
        assert_eq!(acts(&all[..1]), [Act::CopySite("2".into()), Act::NewSiteAddress("2".into()), Act::Leave("2".into())]);
        assert_eq!(line(1), (format!("{long}/joinery_ai/use/••••••••/v1").as_str(), ""), "whole, however long, and what it is for is said once");
        assert_eq!(line(2), ("http://192.168.1.167:11441/••••••••/v1", "Alternate, home network only."));
        assert_eq!(line(3), ("https://old.example", FROM_ANYWHERE));
        assert!(!format!("{all:?} {s:?}").contains("SECRET"), "nor does what is printed of the status hold the password");

        let alternate = |address: Option<Result<Address, String>>| items(&s, address.as_ref(), "PC").remove(2);
        assert_eq!(alternate(Some(found(false, false))).note, "Alternate, for programs on this PC only.");
        assert_eq!(alternate(Some(found(true, true))).note, "This PC has a new network address. Copy it into your programs again.");
        assert_eq!(acts(&[alternate(None)]), [Act::AddressOn]);
        assert!(alternate(Some(Err("the port is taken".into()))).text.starts_with("The address for your home network does not work"));

        s.sites.remove(0);
        s.sites[0].trouble = "cannot be reached: no answer".into();
        let away = items(&s, Some(&home), "Mac").remove(0);
        assert_eq!((away.text.as_str(), away.note.as_str()), ("https://a.example/joinery_ai/use/••••••••/v1", "cannot be reached: no answer"), "it stays where it is");
        s.models.clear();
        assert_eq!(items(&s, Some(&home), "Mac").iter().filter(|i| i.text.contains("••")).count(), 0, "none before the AI can answer");
    }

    #[test]
    fn a_site_without_an_address_says_why_and_offers_to_get_one() {
        let mut s = first_status().lock().unwrap().clone();
        s.models = vec!["m".into()];
        let mut entry = |address, trouble: &str| {
            s.sites = vec![SiteStatus { id: "1".into(), base: "https://a.example".into(), name: None, trouble: trouble.into(), address }];
            let item = items(&s, None, "Mac").remove(1);
            assert_eq!(item.text, "https://a.example");
            (item.note.clone(), acts(&[item]))
        };
        let leave = || Act::Leave("1".into());
        assert_eq!(entry(ProgramAddress::None, ""), (String::new(), vec![leave()]), "it is on its way");
        assert_eq!(entry(ProgramAddress::Gone { why: "It was ended.".into(), live: false }, ""), ("It was ended.".into(), vec![Act::NewSiteAddress("1".into()), leave()]));
        assert_eq!(entry(ProgramAddress::OnItsPage, "cannot be reached"), ("cannot be reached".into(), vec![Act::Open("1".into()), leave()]));
    }

    #[test]
    fn it_says_who_searches_the_web_and_offers_a_site_before_a_key() {
        let mut s = first_status().lock().unwrap().clone();
        s.search = Some(Searching::default());
        assert!(!items(&s, None, "Mac").iter().any(|i| i.text.contains("the web")), "not before the AI can answer");
        s.models = vec!["m".into()];
        let base = || Some("https://a.example".to_string());
        let mut entry = |site, key, could, too_old| {
            s.search = Some(Searching { site, key, could, too_old, away: None });
            let item = items(&s, None, "Mac").remove(1);
            (item.text.clone(), item.note.clone(), acts(&[item]))
        };
        let row = |text: &str, note: &str, acts: Vec<Act>| (text.to_string(), note.to_string(), acts);
        let (yet, at) = ("Programs cannot search the web yet.", Act::SearchSite("https://a.example".into()));
        assert_eq!(entry(None, false, None, None), row(yet, SEARCHES_GO, vec![Act::Pair, Act::SearchKey]));
        assert_eq!(entry(None, false, base(), None), row(yet, SEARCHES_GO, vec![at.clone(), Act::SearchKey]));
        assert_eq!(entry(None, false, None, base()), row(yet, "https://a.example cannot do this until it is updated.", vec![Act::SearchKey]));
        let through = "Programs search the web through https://a.example.";
        assert_eq!(entry(base(), false, None, None), row(through, "", vec![at.clone()]));
        assert_eq!(entry(base(), true, None, None), row(through, "Your Brave key is used when the site cannot.", vec![at, Act::SearchKeyRemove]));
        assert_eq!(entry(None, true, base(), None), row("Programs search the web with your Brave key.", "", vec![Act::SearchKeyRemove]));
        s.search = Some(Searching { away: base(), could: base(), ..Searching::default() });
        let away = items(&s, None, "Mac").remove(1);
        assert_eq!((away.text.as_str(), away.note.as_str()), (through, "It cannot be reached now, so they cannot search."), "it is set up");
        assert_eq!(acts(&[away]), [Act::SearchSite("https://a.example".into()), Act::SearchKey]);
        s.search = Some(Searching { away: base(), key: true, ..Searching::default() });
        assert_eq!(items(&s, None, "Mac")[1].note, "https://a.example cannot be reached now.");
        s.search = None;
        assert!(!items(&s, None, "Mac").iter().any(|i| i.text.contains("the web")), "nor while it is not known");
    }

    #[test]
    fn the_address_says_where_it_works_and_never_shows_the_key() {
        let mut s = first_status().lock().unwrap().clone();
        s.models = vec!["m".into()];
        let item = |address| items(&s, Some(&address), "PC").remove(0);
        let home = item(found(true, false));
        assert_eq!((home.text.as_str(), home.note.as_str()), ("http://192.168.1.167:11441/••••••••/v1", "For any program that lets you add your own AI. Works on your home network."));
        assert_eq!(item(found(true, true)).note, "This PC has a new network address. Copy it into your programs again.");
        let beside = found(true, false).map(|a| Address { theirs: vec!["127.0.0.1:11441".into(), "192.168.1.167:11441".into()], ..a });
        assert_eq!(item(beside).note, "Not at 127.0.0.1:11441 and 192.168.1.167:11441: another program here answers there.");
        let here = item(found(false, false));
        assert_eq!(here.note, "For any program on this PC that lets you add your own AI.");
        assert_eq!(acts(&[here]), [Act::Copy, Act::AddressOn, Act::AddressOff]);
        let shut = item(Err("port 11441 could not be opened".into()));
        assert_eq!((shut.text.as_str(), acts(&[shut.clone()])), ("Other programs cannot use this AI: port 11441 could not be opened", vec![Act::AddressOff]));
        for address in [found(true, false), found(true, true), found(false, false)] {
            assert!(!format!("{:?}", items(&s, Some(&address), "PC")).contains("SECRET"));
        }
    }

    #[test]
    fn an_update_is_offered_above_the_rest_and_says_how_it_goes() {
        let mut s = first_status().lock().unwrap().clone();
        let mut item = |what, state, computer| {
            s.updates = vec![Offer { what, version: "0.40.26".into(), have: "0.40.21".into(), size: 1_812_044_673, state }];
            (items(&s, None, computer).remove(0), offers_update(&s), updates_line(&s).unwrap())
        };
        let (offer, sign, line) = item(What::Ollama, OfferState::Offered, "PC");
        assert_eq!((offer.text.as_str(), offer.note.as_str()), ("Ollama 0.40.26 is ready. You have 0.40.21.", "The program that runs your AI. 1.8 GB to download."));
        assert_eq!(acts(&[offer]), [Act::Update(What::Ollama, "0.40.26".into()), Act::PutOff(What::Ollama)]);
        assert_eq!((sign, line.as_str()), (true, "Update of Ollama to 0.40.26: ready"));
        assert!(item(What::App, OfferState::Offered, "Mac").0.note.contains("your password"));
        assert!(!item(What::App, OfferState::Offered, "PC").0.note.contains("password"));
        assert!(item(What::Ollama, OfferState::Downloading(100), "PC").0.text.ends_with("checking it"));
        for state in [OfferState::Downloading(63), OfferState::Starting, OfferState::Waiting, OfferState::Installing] {
            let (going, sign, _) = item(What::Ollama, state, "Mac");
            assert!(going.text.starts_with("Updating Ollama: ") && going.buttons.is_empty() && !sign, "{going:?}");
        }
        let (failed, ..) = item(What::App, OfferState::Failed("no room".into()), "PC");
        assert_eq!((failed.text.as_str(), failed.note.as_str(), failed.buttons.len()), ("Joinery Local AI 0.40.26 could not be installed", "no room", 2));
        let (undone, ..) = item(What::Ollama, OfferState::Undone("it stopped".into()), "Mac");
        assert_eq!((undone.text.as_str(), acts(&[undone.clone()])), ("Ollama 0.40.26 did not work here, so 0.40.21 stays in use.", vec![Act::PutOff(What::Ollama)]));
        s.updates.clear();
        s.app_unchecked = true;
        assert!(items(&s, None, "Mac")[0].text.contains("getjoinery.com") && updates_line(&s).is_none());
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
        assert_eq!(said(State::TooSmall("This PC needs 16 GB".into())), "This computer cannot run this AI. This PC needs 16 GB");
        assert_eq!(said(State::Problem("https://a.example: it is down".into())), "Needs your attention. https://a.example: it is down");
        assert_eq!(said(State::Preparing { percent: 5, detail: "Starting".into() }), "Getting ready. Starting (5%)");
    }

    #[test]
    fn it_opens_by_itself_only_when_somebody_has_to_act() {
        assert!(waits_for_a_person(&State::Problem(WAITS_FOR_SIGN_INS.into())));
        assert!(!waits_for_a_person(&State::Problem("the site is down".into())));
        assert!(!waits_for_a_person(&State::Ready));
    }
}
