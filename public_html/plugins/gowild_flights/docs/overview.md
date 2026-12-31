# GoWild Flights

A list of Frontier GoWild fares out of one home airport or two, for the owner's own use: every destination for the next 24 hours, and international ones for the next ten days. A second page searches any flight Frontier sells. It is an extension of Persona Browser, whose Mac opens the pages.

## Using it

**GoWild list**, under **GoWild Flights** in the admin menu (`/plugins/gowild_flights/admin/admin_gowild_flights`), shows every fare found that has not left yet, by destination, cheapest first, with the seats left where Frontier says and when it was checked. A flight's link opens that search on Frontier's site, where it is booked. The page reads stored rows only.

**Home airports.** The plugin's settings (**Change the home airports** on the page, or Plugin Settings) name the home airport, Philadelphia unless changed, and an alternate one, which may be blank. The choices are the airports in the United States, Puerto Rico and the U.S. Virgin Islands that Frontier flies from. With two, the page lists both together, each row saying which airport it leaves from, and has a tab for each alone. A new airport's list starts at the next check and fills up over a few hours; the list of one taken off is deleted.

**Hide flights over ($)**, at the top, leaves out every flight that costs more, out and back, and says how many it hid. The amount is a setting (`gowild_flights_max_price`, whole dollars), so it stays until it is changed; **Show all** clears it. It hides only: every fare is still read and stored.

**Find flights back**, under a destination, looks for GoWild flights from it to the airport the flights out left from, and opens that destination's page, which lists each flight out with the flights back that go with it: the ones that leave after it lands and, for a domestic trip, within 24 hours of setting out. The days looked at run from the first day with a flight out to tomorrow (domestic) or ten days from today (international). The page fills in as the answers come, 15 seconds apart. What was found is kept for a day; **Look again** reads it afresh.

## Searching any flight

**GoWild Search**, beside it in the menu and on a tab at the top of the list (`/plugins/gowild_flights/admin/admin_gowild_search`), makes one search of Frontier's site, with the options its own form has:

- round trip or one way, in dollars or miles;
- from any of its airports, to any it sells flights to from there;
- the day to leave and to return;
- up to nine adults and children under 15, with each child's age, and a lap infant under 2 for each adult, with theirs;
- a promo code. Frontier's answer does not say whether a code counted, so compare with a search without it.

The answer takes a few seconds and lists every flight each way, in Frontier's order, with the GoWild fare and the seats left where it gives them, and the Basic, Economy, Premium and Business fares, each with its Discount Den price. By miles, it gives each fare's miles and the taxes on top. Prices are for one person, one way. **Open this search on Frontier to book** opens the same search there.

A search is kept nowhere, takes no notice of **Hide flights over ($)**, and does not wait for the checking or stop it: the Mac opens one page at a time, so the two take turns. If Frontier turns a search away, the page says so and does not try again.

## Putting it on a site

The plugin is built for one site: its manifest's `audience` names jeremytunnell.com, so no other site's Marketplace lists it (the site named by the `root_node` setting lists everything), and every upgrade of that site brings its newest version. Install it from the Marketplace, then **Activate** it on the Plugins page, which also starts the task. It needs Persona Browser 0.8.8 or later, with the Mac's address and token in its settings.

## How it works

- **A read every 15 seconds at the most.** The scheduled task `CheckGowildFlights` runs on every cron pass and makes that minute's reads, up to four; it ends early when nothing is due, and after a read that did not work. Each read is one step of `GowildSweep`, which reads whatever is most overdue: the list of airports and destinations (daily), a domestic destination for today or tomorrow (every hour), an international one for today to ten days ahead (every 6 hours), or an international schedule (weekly), whose no-flight days are never read. That is about three reads a minute for one large airport. Two can ask for more than the four a minute there are: the most overdue still goes first, so each fare gets somewhat older before it is read again. Flights back are read only when asked for, once for each asking, ahead of everything else.
- **Frontier's site** is described in `GowildFrontier` alone: three addresses on `booking.flyfrontier.com`, the options a search takes, how to read each answer, and the airports' time zones, which Frontier does not give.
- **The Mac** opens each address in its Google Chrome, signed in to nothing, through `PersonaBrowserClient::read_page()` and the service's `POST /read`. The service opens only the hosts its `config.json` lists: `"pageHosts": ["booking.flyfrontier.com"]`.
- **Rows:** `gwa_gowild_airports`, every airport on Frontier's list with where it is sold to, which the search form and the home airport settings choose from. `gwd_gowild_destinations`, one per route (`gwd_code`, such as `PHL-ATL`), and `gwc_gowild_checks`, one per destination and day. A new read replaces the day's flights, and a day's row is deleted when the day is over. The flights back are on the same row (`gwc_back_*`), and what was asked for is on the destination's (`gwd_back_*`).

## When it stops

The task switches itself off, with the reason on the page and a **Start again** button, when:

- Frontier turns the reader away (a bot check, or status 401, 403 or 429). It does not try to get past one.
- five reads in a row bring nothing usable, which is what a change to Frontier's pages looks like.

A Mac that does not answer stops nothing: the next run asks again.

Frontier's terms of use forbid automated reading of its site. The task and the search never sign in and never book.

## Tests

`gowild_flights_reader` (the addresses and the three answers, from saved samples), `gowild_flights_sweep` (what is read when, storing, stopping, the list's page) and `gowild_flights_search` (the search page's options, and what it says when it cannot search).
