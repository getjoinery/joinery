# Testing

The platform's tests share one harness library, one discovery runner, and one
web dashboard. Every test declares a small metadata header that says what it
touches and where it may run; the runner reads that header to decide what to
execute, and both the CLI and the dashboard consume the same result contract.

## The two axes: tier and env

Every test declares a **tier** (blast radius — what it touches) and an **env**
(where it is allowed to run). They are separate on purpose.

**tier** — drives which batch a test runs in:

| tier | meaning |
|---|---|
| `safe` | Pure, mocked, or rolled back. No persistent side effects. |
| `db` | Writes the dev database and self-cleans. |
| `test-db` | Runs against the copied **test** database (`DbConnector::set_test_mode()`). |
| `live` | Real external effects — sends mail, hits a storage bucket, uses Stripe test keys, drives a remote host. |
| `deploy` | Runs on a **deployed node** after an upgrade swap, with a rollback hanging on the result. Reads only, and assumes no repository. |

**env** — where a test may execute:

| env | meaning |
|---|---|
| `any` | Read-only or pure; safe even on production. |
| `prod-verify` | Mutative but deliberately prod-runnable and self-cleaning — its job is to verify the production environment itself (real deliverability sends, a bucket round-trip, the inbound loopback). Never part of a batch run. |
| `dev-only` | Writes fixtures, trips rate limits, uses the test database, or uses Stripe test keys. Hard-blocked when the `debug` setting is off. |

Enforcement is two-layer: the runner reads the header and refuses to spawn a
`dev-only` test when `debug` is off, and the harness re-checks at runtime, so
invoking a test directly by path offers no bypass. A missing or unparseable
`env` fails closed to `dev-only`.

## The metadata header

Every runnable test (`.php` or a `.sh` gate) carries a header comment. It is
read **without executing the file**, so the runner can enforce tiers before
running anything:

```php
/** @joinery-test
 * name: cloud_offload_engine
 * tier: safe            # safe | db | test-db | live
 * env: dev-only         # any | prod-verify | dev-only
 * needs: []             # e.g. [stripe-test-keys, macmini, mailgun, b2, rust, curl, chrome, test-cloud, agent-source, installed-site, site-data]
 * covers: []            # optional repo-relative globs the suite reaches WITHOUT loading
 * timeout: 180          # optional wall-clock cap in seconds (default 180, max 1800; 5400 for a live suite)
 * parallel: true        # optional, safe tier only: runs beside other suites
 * alone: true           # optional: runs last, with nothing else of its run beside it
 * slow: true            # optional: takes over 10 s, so most scoped runs leave it out
 */
```

`slow: true` is for a suite that takes longer than ten seconds. See [Everyday and
slow suites](#everyday-and-slow-suites) for when it runs and what its `covers:` must name.

`parallel: true` puts a safe-tier suite in a pool that runs three at a time.
The pool's PHP suites run first and the serial batch starts when the last of
them has ended; its shell gates then run beside the serial batch, those with the
longest `timeout:` first. Gates that need `rust` share one build folder, so only
one of them runs at a time (`HARNESS_ONE_AT_A_TIME_NEEDS` in
`tests/lib/batches.php`). Declare it only for a suite that shares nothing
written: no database writes (not even rolled-back ones), no site settings, no
mail, no fixed file paths (temp names carry `getmypid()` or random bytes), no
servers or ports, and no assertion on a machine-wide quantity such as free disk
space. A shell gate that declares it works in a `mktemp` folder with stand-ins
for the programs it would call, and does not walk the live `public_html/`, where
a database suite may be putting a fixture plugin. Most of that is enforced. A
parallel suite's database session is read-only (the harness sets it for PHP, the
runner's `PGOPTIONS` for a shell gate), so a write fails on the spot, and the
harness skips the shared mail and fixture cleanup passes. The runner fails any
suite outside the safe tier that declares it. `harness_contract` reads every
parallel shell gate and fails one that walks the live tree, uses the real
database, stops programs by name, or builds with cargo without needing `rust`. `--serial` and `--only` run parallel suites serially.

`alone: true` holds a suite back until the pool, the serial batch and the
test-db lane have all ended, then runs it alone in its own run. Declare it on a
suite that would otherwise be in the lane or the pool and that writes a fixture
into the real `plugins/` or `theme/` folder: a suite that discovers plugins would
judge the fixture as if it were ours. Declare it too on one that takes gigabytes of memory, as
`undefined_variables` does.
`harness_contract` fails a suite that needs the line and lacks it. It says
nothing about another session's run: a run of ten suites or fewer takes no gate
lock and can be beside this one.

**The plugins of the test database.** The test database is one for every copy of the tree, and
a fixture plugin's folder is only in the copy that made it, so a sync from another copy would
mark that plugin as gone. Suites that use `PluginManager`, `ThemeManager` or the feature moves on the
test database, or write a plugin's or theme's row there themselves, therefore take turns, whichever copy or session they run from and also when
started by hand: they call `harness_hold_test_plugins()` (`tests/lib/test_plugins.php`) before
`harness_test_mode()`. One that has to wait names the suite it waits for. The wait is not part of its
time, nor of its `timeout:`; after ten minutes it fails, naming the holder. `harness_contract` fails a suite that
does not take its turn.

**Walking folders.** Some suites put a plugin or theme folder into the tree while
they run. A suite that can run beside one walks folders with `tree_walk($dir)`
(`tests/lib/tree_walk.php`): it passes over a folder that goes before it is opened, and
leaves out other suites' throwaway plugins and themes. `harness_contract` fails a
serial or `test-db` suite that builds a `RecursiveDirectoryIterator` itself. A
`parallel: true` PHP suite may, since the pool ends before any of those folders is made.

Set `timeout:` only when a suite genuinely needs longer than the 180-second
default — a multi-minute build gate or a live third-party flow. The runner kills
a test that exceeds its cap and marks it failed.

A header line the runner cannot read (`timout: 300`, `timeout = 300`) is passed over, and the lines
below it still count. `harness_contract` fails a header that has one, so leave an empty line
between the header and any text of your own.

A file that looks like a test (`*_test.php`, `test_*.php`, or a `*_gate.sh`) but
has no header is listed as **undeclared** in the runner's summary — never
silently skipped.

## Running tests

From the command line:

```bash
php tests/run.php              # the safe tier
php tests/run.php db           # safe + db + test-db — the pre-deploy gate
php tests/run.php test-db      # only the test-database suites
php tests/run.php live         # only live tests (never implied)
php tests/run.php deploy       # does the deployed code run here — what upgrade.php runs
php tests/run.php --changed         # only the suites the edited files can reach
php tests/run.php db --changed      # the same narrowing, over the db gate
php tests/run.php db --changed=origin/main  # edited + everything different from a ref
php tests/run.php db --filter=api   # narrow by name or path substring
php tests/run.php db --serial       # disable the test-db lane overlap (fully serial)
php tests/run.php --only=tests/unit/dns_resolver_test.php  # one exact test by repo-relative path
php tests/run.php db --timeout=30   # override every test's declared wall-clock cap (seconds)
php tests/run.php --list       # list discovered tests, run nothing
php tests/run.php --json       # emit the aggregate JSON contract (for CI)
php tests/run.php db --fresh   # run every selected suite; borrow no earlier result
php tests/run.php db --copy --slow-weekly  # the pre-publish gate: a slow suite's pass of the last seven days stands while it holds
php tests/run.php db --mine --slow  # with the slow suites the change can reach
php tests/run.php db --files=includes/Foo.php,tests/unit/foo_test.php  # the last commit plus these files only
php tests/run.php db --copy=HEAD    # everything, on the last commit with nobody's edits
php tests/run.php db --no-wait # exit 3 at once if another run holds the gate or the test database
php tests/run.php --help       # the usage text; runs nothing
```

An option the runner does not declare is refused with the usage text and exit
2, never ignored: a misspelled `--onyl=` must not quietly run the whole safe
tier in place of the one test that was meant. `--only` takes one path; a comma
list matches nothing and the run says so.

`safe`, `db` and `test-db` are cumulative, so `php tests/run.php db` is the
pre-deploy gate and covers the model CRUD suite. `live` runs only when named and
never pulls in the others — it has real external effects, so it is always an
explicit choice. Each test runs in its own subprocess, so a fatal in one file
cannot take down the run. The runner exits non-zero if any test failed — it is
the CI entry point.

When a run selects both `test-db` suites and anything else, the `test-db`
suites run as one serial lane alongside the main batch, hiding their wall clock
inside it. The overlap is safe because those suites write only to the copied
test database — every write goes through `DbConnector::set_test_mode()`, and
`harness_finish()` fails any `test-db`-tier suite whose process never entered
test mode, so the isolation is enforced rather than assumed. The suites stay
serial *within* the lane (they share the copy). A suite of another tier that
switches to the copy (`harness_test_mode()`) runs once the lane has ended. Lane
results carry a `[test-db]` tag in the output, and a lane failure — including a crash of the
lane worker — fails the gate. `--serial` forces the fully serial order, for
debugging or as a fallback.

Every PHP suite shares one compile cache (`{site root}/cache/tests/opcache`),
checked against each file's modification time on every include. Temp
directories and the site's `cache/` are excluded, because suites write PHP
there and rewrite it within the same second. The `deploy` tier does not use it.
A process a suite starts for itself uses the same cache when its command begins
with `harness_child_php()` (`tests/lib/page.php`) in place of `PHP_BINARY`; a
page rendered that way takes a third less time.

A suite's database sessions do not wait for the disk at each commit
(`synchronous_commit=off`, given through `PGOPTIONS`, so what the suite starts
has it too). Every other session sees the commit at once. A suite run by hand
waits, and so takes longer than the runner says.

### `--changed`: run what the change can reach

`--changed` narrows a run to the suites that can actually be affected by what
is edited (`git status`: staged, unstaged, and untracked; `--changed=<ref>`
adds everything different from the ref). It never changes what the full gate
means — `php tests/run.php db` with no flags remains the complete pre-publish
gate.

**How a suite's reach is known.** A PHP suite reaches code by loading it, so
its result contract carries the repo files its process included (`files` in
the JSON contract). Every run folds those into the coverage map at
`{site root}/cache/test_coverage_map.json`, so the map is never older than
the last time each suite ran, and a full run refreshes all of it. A non-PHP
repo file the suite's own source names as a string literal — a script it
hands to node, a manifest or fixture it reads — is in `files` too
(`harness_named_repo_files()`: the literal is tried against `public_html/`,
the site root and the suite's directory, and counts when such a file
exists). Files a suite reaches any other way — a path it builds at run time,
a PHP script it runs in another process, the code a shell gate builds — are
declared in its header as `covers:` globs (`**` crosses directories, `*`
stays within one segment). A glob is written from the site root
(`maintenance_scripts/...`, `public_html/includes/X.php`) or from
`public_html/` (`includes/X.php`); the parser settles which by where its
fixed part exists (`harness_covers_resolve()`), and
`tests/unit/covers_globs_resolve_test.php` fails a path that exists in
neither. A suite that walks folders (`tree_walk()`, `RecursiveDirectoryIterator`) finds its
files at run time: unless its `covers:` names a folder with a `**` glob,
discovery counts the whole of `public_html/` as covered
(`harness_covers_with_walk()`). One that lists a folder with `glob()` names it
in `covers:`, and `tests/unit/test_covers_declared_test.php` fails one that does
not. A shell gate reaches what its `covers:` says and every file its code calls
by name (`coverage_gate_names()`), but for `public_html/VERSION`: that one, and a file
that only another script reads for it, has to be in `covers:`. A shell gate without `covers:` is never reused, and
`--changed` selects it on every change.

**Finer reach: the functions a suite ran.** Where the PHP extension xhprof is
loaded (on dev, for the command line only: Ubuntu ships no xhprof package
for PHP 8.5, so it is built from PECL — `pecl download xhprof`, then
`phpize8.5 && ./configure && make` in its `extension/` folder — copied into
`php-config8.5 --extension-dir` and enabled with `phpenmod -v 8.5 -s cli
xhprof`; a PHP minor upgrade needs a rebuild. Nothing installs it elsewhere,
and a box without it is simply file level), the runner starts each
PHP suite with `tests/lib/function_trace.php` prepended
(`-d auto_prepend_file`), which turns on xhprof's function trace before the
suite's first line. The contract then also carries `functions`: every
repository function and method the process ran. The runner stores each
distinct list once, under `{site root}/cache/test_fnsets/<id>.json`; a result
and a coverage map entry carry only its id (`functions_set`). The trace costs
a small suite about 5-10% and a long one nothing measurable.

**Selection rules.** A suite in the requested batch runs when any of these
holds, and the summary names which:

- the map has no entry for it — unknown means run, never skip;
- its own file changed, or a fixture it reads (see below);
- a changed file is in its recorded `files` or matches its `covers`;
- it drives the web server (`needs: [dev-web]`, or its last run requested a
  page from this site through `harness_request()`, which the result records as
  `web`) and a core directory
  (`includes/`, `data/`, `logic/`, `views/`, `adm/`, `api/`, `ajax/`,
  `theme/`, `serve.php`) or its own plugin (but for its `.md` files) changed — Apache-side reach is not
  in the process's include list. Where a private copy's own server answered it (see
  below), what its pages ran is in its recorded `files` and `functions`, and a changed PHP
  file selects it only through those;
- it drives the web server, and a file changed that a page may read without loading it: one
  that is not PHP, one that came or went, or an admin page whose `@joinery-admin` line changed.
  Anywhere under `public_html/` but in `docs/`, `specs/` and `tests/`.

**A comment-only edit runs the same code.** A changed PHP file whose tokens,
minus comments and whitespace, are the same as before (against `HEAD`, and
against the ref too under `--changed=<ref>`) selects nothing through the code
that loads or runs it: a suite's recorded `files`, the web-server rule, and
the harness rule below all pass over it, and it is not listed as uncovered.
An admin page's `@joinery-admin` line is not prose: the site reads it to decide who may open the page.
A comment still selects where its text is the subject — the suite's own file (the
`@joinery-test` header is a comment), a fixture, a `covers:` glob. Only PHP
counts; a comment in any other file may be what something reads. The summary
names such files on a line under `Changed:`, and the JSON `selection` lists
them as `comment_only`. A `Cargo.lock` counts the same way when it differs only in the
version of a crate of our own: every release raises those, and the locked dependencies are
what a build could differ by.

**An edit inside function bodies reaches only the suites that ran them.**
When a changed PHP file differs only inside the bodies of its functions and
methods, a suite that loaded it is selected only if its function set holds
one of the changed functions, and the reason says which (`runs
sessioncontrol::check_permission (public_html/includes/SessionControl.php)`).
Every other kind of change selects every suite that loaded the file, as
above: anything outside a body (top-level code, class headers, constants,
properties, attributes, closures at file scope), a global function added,
removed or renamed, a method added or removed (code probes for optional
methods by name — `method_exists($profile, 'backupRow')` — so a method
appearing or disappearing can change a suite that never ran one of that
name), and a method's signature changed (an override that no longer matches
breaks its class at load time). A suite with no function set — untraced, or
its set pruned — is file level. Names compare in lower case without their
namespace; a trait's methods, and those of an anonymous class at file scope,
compare by method name alone, since the trace reports them under the class
that uses them. A closure belongs to the function whose body holds it.

**What a change to the tests' own machinery selects.** Three files run the
whole batch, because every result hangs on them and no suite's reach can show
it: `tests/lib/launch.php` (how a suite is started and its result read),
`tests/lib/function_trace.php` (started before its first line) and
`tests/lib/batches.php` (who runs beside whom). Everything else selects like any
other file:

- `tests/lib/harness.php` is in every PHP suite's recorded reach. An edit inside
  its functions selects the suites that ran them, any other edit every PHP
  suite. No shell gate loads it.
- The rest of the runner (`tests/run.php`, and `coverage.php`, `discovery.php`
  and `gate.php` under `tests/lib/`) decides which suites run and what is
  printed, and selects the suites that load it or name it in `covers:`.
- Any other file under `tests/lib/`, a fixture library or the HTTP or logic
  helpers, selects the suites that load it.
- A fixture (any `fixtures/` folder under a `tests/`) selects the suites that read it, which
  nothing records, so it is read from the test code (`coverage_fixture_readers()`): a suite
  whose own text, or a test file it loads or runs, writes a path to it. The path's literal
  start is what counts (`fixtures/mail_` stands for every fixture whose name begins so). Text
  that says `fixtures/` without a name reads any fixture of its own area, or any shared one
  (`tests/fixtures/`). `harness_contract` fails a fixture under `tests/` nobody is known to read.

**What a change to the agent selects.** The agent is a repository of its own, so no
file list here shows a change to it. The runner names its source by the files as they
stand (`gate_agent_id()`, uncommitted edits included) and keeps with each suite that
reads it which one it last passed on. On any other, `--changed` and `--mine` select
that suite, and no earlier pass is borrowed. A suite reads it when its text names it
(`JOINERY_AGENT_SOURCE`, `AgentDistPublisher::sourcePath()`), a test file it loads
does, or its process ran the code that finds it (`coverage_reads_agent()`): nothing is
declared.

A stale or missing map can only widen a run, never wrongly narrow it. Of the suites selected,
the slow ones the change does not name are then left out, and the output names them
([Everyday and slow suites](#everyday-and-slow-suites)).

**What the output says.** The summary states how many changed files selected
how many suites and why each ran; the aggregate JSON carries the same as
`selection`. Changed code files that *no suite in the estate* reaches are
listed as uncovered — a coverage gap named at the moment someone is looking
(markdown, `specs/` and `docs/` are never listed). A `--changed` run that
selects nothing exits 0: a docs-only change is legitimately green.

`--changed` refuses the `live` and `deploy` tiers (real effects and deployed
nodes are never silently narrowed; `--mine`, `--files` and `--copy` refuse them too), refuses `--only` (which already names its
test), and refuses to run without git and a repository.

### `--mine`, `--files` and `--copy`: a run in a folder of its own

Several sessions edit one working tree. A run there tests everybody's unfinished
edits, and a file saved while it runs changes what the later suites test. Three
options run the suites in a private copy instead (`tests/lib/private_copy.php`):

- **`--mine`** tests the last commit plus the files this session changed, with the
  suites those files can reach (it implies `--changed`). It is the working loop:
  `php tests/run.php --mine`, and `php tests/run.php db --mine` before a commit.
- **`--files=PATH,PATH`** does the same with only the files it names, whoever changed them:
  for a commit whose files are known; a folder stands for the changed files in it. It prints
  the files the log calls yours and the list leaves out.
- **`--copy`** tests the whole tree exactly as it stands when the run starts, and
  **`--copy=HEAD`** the last commit alone.

*Whose files.* `work --mine` answers from the edit log, where a hook writes which
session changed which file: an edit, or a shell command that took under a minute
and named the file, counts as the session's own; a command that only ran while the
file changed is weaker. A session is known by its name, so it keeps its files after
`/clear`. The run prints what is not clear-cut, and what it leaves out though a command
of yours ran as it changed. A file two
sessions edited is tested whole, with both edits. A file the log cannot place is
taken as yours, because leaving out your own change would pass a test that never
saw it. A file nobody logged is left out; `--mine=PATH,PATH` adds files by name,
and is the whole list for an assistant without the log.

*What the copy is.* A git clone under `~/.joinery-tests/<session>/` that shares
the repository's objects: its HEAD is the real HEAD and its uncommitted files are the
ones under test, so selection, tree id and reuse work in it unchanged. It takes about
two seconds to make or bring up to date, keeps its compiled code between runs, and is
removed after a week unused. It reads the site's own settings, databases, uploaded files,
`vendor/`, and the built binaries and release files beside the code. The Rust sync engine
it compiles for itself, so its first run of those gates takes minutes longer. The agent's source,
a repository of its own, is taken as the site is: as it stands for `--copy`, at its last
commit for `--mine` and `--files`, where `JOINERY_AGENT_SOURCE=~/joinery-agent`
tests its uncommitted files. To work in a copy by hand, put a file named `KEEP` beside its site folder: no run then resets or removes it.

*What stays shared.* The gate, its records and the coverage map are the real tree's,
so runs still take turns. A copy borrows any run's results, but only another copy borrows
its own: it lacks some files git ignores, and a suite that skips a check there has not
checked it in the real tree. A suite that tests the installed site says so with
`needs: [installed-site]`. It runs from the shared tree and its line
says `[shared tree]`: such suites test everybody's edits, and their results are never
borrowed.

*A web server of its own.* A suite that asks the site for a page is answered by a server the
run starts for its copy (`tests/lib/private_web.php`): this machine's Apache and PHP-FPM, as
the account running the tests, on a loopback port, with the routing of the installer's own virtual
host. `harness_request()` changes only the address it connects to, so the URL, the host name
and https are the site's. Ask for pages through it: a client of a suite's own reaches the
real site, so a suite that says `needs: [dev-web]` and asks the copy's server for nothing fails. Every request notes the files it loaded, the functions it ran and the file its address names, and
they join the suite's reach, and with them what the server itself is made of, so its pass is borrowed like any
other. A request that died, or that Apache answered without PHP, makes that reach incomplete. The server uses the site's database, logs to the copy's
`logs/error.log` (a PHP warning there fails the run) and ends with the run, however that ends.
On a machine without Apache or PHP-FPM the run says so and these suites run from the shared tree.

Two things need the real site and say `needs: [installed-site]`: a program with a client of its
own, and a sandboxed plugin's requests, which core sends to this machine's port 443
(`SandboxRelay::loopback()`).

*A database for each worker.* In a copy, the serial suites that can do without the
site's rows run three at a time, each worker on a database of its own
(`tests/lib/worker_databases.php`): the structure of the site's database with its
small reference tables and no content, as the test database is. They are made at
the start of each run that has twelve or more such suites. Two suites there cannot
meet in a table, a setting or a count, whatever their code does. The copy's settings
file names the database to every process a suite starts; nothing in the site's code
knows about it. Each worker database hands out ids of a range of its own and has its
own upload folders: code that removes files no row names would otherwise remove the
site's.
These stay in the serial batch, on the site's database:

- a suite that asks for a page (the copy's server is on that database) or needs the installed site;
- one that switches to the test database itself (`harness_test_mode()`);
- a shell gate that is not `parallel: true`;
- one that is about rows this site has, which says so with `needs: [site-data]`. Most
  suites that should say it and do not fail every time, on an empty table. One that
  only checks less there would pass, so each pass is compared with the fullest one the
  same test file has had on the site's database. One that falls short runs again there
  at the end, that result counts, and the summary names the suite.

A suite makes the rows it needs, so few should ever say it. Other files are shared by
the suites of one run: work in a scratch directory named for the process. A process a
suite starts must be given the suite's environment (`getenv()`, never `$_ENV`, which
PHP leaves empty here): in a copy, one that is not told its database stops with an
error. By hand in a copy, set `JOINERY_TEST_DBNAME` to the site's database.

`--mine` and `--files` refuse `--changed`, `--only` and each other, which choose the suites or the files another way.

### One run at a time: the gate

Several agents share one box, and each runs the gate before checking in. A
gate is a serial batch, a three-wide pool beside it, the test-database lane and
whatever a suite compiles, so two of them at once is more than the box carries: the box
stops answering, and the overlap is also where most flaky reds come from
(two runs sharing one database and one tree). So the box runs one at a time.

A run selecting more than ten suites takes an exclusive lock on
`{site root}/cache/tests/gate.lock` before its first suite and holds it until
its last result is in. A second such run prints who holds the gate and how
far along it is, then a progress line every thirty seconds, and starts the
moment the lock frees. If the tree was edited during the wait, it chooses its
suites again and records the tree it then finds:

```
Gate held by public-html-41 (pid 3408152): db --changed, 212/711 suites done, 0 failed, held 4m10s. Waiting (340 suites to run, more than the cutoff of 10)...
  still waiting (0m30s): db --changed, 260/711 suites done, 0 failed, held 4m40s
Gate acquired after 6m02s.
```

The kernel owns the lock, so a killed runner frees it at once and nothing
needs cleaning up. `gate.holder.json` beside the lock names the holder — pid,
tier, arguments, and the Claude session it runs under, resolved to the name
the `work` launcher gave it — and is believed only while the lock is held.
`--no-wait` exits with code 3 instead of waiting, for the gate or for [the test
database](#the-test-database), for a caller that would rather come back later.

What does not queue:

- **A run of ten suites or fewer** — a `--only`, a narrow `--filter`, a
  `--changed` that reaches little. It runs at once, beside whatever holds the
  gate, so the working loop never waits behind a full run. The cutoff
  is `GATE_QUEUE_CUTOFF` in `tests/lib/gate.php`.
- **The `deploy` tier**, which runs once on a node after an upgrade swap with
  a rollback hanging on the result.
- **Dashboard runs**, which are one suite per request and so always below
  the cutoff. The dashboard shows the holder line while a gate runs.

Every run that executes suites raises its own nice value to 10, and every
suite subprocess, the lane worker and any compiler they start inherit it, so
the sessions on the box win the CPU and the gate takes what is left. Postgres
is untouched.

A test of the runner spawns runners while the real gate is held:
`JOINERY_GATE_DIR` relocates the lock and the run records, and
`JOINERY_GATE_CUTOFF` lowers the cutoff so a one-suite run exercises the
wait. Both are read only when the `debug` setting is on.

### Variables that may be unset

PHP warns about a variable read before it was set only when the path that
skips the assignment runs, so a site meets it long after the edit, and
`validate_php_file.php` checks names, not paths. The safe suite
`undefined_variables` (`tests/unit/undefined_variables_test.php`) runs Psalm
over every PHP file `git status` lists as edited or new, under `public_html/`
and `maintenance_scripts/` (not tests, vendored code or specs), and fails on
each read of a variable that may never have been set: one set in only one
branch of an `if`, or only inside a loop. Its `covers:` is every
PHP file, so any PHP edit runs it under `--changed`, and a run with nothing
edited checks nothing.

What it reports, and what it leaves out, is in
`tests/lib/undefined_variables.php`: includes Psalm cannot resolve
(`PathHelper::getIncludePath(...)`) are blanked line for line in the copy it
analyzes, since Psalm otherwise stops checking variables after the first one;
superglobals are not reported. Neither are the names a page is given by what
includes it: `$is_valid_page` and `$params` from the router, and a component
template's (`undefvar_given()` lists them). A page that reads any other name it
never sets is reported, though the router may happen to hold one of that name
(`$settings`): set it in the page. A file in an `includes/` folder is part of
some page, so a name it never sets is not reported there. A name assigned on only some
paths is reported wherever it is read. A file that is included with variables
already in scope says which, in one docblock of `@var` lines at its top
(`includes/setup_steps/encryption_key.php`), and a helper that always exits or
throws is declared `: never`, so the code after a call to it is not read as
reachable. `api/apiv1.php` is given to Psalm so `api_error()` is known to never
return.

Psalm keeps what it learned of each file until the file's text changes, but
starts from nothing when its settings change or it is started from another
folder. So the check copies the class folders (`includes/`, `data/`, every
plugin's) and the edited files, each at its own path, to one place in
`~/.cache/joinery_undefined_variables`, starts Psalm there, and names the edited
files on its command line. Every session's private copy is checked in that same
place, one at a time, so a run reads again only the files that differ. Psalm
checks nothing inside the second class of a name and does not say so, so a class
exists once in that copy: a checked class whose name another file uses too (each
theme's `PublicPage`) is renamed there. It is as silent about a trait that no
checked class uses, so an edited trait gets a class there that uses it. The
suite plants five reads on every run: one in a plain file, one in a trait, one
in a class of `includes/` that another class file loads by path, one in a class
whose name `includes/` has too, and one whose answer hangs on a class that
changes every time, which fails if Psalm goes by what it remembered of that
class. Past 2 GB (`UNDEFVAR_CACHE_LIMIT_BYTES`) what Psalm keeps is cleared.

A Psalm run and its workers may hold
5 GB together (`UNDEFVAR_MEMORY_LIMIT`): one that goes over is killed, and the
suite fails saying so, where without a limit it could run the whole machine out
of memory. The limit comes from the user's own systemd manager; a user without
one (the web server's) runs Psalm unlimited, and the suite says it skipped that
check. Psalm is a developer tool, not part of
the platform: `needs: [psalm]` finds it at `$JOINERY_PSALM` or under
`~/tools/psalm`, and a box without it skips the suite.

### Run records and reuse

Every run but a `deploy` one leaves a record under `{site root}/cache/tests/runs/`: `{run_id}.json`
written at the start (tier, arguments, holder, the **tree id**) and
`{run_id}.jsonl`, one result per line as it lands (which is what a waiting
runner reads for the holder's progress). The tree id is the git tree of the
working tree as it stood when the run started — every tracked and untracked,
non-ignored file under the repository root — made with `git add -A` into a
temporary copy of the index and `git write-tree`, so the shared index and
every prepared-commit index stay untouched. Records are kept for 48 hours.

Each result also says whether its **reach is complete**: the files the
suite's process loaded (the same list the coverage map records) plus its
`covers` globs are a complete statement of what the result depends on. That
is true of a PHP suite that reported its files and of a shell gate with a
`covers`, whose code is read for the files it names. It is false for a crash or timeout, for a
suite with `needs: [dev-web]` or a result marked `web` (Apache-side reach is
not in its include list) unless a private copy's own server answered it (`web_traced`),
and for `live`, `prod-verify` and `deploy` suites, which are never reused.

A run then **borrows** a suite's result from a record instead of running it
when all of these hold:

1. the recorded reach is complete and the result is a pass. A fail is never
   borrowed: a red suite is re-proven on the current tree, which is also what
   lets a rerun alone tell a flaky suite from a broken one. A skip, crash or
   timeout is never borrowed either. Nor is a pass older than a fail, crash or
   timeout on code that is the same to the suite;
2. nothing in that reach differs between the record's tree and this run's —
   one `git diff-tree` per record answers it for every suite at once, and the
   decision is the `--changed` selection applied to that diff, so the two can
   never disagree about what a change reaches (comment-only and
   function-level PHP differences included);
3. the record's debug environment matches, and so does the software the suites run on: the
   installed versions of PHP, PostgreSQL and Apache (`gate_software_id()`).

The newest valid record wins. A borrowed result counts in the totals exactly
as a fresh one, is marked on its line and in the JSON contract
(`reused_from`: run id, start time, holder), and the summary says how many
came from where:

```
  PASS booking_flow                 61/61       8104ms  plugins/bookings/tests/booking_flow_test.php  [reused: 2026-10-14T18:40Z by public-html-41 (pid 3408152)]
...
Reused: 379 of 711 results from 6 earlier runs (20261014T185421Z-3408152, 20261014T192432Z-3718766, ...); 332 run now
Not borrowed: 332: loads public_html/plugins/server_manager/data/managed_nodes_class.php
Run record: 20261014T192632Z-3720986 (held the gate, waited 1m26s)
```

The `Not borrowed` line says what blocked reuse, most suites first, in the
words the `--changed` selection uses. The example is a real run: one data
class edited by another session between the two runs, and every suite that
boots the model layer loads every data class, so a data class change
invalidates most of the estate — for reuse exactly as for `--changed`.

A run that waited for the gate decides reuse again once it holds it, so
everything the previous holder completed is on offer. A borrowed result does
not touch the coverage map — the map already holds that reach from the run
that produced it — and a record holds only what its own run ran, so a borrow
always points at the run that produced the result.

A result's function set travels with it: a borrowed result is spared by an
edit inside function bodies exactly as `--changed` would spare the suite.
A record is kept 48 hours, and after that its slow suites' results for eight days. Sets that
neither the coverage map nor those results name are pruned after 48 hours; a record whose set
is gone is file level.

What reuse does not know: it knows what a suite loaded and ran, not what the
database held, what a setting was, or what another process wrote while the
suite ran. That is the assumption `--changed` already makes when it skips a
suite, and a result that was wrong for one of those reasons stays wrong when
borrowed. So the runs that prove a whole tree borrow little or nothing:

- `--fresh` looks at no record;
- `--slow-weekly` runs every everyday suite, and a slow one unless a pass of it from the
  last seven days still holds by the rules above and skipped no check the suite once ran. Each slow suite so runs at least once a week,
  whatever changed. **The pre-publish gate is `php tests/run.php db --copy --slow-weekly`**, and the
  night run borrows by the same rule: the tree tested is the one shipped, on the box, now,
  and an edit made while the gate runs is not in it.

Reuse of everything is for the working loop and the pre-checkin gate, where the question is
"did my change break something".

### Everyday and slow suites

What makes the tests take long is minutes, not the number of suites: some sixty long ones
hold about two thirds of the work. So a suite is one of two kinds (`tests/lib/everyday.php`):

- an **everyday** suite runs whenever a change can reach it;
- a **slow** one says `slow: true` in its header. It runs in a run of a whole tier (the night
  run, the run before a publish), when a run names it (`--only`, `--filter`, `--slow`), and when
  the change is to its own file or to something its `covers:` names directly. Every other
  `--changed` or `--mine` run leaves it out, and prints which it left. It also names each changed
  file that only those suites open or run (*Not tested by this run*): a green run says nothing about
  one. A suite that only reads the text of all the source does not count as testing a file.

*Named directly* is one file (`maintenance_scripts/install_tools/install.sh`), one whole folder
(`sync/jd-core/**`), or the files of one folder whose names begin alike
(`public_html/includes/Sandbox*.php`). A pattern that picks files out of folders (`views/*.php`) is not, and neither is
a folder everything is in (`public_html/**`). Such a glob still selects an everyday suite. A slow
suite names at least one file or folder: what a person changing it would expect to be tested.
`harness_contract` fails one that does not.

**Two limits**, both in `tests/lib/everyday.php`:

| | limit | a `--changed` or `--mine` run fails when |
|---|---|---|
| one everyday suite | 10 s | a suite whose own file the change touches takes longer |
| all of them together | 30 minutes of test work | they take longer, and the change brings in more test time than it takes out |

So while the total is over 30 minutes, a new test goes in only with as much taken out: remove one,
merge two, make one quicker, or mark one slow that takes over ten seconds. A run of a whole tier prints
where both stand and fails for neither, since neither the night run nor a publish can shorten a test.

*Where the times come from.* The coverage map keeps each suite's last five passes on this machine. A
busy machine makes a time longer and nothing makes one shorter, so a suite's time is the quickest of
them, and with fewer than three passes it is over its limit only at twice that. The total adds up the
same quickest passes: it moves when tests are added, removed or changed, not with what else the
machine was doing, and it is less than a run on a busy machine takes. A pass that skipped more than the
suite must is not counted. A scoped run borrows no pass over 10 s of a suite
the change touches, so a time taken on a busy machine is cleared by running again. A suite whose file is
only renamed is neither brought in nor taken out.

*A suite that takes longer and cannot be slow* is listed in `EVERYDAY_LONG` with the reason.
`undefined_variables` is one: it reads the files being edited, so on a commit it has nothing to read.

*A feature that is off by default is tested when its own code changes.* The suites of sandboxed plugins
are slow whatever they take (`EVERYDAY_SET_ASIDE`): a change to the sandbox's code runs them, and so do
the whole-tier runs. The rules the rest of the platform must keep for it, such as `sandbox_models`, are
everyday suites. The disk encryption of a host's data root is offered to nobody, and its
checks (`joinery_data_root_encryption`) say `needs: [data-root-encryption]`: met where the setting
`data_root_encryption_offered` is on, and by a run that names the suite with `--only`.

**The night run.** `maintenance_scripts/dev_tools/nightly_tests.sh`, from the crontab of the
account that owns the development tree, runs `db --copy=HEAD --slow-weekly`: every everyday suite on
the last commit, and every slow one without a pass of the last seven days that still holds. Its line
in the log says how many of those stood. What failed goes to `logs/nightly_tests.log` and to a card on the work
board, "Night test run failed", which gets a note each night it goes on and closes itself
after a night that passes. Every scoped run then names the suites that already failed there, so a
session can tell its own break from one that landed before it.
It also runs `local_ai_versions.sh`, which compares the Ollama and the Splash that the Local AI app
installs with the newest published ones and keeps a card on the work board while either is newer.

A night passes only when everything was tested. It fails for a suite that did not run because
something this machine has was missing, one that checked nothing, and one that skipped a check the
same test file once ran. `EVERYDAY_NIGHT_WITHOUT` lists the suites that never run fully there, with why,
and `EVERYDAY_NIGHT_NEEDS` the needs that hang on another machine, an outside account, root or a feature
the platform does not offer. The few
suites about the installed site run in the shared tree, unfinished edits included, and the report says so.

### `deploy` is not a development tier

`safe`, `db` and `test-db` all run in a checkout, and their tests are entitled
to assert things about one: that every first-party plugin is present, that the
components manifest matches the repository, that `maintenance_scripts` has the
layout the installer expects. That is what `env: any` has always meant in
practice — safe on any *development* environment.

A deployed site is not a checkout. It carries the plugins it uses and no others,
keeps its own themes, and has no repository around it. Eleven `safe` suites fail
on a production node for reasons that say nothing about the release, so `safe`
must never be pointed at one — `upgrade.php` did that once and rolled back a
perfectly good deploy on getjoinery.

`deploy` is the tier that may run there. It pulls in nothing and nothing pulls it
in. Four rules for anything added to it:

- **Assume no repository** — not the plugin set, not the theme set, not a git
  checkout, not a sibling directory.
- **Reads only.** It runs on production, after a swap, with a rollback on the
  result.
- **An unreachable dependency is a SKIP, not a failure.** Reverting a working
  release because a socket would not open is the worse error.
- **It is core's, in `tests/`.** A deploy run looks in no plugin's `tests/`: what
  a plugin folder holds on a site may be the site's own.

**Only `deploy` may run as root.** The development tiers prove things about
installers and sysadmin tools by running them inside sandboxes — a stubbed
`systemctl` on `PATH`, a temp directory standing in for `/etc`, an installer
expected to stop at its own root check. Those sandboxes hold only for an
unprivileged user; root walks through every one of them and the test performs
the real operation on the machine running the suite. `tests/run.php` refuses any
tier other than `deploy` when its effective user is root, and says so. Run the
development tiers as the site's user.

**A `deploy` run leaves the site's `cache/` alone.** `cache/` is the web user's,
and the run is root's: it keeps no run record, tidies no old one, and neither
reads nor writes the coverage map (`$keeps` in `tests/run.php`).

**A root runner starts each suite as the web user.** A suite loads the site,
and with it every active plugin's start-up file; root runs no plugin code. So
under a root run (an upgrade, a publish) the runner stays root and each suite
is started as `www-data` with none of root's environment
(`DeploymentHelper::asWebUser()`). A suite that does root's own work declares
`needs: [root]`: it runs as root under a root runner and is a reported SKIP
under any other. Only a suite in core's `tests/` may. `tests/security/read_only_tree_gate.sh` is the one such suite.
Where the switch to the web user cannot be made, the suite fails and says why;
it is never run as root in its place.

See [Deploy and Upgrade](deploy_and_upgrade.md#the-deploy-tier) for what it
currently checks.

### What each tier costs

The working loop is a scoped run: `php tests/run.php --mine` executes only
the safe suites the edited files can reach — typically seconds. Pre-checkin,
`php tests/run.php db --mine` does the same over the full gate's batch, without most
slow suites. The complete gate, `php tests/run.php db --copy --slow-weekly`, is the pre-publish proof:
some 1,340 suites in roughly 20 minutes on the dev box. Four fifths of them are done
in the first six minutes; the rest of the time is the long shell gates, nearly all of them
slow suites, and those with a pass of the week that holds take no time. Without `--copy` the database
suites run one after another, and it takes longer.
With neither `--fresh` nor `--slow-weekly` a run borrows whatever earlier results still hold, so a full
`db` run takes anywhere from seconds to that, depending on how widely loaded
the edited files are.

Most suites are cheap: half finish in under a second. The expensive
ones are expensive for a legible reason — they drive a real subsystem end to
end rather than a unit of one:

| test | tier | ~time | what it drives |
|---|---|---|---|
| `sync_sim` | safe | 11 min | a real `cargo test` of the sync simulator and soak rig |
| `site_refresh` | safe | 5 min | a site container's operating system replaced, every step and every way back |
| `host_housekeeping` | safe | 4 min | the host's nightly upkeep script, end to end |
| `models_crud` | test-db | 60 s | CRUD against every data class in the platform |
| `restore_roundtrip` | db | 33 s | five real PostgreSQL dump/restore round trips |
| `plugin_sync` | db | 16 s | a full `PluginManager::sync()` over every active plugin, twice (the idempotence check) |

`php tests/run.php --list` says which are slow. Adding a small test costs the gate almost
nothing. Adding a suite that boots a subsystem costs seconds out of the everyday budget, or makes it
a slow one.

Those are the costs of running a suite. A pre-checkin gate pays them only for
the suites whose reach differs from a recorded run (see [Run records and
reuse](#run-records-and-reuse)); two sessions whose trees differ in files most
suites never load share most of one run between them.

Within each lane the runner executes tests one at a time. Most of the `db`
gate's wall clock is spent waiting on the database rather than on CPU, so its
duration is closer to the sum of its parts than to the work it does.

The `test-db` suites declare `needs: [test-db]`, and the runner probes the
connection itself rather than trusting the setting. An install without the
database copy skips them with a named reason instead of failing the gate; see
[The test database](#the-test-database).

A run that matches **zero** declared tests exits non-zero (code 2) with an
explicit message, rather than reporting a hollow green — a `--filter`/`--only`
typo or an empty tier is almost always a mistake, and the gate must not pass on
nothing.

An unrecognized or mistyped `tier:` in a header resolves to `live`, not `safe`:
`safe` runs on every `php tests/run.php`, so defaulting an unknown tier there
would be fail-open (a `tier: Live` typo could fire a real-effect suite in the
pre-deploy gate). `live` never runs unless named, so the typo fails safe — the
test simply does not run until its header is corrected. `env` fails closed the
same way, defaulting to `dev-only`.

A test's `needs` are enforced: before running, the runner probes each declared
dependency (`macmini`, `node`, `rust`, `curl`, `chrome`, `psalm`, `data-root-encryption`, `stripe-test-keys`, `mailgun`, `b2`, `root`, …). An unmet
need makes the test a reported **SKIP** with its reason — never a silent pass and
never a hard failure — so a box without the dependency stays green honestly. An
unrecognized need name is treated as met (it never blindly skips).

### Live gates that need a rig, and why they fail rather than skip

A `live` gate never runs unless it is named, so it is entitled to assume that
somebody who named it meant to run it. Several therefore need configuration —
credentials, a host, a rig — and the rule for all of them is the same: **a
missing rig is a failure that names what to set, not a skip.** A gate that passed
because it was never configured is the silent success these gates exist to catch.

`needs:` is different, and is enforced by the runner rather than the gate: an
absent toolchain or an unreachable machine is a reported SKIP with its reason.
The distinction is between "this box cannot run it" (skip) and "this box could
run it and nobody said against what" (fail).

`tests/functional/sync/sync_soak_gate.sh` is the current example. It wants
`JD_SOAK_SERVER`, `JD_SOAK_ACCOUNT` and `JD_SOAK_PASSWORD`, refuses a server that
looks like dev, builds the workspace, links two devices, runs a real
storm-and-settle cycle against two real daemons, and checks that the actors
actually worked and that a daemon was actually killed before it believes the six
assertions that follow. See
[Drive Sync § The soak environment](drive_sync.md#the-soak-environment).

Any single test also runs on its own and prints a human summary, or emits the
contract with `--json`:

```bash
php tests/unit/dns_resolver_test.php
php tests/unit/dns_resolver_test.php --json
```

### The dashboard

`/tests/` (superadmin, permission 10) lists every discovered test grouped by
tier with its env and `needs`, plus per-tier "Run all" controls, and names the
run holding the gate while one is running. Runs execute
through the `tests_run` API action, which spawns the runner with `--json`;
page JS calls `/api/v1` with the browser-session credential, and the action
takes no API key. On production
(`debug` off) `dev-only` tests render locked; `live` and `prod-verify` tests
require a confirm naming the side effect before they run.

On a server whose PHP service is fenced (`PhpSandbox::fenced()`) the page lists
the tests and shows no Run buttons: the runner starts browsers and other
programs and writes outside PHP's own folders, which a fenced service may not.
The page names the terminal command, and the `tests_run` action refuses.

Every run goes on in the background on the server: `tests_run` answers with a
run id at once, and the page asks `tests_run_result` for the outcome every two
seconds, so a suite of any length runs from the page and no request is held
open past a proxy's timeout. A run's output is kept in `cache/tests_runs/` for a
day; a run whose runner is killed before it finishes is reported as stopped.
Each click starts a run that outlives its request, so several can run at once:
only the runner's gate lock (runs of more than ten suites) holds one back.
"Run all" runs a tier's tests one at a time, client-side, rendering each result
as it lands. It runs exactly the tests the section shows (the CLI keeps
cumulative safe+db semantics; the dashboard does not).

## Writing a test

Require the shared harness, declare the header, build sections of assertions,
and finish. The harness bootstraps PathHelper, Globalvars, SessionControl,
DbConnector, and LibraryFunctions for you.

```php
<?php
/** @joinery-test
 * name: my_feature
 * tier: db
 * env: dev-only
 * needs: []
 */
require_once(__DIR__ . '/../lib/harness.php');   // path is relative to your test
harness_boot();

section('Creation');
$user = make_user('MyFeature');                  // auto-cleaned at finish
check($user->key > 0, 'user was created');
ok('email is set', $user->get('usr_email') !== ''); // label-first alias

section('Behaviour');
harness_set_setting_mem('some_flag', '1');       // in-memory only, auto-restored
check(do_the_thing() === 'expected', 'thing does the thing');

harness_finish();                                 // MUST be last — prints/emits + exits
```

The assertion surface:

- `check($condition, $label, $detail = '')` — condition-first.
- `ok($label, $condition, $detail = '')` — label-first alias (same recorder).
- `section($title)` — group the checks that follow.
- `harness_skip($label, $detail = '')` — a skipped check (e.g. an unmet `needs`). The runner's line for the test shows it, `125/125 (1 skipped)`, so a proof that did not run is visible without reading the totals.

Fixtures and teardown (all LIFO, run automatically at finish or on crash):

- `make_user($suffix, $permission = 0)` — a test user, registered for cleanup.
  The generated email carries a per-run random token, so leftovers from a
  killed run can never collide with the next run's same-suffix fixture. Every
  call is a new user: a suffix used before in the run gets a numbered address
  (`harnesstest_<suffix>_2_<token>@…`), since no two accounts may share one.
- `harness_fixture_email($label)` — the address a fixture should use when it
  needs a real, deliverable one. Use it instead of writing an address by hand:
  the shared shape is what stops a leftover from colliding with the next run,
  and what lets teardown recognise the mail that address received.
- `harness_fixture_name($label)` — the name of a standalone fixture row,
  `HarnessTest <label> [<run token>]`, 23 characters longer than its label (an
  API key's name holds 32, so its label has 9 at most). The token is what tells
  another run that the row is in use while this one lives.
- `harness_unique_png()` — a valid 1x1 PNG whose bytes no other file on the
  box shares. Stored files are deduplicated by content, so a fixed picture
  lands on whatever blob already holds it, which on a database restored from
  another machine may sit in a bucket this box cannot reach. Use it for any
  picture a test stores and reads back.
- `make_machine_key($user_id, $name, $permission = 4)` — an API key.
- `harness_register_row($table, $pkey_col, $id)` / `harness_register_user($user)`
  / `harness_register_key_id($id)`.
- `harness_delete_users($where, $params)` — delete the users a WHERE clause on
  `usr_users` names, each through the model, so what they own goes by the
  deletion rules. A test never deletes a user with raw SQL; `test_user_deletes`
  fails one that does, apart from the two suites that prove what the database
  does with a raw delete.
- `harness_defer(callable)` — any custom teardown.

A teardown step that cannot remove what it made fails the suite: the step
prints its WARNING, and `harness_finish()` adds the failed check "every fixture
this test made was removed", naming up to five of them. Suite output is not
kept after a gate run, and a leaked row would otherwise surface only as some
other suite failing later. A user that cannot be removed for good but can be
soft-deleted is the one exception: it is said, not failed.

Register every row a test creates — or register a parent whose declared
DB-level foreign keys (`foreign_key` in the field spec, see
[Deletion System](deletion_system.md)) cascade to the children. Never assume a
cascade that is not declared. The `referential_integrity` test (tier `safe`)
fails the gate whenever a run leaves orphan rows, stray `harnesstest_%` users,
or a serial sequence behind its table's `MAX(pkey)` — a leak surfaces in the
very next run with the table named, not later as flakiness in another suite.

A run killed outright (SIGKILL — a timed-out suite past its grace period, an
interrupted gate) never reaches teardown, so its fixtures strand. The harness
collects those itself: `harness_cleanup_stale_fixtures()` runs at every
db-tier suite's boot and judges each fixture row by the run whose token its
address or name carries. A dead run's row goes at once and a live run's is never
touched; a row that carries no token, or one this box has no lock file for, goes
once it is older than two hours — no live run can own it, since no suite
outlives its timeout cap (30 minutes, 90 for a `live` suite). It deletes
through the models so cascades hold. Debug-gated, so it never runs on
production. It also removes what a killed sandbox suite left: the
tables, delete rules and registry row of a plugin named `hts...`, and a
`plugins/hts*` folder with no `plugin.json` that is older than two hours, unless
another run holds that name. A plugin name that starts with `hts` or `sbx` belongs
to the tests; never give one to a real plugin. The `referential_integrity` gate
itself stays read-only.

A run says it is alive in two places: a lock file under this tree's
`cache/tests/live/`, and an advisory lock in the database
(`harness_live_runs()`), which runs from every copy of the tree see. A run that
has ended in another copy is one this copy cannot call dead, so its rows go by
age.

Its sibling `tables_without_model` (tier `safe`) fails the gate when a live
table is declared by no model and is not on its short list of tables that
stay outside on purpose (reference data, one recovery artifact), each with
its reason. A table no model declares lives outside `update_database`, the
deletion engine and the validator — a new one is a decision: give it a model
(`docs/example_class.php`), or list it there with why.

The `referential_integrity` gate also names surviving rows in the fixture
families that label themselves, passing over those of a run still alive.
Name any standalone fixture with `harness_fixture_name()` in the table's name
column, and a suite that forgets to register it fails itself: `harness_finish()`
looks for rows still named for its own run after the teardown, and adds them to
the failed check with their table and name. The next suite's boot removes them. Where the value cannot hold a
space, the label is a prefix instead: mailbox domains start `harnesstest-`
(`ied_domain`), mailbox aliases and IMAP account usernames start `harnesstest_`
(`iea_alias`, `iia_username`). The families are one list,
`harness_named_fixture_families()` in `tests/lib/harness.php`, which both the
gate and the boot-time reclaim read. A table goes on it the first time a suite
names a fixture there: the gate scans the suites for columns given a
`harness_fixture_name()` or `'HarnessTest` value and fails on one the list does
not cover, since a killed run's rows in
such a table would never be reclaimed. The list is in reclaim order, a row
before whatever it points at (a node before its host and backup target, backup
history before its target), and the mailbox families come before the users,
because a fixture user who is the sole member of a protected mailbox cannot be
deleted while that mailbox stands — the alias goes first and cascades its
grants and feeds. A table with no creation column (`pro_products`,
`eml_emails`) cannot be aged, so the reclaim takes a row there that names no
known run only while no other run is alive. A
fixture reachable from a registered parent needs no name.

A `HarnessTest` node is also invisible to the scheduled passes that run on the
same database while a suite does: the incident pass
(`IncidentReconciler::full_pass_nodes()`) and the uptime and status-refresh
pass (`RunNodeUptimeChecks::watched_nodes()`) leave it alone, so no superadmin
is told about a suite's node and no job is queued for one that the suite then
deletes. A suite that wants either pass over its nodes calls it with them.

### A stand-in models what a real machine runs

A gate that stubs a system tool (`pgrep`, `systemctl`, `apt-get`, `docker`) answers as a stock Ubuntu machine would, never as an empty one. A stubbed process table holds what every machine runs: `systemd`, `cron`, the agent, and on Ubuntu `unattended-upgrade-shutdown --wait-for-signal`, whose process name is cut to `unattended-upgr`, the same as `unattended-upgrade`'s. A stub of an engine refuses what the real one refuses: Docker takes one capability per `--cap-add`, where Podman also takes a comma list. A stub that answers "nothing is running" or takes every argument proves only that the script agrees with the stub.

That is not enough for a script the agent runs as root. An agent word that is new or changed runs once on a real test server before the release ships it (`php maintenance_scripts/dev_tools/test_server.php create`, Ubuntu as the fleet runs it). The live-tier test `plugins/server_manager/tests/agent_live_proofs_live_test.php` does the run: it builds the agent being prepared with a key made for the run, makes a test server, installs and joins the agent, runs each changed word a bare machine can prove (or those `LIVE_PROOF_WORDS` names), and records each that passes in `plugins/server_manager/agent_live_proofs.json`, noting the agent version and the script's hash it ran with; then it removes the server, its node and the key. `plugins/server_manager/tests/agent_live_proofs_site_live_test.php` does the same for the words a site runs (`apply_update`, `upgrade_preflight`, `site_log`): it installs the newest published release on a test server, upgrades it through the agent onto a candidate built from this tree, and reads the upgraded site's access log. A word that needs the publishing box is recorded by hand after its run with `php maintenance_scripts/dev_tools/record_live_proof.php WORD --where=... --what=...`. `record_live_proof.php list` says which changed words lack one (`AgentLiveProofs`). A publish is not held on it.

Site copy has one live test of its own, `plugins/server_manager/tests/site_copy_live_test.php`, run by name after copy code changes and before the release that carries them (`php tests/run.php live --only=plugins/server_manager/tests/site_copy_live_test.php`, about 35 minutes, under its 90-minute cap). It runs on this management node's own code: a source installed on a test server at the oldest release this node serves that a copy accepts, named in the Cloudflare test zone with its records proxied, its recovery key a key made for the run (opened only in the test's own process), its first backup taken; then a copy onto a Linode made here in the test account, the source's export approved once it names the copy's own key; the way back at ready; and the switch-over by the proxy, its seeds, probes and security checked against the source's, kept. The zone's token is read from the runner's `~/.config/joinery-test/cloudflare_test_token`; without it the test makes nothing and skips. Its nodes are marked test builds, so the test cloud's cleanup takes them with their servers if a run is killed before its teardown, and the next run removes a killed run's zone records. `SITE_COPY_LIVE_RELEASE` installs the source at another release this node serves; `SITE_COPY_LIVE_KEEP_ON_FAILURE=1` keeps a failed run's servers to look at.

### Scratch directories

A suite writes its fixtures into `harness_scratch_dir('label')`, this run's own
folder under `{site root}/cache/tests/label/`, removed when the run ends. That
folder is in the site's data set, which root's permission sweep hands to
`www-data` at 0770 every minute on a box with the host converger. A fixture
whose owner or modes the code under test reads or sets (a copy given the
owner of the tree it copies, a mode check) uses `harness_owned_scratch_dir('label')`
instead: the same per-run lifecycle under the system temp directory
(`<tmp>/joinery-tests-<uid>/label/`, 0700), which the permission sweep does not
touch. The temp directory may be memory and is aged by systemd-tmpfiles, so it
holds small fixtures for one run, not large ones. Its top folder is used only
when it is a real directory this user owns with no group or other access.

### A test never changes the real repository

A suite that exercises git makes its own throwaway repositories under the
temp directory (`sys_get_temp_dir()`, never `cache/tests/`, which sits inside
the checkout) and commits, pushes and rewrites remotes there. The real
checkout is guarded two ways (`tests/lib/repo_guard.php`):

- **Refused.** `harness_boot()` and `tests/run.php` mark every test process
  with `JOINERY_TEST_RUN` and the suite's name in `JOINERY_TEST_SUITE`, and
  install two git hooks in the real repository. `reference-transaction`
  refuses a marked process moving a branch, a tag or `HEAD` (a fetch's
  remote-tracking refs pass); `pre-push` refuses its push. Each refusal is
  logged with the suite's name in `.git/joinery-test-refusals.log`. Nothing
  else is affected: an unmarked process, and every throwaway repository,
  has no such hook to meet.
- **Compared.** What a hook cannot see is snapshotted when a suite boots and
  compared in `harness_finish()`: `.git/config` and `config.worktree`, the
  shared index (it stays empty; commits are prepared in private indexes), and
  the refusal log. The runner does the same around its whole pass, which
  covers the shell gates. A change fails the suite (the check *the real
  repository is as this test found it*) or the run (an entry named
  `repo_guard`), saying what changed and what to put back. A branch that
  moved while the hooks stood is someone's commit and is only noted
  (`Repository:` in the summary); with no hook standing it fails.

A machine whose site root is not a git checkout has nothing to guard.

### A test never asks root for anything

A suite runs as an account that can write root's request queue, and root carries
out what it finds there within the minute. `harness_boot()` closes both ways in:

- **A request of any kind** (`RootRequest::submit()`: a plugin removed, an upgrade
  started) lands in a folder of the run's own, `RootRequest::$queue_stand_in`,
  that nothing reads. It stays "queued". A suite that checks what was asked reads
  the request file from that folder.
- **A root helper call** (`RootRequest::helper()`) is answered "refused". A suite
  that needs an answer puts its own in `RootRequest::$helper_stand_in`.

Setting either to `null` is the real thing, for a suite that proves the queue's
own path against a scratch `RootState::$override`.

Both cover the suite's own PHP process only. A suite that drives the site over
HTTP, or starts a PHP program that does not call `harness_boot()`, reaches the
real queue from that other process: it must not trigger a page or command that
submits a request.

### Stand-in addresses are documentation addresses

A fixture that needs a machine's public address uses one from the ranges set
aside for examples: `192.0.2.x`, `198.51.100.x`, `203.0.113.x`, `2001:db8::`.
They reach no one, so a suite that ever connects to one harms nothing. The
platform's rule, `IpAddress::isPublic()`, calls them not public, so
`harness_boot()` sets `IpAddress::$test_documentation_is_public`: inside a suite
those four ranges, and no other, read as public. The switch is honoured on the
command line only. A suite that proves the address rule itself sets it to
`false` first. Never use a real network's address as a stand-in.

### Mail a run sends is cleaned up too

`harness_boot()` points sending at the local relay and redirects every recipient
to a test store alias, so a run never mails a person. That relay is a real mail
server, though, so those messages are really delivered and stored — addressed to
an address no alias claims, which means they sit in no mailbox and nobody ever
trashes them.

Cleanup therefore runs at **both ends of a run**, and needs to:

- **At teardown** — NULL-alias mail received since the run booted, addressed to
  the test store alias or to a `harness_fixture_email()` address carrying *this
  run's* token. It runs last, because delivery is asynchronous and every other
  teardown step is time the relay gets to hand over what the run sent.
- **At boot** — the same shapes, matching *any* fixture address, but only mail
  older than a 600-second floor. This is the pass that actually empties the box:
  teardown provably cannot finish the job, because a message the relay hands
  over after teardown is already too late, and one was measured doing exactly
  that. What a previous run sent has certainly landed by the time the next run
  starts.

The floor is what makes the boot pass safe. It matches addresses belonging to
other runs — that is the point — so it cannot use the run token to tell "an
earlier run's leftovers" from "a lane running right now". Age does that instead:
a suite asserting on mail it just sent does so within seconds.

Both passes only run when `debug` is on, in the `db` tier or above, and both
patterns are anchored to the fixture domain. That is deliberate and load-bearing
rather than belt-and-braces: `deploy`-tier tests declare `env: any` and run on
customer production nodes, `safe` promises no persistent side effects, and a
customer's own mail to an address that merely starts `harnesstest_` at their own
domain is not ours to delete.

Anything still missed is caught by `mailbox_unmatched_retention_days`.

The fixture-address half exists for the `dev-web` suites: those make their
requests inside Apache, which reads the site's real email settings and sends for
real, so the redirect never applies to them. The recipient is still a fixture
address, and that is enough to recognise it.

The cleanup list lives only in the test's own memory, so it survives a failure,
an uncaught exception and a fatal error — all of which still run shutdown
functions — plus `SIGTERM` (the runner's `timeout`) and `SIGINT` (`Ctrl-C`),
both converted to `exit(1)` so teardown runs on the way out. Only `SIGKILL` and
the OOM killer can strand fixtures.

A test that dies of an uncaught throwable fails with one check, `test crashed
before harness_finish()`, whose detail names the throwable's class, message
and place, and the line of the test that led to it. The run record keeps it.

Settings and databases:

- `get_setting_raw($name)` / `set_setting_raw($name, $value)` — persisted DB settings.
- `harness_hold_task_passes()` — hold the box's own scheduled-task passes off
  for the rest of the test. The site's cron runs against the same database
  every minute and treats a fixture as real work (it runs a fixture task,
  advances a fixture site copy). A suite whose fixtures a scheduled task would
  act on calls this before it makes them; see
  [Scheduled Tasks](scheduled_tasks.md) § *A test holding passes off*.
- `harness_set_setting_mem($key, $value)` — override a setting in the Globalvars
  in-memory cache only, restored at teardown. Never persisted. **A blank value
  does not override.** `Globalvars::get_setting()` treats an empty in-memory
  value as a cache miss and reads the database instead, so a setting cannot be
  switched off by blanking it — the live value silently wins and the test
  exercises the wrong branch. Use `'0'` where the setting is a flag; where the
  setting is free text whose emptiness means "off" (`anti_spam_answer`), read
  the live value and satisfy the check rather than trying to disable it.
- `harness_test_mode()` — switch to the copied test database and close it at
  teardown; use with tier `test-db`.
- `harness_on_database($test, $fn)` — run `$fn($link)` on the test database
  (`true`) or on the box's own (`false`) and put the link back. After the
  teardown the harness uses it to remove the mail a suite queued and to look
  for rows it forgot in each database the suite had open: a row named by
  `harness_fixture_name()` that is still there fails the suite, by name.

**`harness_finish()` is mandatory.** If the script ends without it — a fatal
error, an uncaught exception, an early `exit()` — the harness records a failing
check so a crash can never be misread as a pass. Do not scatter bare `exit()`
calls in a test body; return, or reach `harness_finish()`.

## Profiling a request

`maintenance_scripts/dev_tools/profile_request.php` replays one GET through
`serve.php` and reports what it cost: wall time, how many statements ran and
how long they took, how many of them read settings, the connection time, and
the number of files loaded.

```bash
php maintenance_scripts/dev_tools/profile_request.php /events            # anonymous
php maintenance_scripts/dev_tools/profile_request.php /admin/admin_users 1 10   # as user 1, level 10
DETAIL=15 php maintenance_scripts/dev_tools/profile_request.php '/admin/admin_user?usr_user_id=1' 1 10
```

`DETAIL=n` lists the n slowest statements grouped by their text, `FILES=1` the
files loaded, `SAMPLE=1` where the time went by sampling the call stack, and
`FRESH=1` empties its scratch page cache first. It keeps nothing: the page
cache is pointed at a scratch directory, and the request runs inside a
transaction that is rolled back. It runs only where the `debug` setting is on.

Statement counts and times are what a web request does. File-loading time is
higher than in a web worker with warm opcache, the command line starts no
session, and the connection time is reported beside the wall time, not in it.
To prove something about a real web session, serve `serve.php` from a local web
process as `tests/core/cached_page_no_database_test.php` does.

## Talking to the site over HTTP

`tests/lib/http.php` is the one HTTP client for tests — require it instead of the
harness (it pulls the harness in) whenever a test makes real requests. There is
no per-suite curl to copy, and nothing to configure: the base URL comes from the
`webDir` setting, and requests to that site are automatically pinned to the
machine's own origin IP so they bypass Cloudflare and keep a stable
`REMOTE_ADDR`. Every request carries `X-Joinery-Test: 1`, so an error it causes
is recorded but never reported to the upgrade source automatically
(see [Error Handling](error_handling.md) § Automatic reports).

```php
require_once(__DIR__ . '/../lib/http.php');
harness_boot();

$r = harness_request('POST', '/api/v1/action/foo', array(
    'headers' => harness_csrf_header($token),   // or key_headers(...) for API keys
    'body'    => array('a' => 1),               // arrays default to a JSON body
));
check($r['status'] === 200, 'foo ran', $r['raw']);
```

`harness_request($method, $url, $opts)` returns `status`, `body`/`raw`, `json`,
`headers` (array), `header_string`, `content_type`, `redirect_url`, and `error`.
`$url` is a path against the base URL, or a full absolute URL (signed links).
The options cover the whole surface: `encode` (`json`|`form`|`raw`|`multipart`),
`files` for multipart uploads, `jar` for a cookie session, `cookies` for extra
cookies, `follow` for redirects, `accept` (defaults to `application/json`, pass
`null` to omit), `timeout`, `insecure`, and `pin` to force origin pinning on/off.

`harness_requests($jobs, $width = 6)` sends many at once: `$jobs` maps a key of
yours to `array($method, $url, $opts)`, and the answers come back under the same
keys, each as `harness_request()` gives it. At most `$width` are in flight, and
two jobs with the same `jar` never are at once (a jar is a file each request
rewrites), so a suite that wants speed signs in several users and spreads its
requests across their jars.

For a browser (cookie) session rather than an API key:

- `harness_jar_new($prefix)` — a cookie jar file, deleted at teardown.
- `harness_web_login($jar, $email, $password)` — form-login and return the CSRF
  token from the resulting page, or `null` if login failed.
- `harness_jar_csrf($jar)` — the `joinery_api_csrf` cookie (present for anyone,
  anonymous included); `harness_meta_csrf($html)` reads the `joinery-api-csrf`
  meta tag instead (rendered only into a logged-in page). The two are not
  interchangeable — pick the one the endpoint expects.
- `harness_csrf_header($token)` — the `X-Joinery-Csrf` header a browser-session
  call must send.
- `harness_put_chunk($path, $key_headers, $content_range, $body)` — a raw-body
  chunk PUT for the upload transport.

A test may accept an optional `[base_url] [origin_ip]` on the command line; call
`harness_http_boot($argv)` before `harness_boot()` to honour it (runner flags
like `--json` are ignored). The REST API suites layer `api_test_boot()` /
`api_request()` / `key_headers()` on top of this in
`tests/functional/api/api_test_harness.php`.

## Calling a logic function directly

Admin and page logic is normally reached through `process_logic()`, which exits
on the post-save redirect — fatal to a test. `tests/lib/logic.php` calls the
logic function itself instead and hands back the `LogicResult`:

```php
require_once(__DIR__ . '/../lib/logic.php');

$result = harness_call_logic('logic/foo_logic.php', 'foo_logic',
    array('action' => 'add', 'name' => 'X'), 'POST');
check(!$result->error, 'save succeeded', (string)$result->error);
```

`harness_call_logic($path, $fn, $data, $method)` simulates the request method
(`REQUEST_METHOD`, `$_POST`/`$_GET`/`$_REQUEST`) and restores the superglobals
afterwards — `$method` matters: every save and every action is gated on a POST,
and `'GET'` tests what opening the page shows. It does **not**
throw on failure, so a test can assert on the result; `harness_call_logic_ok()`
is the variant that throws, for fixture-setup steps where a failure should stop
the run.

A call sent as `'GET'` is a page view as on the site: a write it makes is
refused unless the server started it
([Logic Architecture](logic_architecture.md#get-is-read-only-invariant-enforced-at-the-database-layer)).
For code under a page that no logic call reaches, `harness_page_view($f)` in the
same file runs `$f` under that rule and gives back what it returns.

The call runs as a web request for the model check: every save it makes is
asked against the session and refused below the model's level, as on the site
([Permissions](permissions.md#every-write-is-checked)). Outside a logic call,
any write a suite makes while a simulated person is signed in is checked the
same way (`harness_boot()` sets `Access::$check_cli_persons`); fixtures made
with no one signed in are not. A fixture a suite builds as one of its users
goes inside `SystemBase::server_initiated_write()` when no person's rule
should apply to it.

What a test file asks of a model directly (`$user->save()`, `make_user()`,
`User::CreateNew()`, `Conversation::add_message()`) is a fixture and is not
checked, whoever is signed in. So a suite proves a flow passes the check only
when it drives the flow through its logic (`harness_call_logic()`) or through a
service that is not a model; and a visitor's flow is checked only through
`harness_call_logic()`, since with no one signed in a CLI write is exempt.

## Opening a page in its own process

A page that saves ends its request on the redirect, and with it the test.
`harness_page_in_child($path, $request)` in `tests/lib/page.php` opens one page
file in a process of its own, signed in as whom you name, and hands back what
it sent, its status code and what it wrote to stderr:

```php
list($html, $status, $err) = harness_page_in_child('adm/admin_foo_edit.php', array(
    'post' => array('foo_name' => 'X'), 'user' => (int)$admin->key, 'level' => 10));
```

A `post` makes the request a POST; otherwise it is a GET with `get` as its
query. It also shows what a request does when nothing earlier has loaded a
class. A test that only draws a page can include the page itself.

The page runs under the suite's own conditions: a save by the person signed in
is checked against the model's class and refused as on the web, the database is
the one the suite is on (the test database after `harness_test_mode()`), and
mail and requests for root go where the suite's go. The router is not part of
it: a page's `@joinery-admin` header is not read, so whether a level may open a
page is asked of the router (`tests/functional/admin_page_access_test.php`).

## The result contract

A declared `.php` test **must** emit this contract. If it doesn't — it crashed,
or was never converted to the harness — the runner marks it failed regardless of
its exit code (a script that prints "Failed" but exits 0 must never read as
green). Only `.sh` gates are exit-code-only; that is their contract. A gate
prints one `PASS:`, `FAIL:` or `SKIP:` line per check, and the runner counts
those lines into the summary's check totals; the exit code alone decides
whether the gate passed.

Every test emits the same JSON contract on a `--json` run (prefixed on the CLI
by the sentinel `@@JOINERY_TEST_RESULT@@` so the runner can locate it even after
error output). The runner and the dashboard consume only this:

```json
{
  "name": "cloud_offload_engine",
  "tier": "safe",
  "stats": { "total": 12, "passed": 12, "failed": 0, "skipped": 0 },
  "sections": [
    { "title": "Creation", "checks": [ { "label": "…", "passed": true, "detail": "" } ] }
  ],
  "duration_ms": 8
}
```

## The test database

`test-db` tests run against a separate database so CRUD is isolated from live
data. Rebuild it from `/admin/admin_test_database`.

**It carries the schema, not the content.** A rebuild takes the full structure
of the live database — every table, column, index and foreign key — and seeds
only the handful of tables the site cannot boot without
(`TestDatabaseHelper::referenceTables()`: settings, the plugin registry, admin
menus, the deletion rules `permanent_delete()` reads, and small reference data
like zone names and email templates). The seeded tables are as live had them at
the rebuild, so a suite that pins a new deletion rule or setting rebuilds the
copy after `update_database` has written it. Every
other table arrives empty with its constraints intact. Against a 1.3 GB live
database the copy is about 16 MB, nearly all of which is the floor cost of
~200 empty tables and their indexes.

Nothing should be written that expects to find real rows there. The model
suites create their own — see [How the model suite satisfies foreign
keys](#how-the-model-suite-satisfies-foreign-keys).

**A private copy of the tree and the site's own database.** A schema update started
in a private copy (`update_database`, a plugin sync) does not make a table in the
site's database that the site's tree has dropped since the copy was made: it would
come back, and its migration does not run twice. Bring the copy up to the last
commit first. A new table, and any database made for tests, is not refused. A
column dropped since, and a clone the runner did not make, are not looked at.

**The runner keeps the copy current.** A copy goes stale the moment
`update_database` adds a table or column, and a stale copy fails every
suite that uses it with "column does not exist" noise. So when a run on a dev
environment is about to execute one (a `test-db` suite, or a suite of another
tier that calls `harness_test_mode()`) and the schema comparison says the copy
is behind, the runner rebuilds it (structure copy, seconds, atomic rename)
before any suite starts and says so in the output — and in the
aggregate JSON as `test_db_refresh`. A failed rebuild is reported and the
suites then fail with the real drift errors. Runs of any size share the copy:
a run holds it until it ends, and a rebuild waits for the runs using it, then
checks again before it starts.

**A rebuild never cuts a process off.** It ends every connection to the old
copy, so whatever switches to the test database holds it until its process ends
(`DbConnector::set_test_mode()` calls `TestDatabaseHelper::hold()`): a suite
started by hand and one from another clone of the site as much as the runner's.
A rebuild waits up to 15 minutes for them and names each, script and process id;
the page's buttons and a run with `--no-wait` give up at once and say who is on
it. A suite that starts during a rebuild waits for it and says so. Only a
connection that holds nothing, such as a `psql` left open, is ended.

**Its Fortress anchor store is one per tree** (`storage/fortress_anchor/`), and
lists the files of the database it was written for. Holding the test database
(`TestDatabaseHelper::hold()`) removes a store written for another one, so a
rebuild from any tree leaves no other tree with a stale list. The live
database's store is never touched.

A full copy, content included, is a second button on the same page. It exists
to reproduce a problem against real data; no test needs it, and it duplicates
mail, sealed content and member records onto the same disk.

Rebuilding is a development action: the page refuses it when the `debug`
setting is off, and the menu entry is hidden there.

Two suites drive the model estate against the copy; if either reports schema
errors, rebuild first:

- `tests/models/models_test.php` — every data model's generic CRUD, validation
  and constraint behaviour, one check per model class.
- `tests/models/multi_models_test.php` — every collection class, one check per
  model that has one. For each it verifies that the loaded collection matches
  the equivalent direct SQL, that each declared filter narrows the result set,
  and that ordering and pagination agree with `ORDER BY` / `LIMIT` / `OFFSET`.

Filters get the assertion their shape earns. An option that binds the caller's
value to a column (`$filters['col'] = [$this->options['x'], PDO::PARAM_INT]`)
must return rows that **all** carry that value — a collection which accepts an
option and then drops it returns a plausible superset, and where the option is
an owner id that superset is another user's data. An option that interprets its
value instead — a range bound, a boolean flag, a mapped literal — is exercised
but not asserted row-by-row, because the caller's value is not the stored value.
Options that take a raw SQL fragment cannot be driven from generated data and
are skipped.

The copy does **not** receive `update_database` — that runs against the live
database only. After any schema change, rebuild from `/admin/admin_test_database`
so the copy matches; a test database that lags live validates models against a
schema production does not have. Foreign key constraints in particular are
materialized on the live database by `update_database`, so a stale copy silently
loses that coverage. Rebuilding is cheap, so there is no reason to put it off.

`dbname_test` must name a database no site uses. The rebuild drops its target,
and a rebuild refuses outright when that name turns out to be some other site's
live database — which is possible, because the installer can provision a
separate site named `{site}_test` alongside the main one.

Both `test-db` suites declare `needs: [test-db]`. The runner probes the
connection rather than trusting `dbname_test`, so a checkout with no copy
provisioned skips them with a named reason instead of failing the gate.

### How the model suite satisfies foreign keys

`ModelTester` resolves every foreign-key-ish field to a real row. The declared
`'foreign_key'` field spec (target table + column — the same declaration
`DatabaseUpdater` materializes as a constraint) is authoritative; without one,
the naming convention applies: an FK column is the child prefix followed by the
parent model's primary key (`abv_abx_ab_test_id` → `AbTest`). For each resolved
reference the tester **creates a fresh parent row** through the target model
(recursively, so the parent's own references are satisfied too) and removes it
before the model's test finishes. Fresh parents keep results independent of
which ids exist in the database and keep child-delete cascades away from real
rows. Fields that resolve to no model (polymorphic ids like `entity_id`) get
plain integers, which is only valid because they reference no single table.

### Per-model test fixtures

A model whose validity rules a generic generator cannot infer — cross-field
business rules, enum values enforced in code — declares them:

```php
public static $test_fixture = array(
    'values'       => array('mem_scope' => self::SCOPE_SHARED), // pinned field values
    'update_field' => 'mem_content', // safe field for the update probe
);
```

`values` override generated data in every dataset the tester builds (and pinned
fields are exempted from null-value probing — the pin exists because other
values are invalid). `update_field` names the field the CRUD update step
modifies, for models whose first spec-order field is enum-validated. `generate`
lists optional fields the tester fills anyway, for a rule that spans fields:
`User` lists `usr_email`, since an account needs an email or a username and
neither is required alone. `formats` names the shape a field's rules ask for,
so every generated value (and every changed one) has it: `slug` (lower-case
letters, digits, single dashes), `email`, `domain` or `url`; each value is
unique. A text column named like an email address is `email` without being
named. `one_of` lists groups of fields a row holds exactly one of (a board
member is a person or a group): a check that needs one of them filled empties
the rest. `self_filled` lists required fields the model's own save() supplies.
`append_only` (true) is for a log whose rows are written once: the tester makes
a row, reads it back, checks that saving the loaded row and deleting it are
both refused, and removes its row with SQL; the sections that update and delete
rows are not run.
Declare a fixture only when the field specs genuinely cannot express the rule.

The model suites build every row through `save()`, which runs the model's own
rules (`prepare()`). A row the rules refuse fails the check that built it, so a
fixture is how a model's test data meets its rules.

## Outside code

Two tests ask the public lists of security holes about every library this tree ships at the
version it ships. A new entry appears without a file changing here, so the night run is where it shows.

| Test | What it covers | Asks |
|---|---|---|
| `tests/security/composer_audit_test.php` | the PHP packages of every `composer.lock` | Packagist |
| `tests/security/known_holes_test.php` | the Go programs and their Go release, the agent, the Rust crates of `sync/`, the Android libraries, plugins' npm packages, the browser scripts in `assets/vendor/`, the site container engine | osv.dev |

Both send only the names and versions of public packages, and report a skip when the list cannot be reached.

**A hole is closed by updating** to the version the failure names, whether or not our code reaches it.
Read what the lock file gained: a package that was not there before is a new dependency, and needs the
owner's approval like any other.

**A library its makers no longer maintain is replaced.** Both tests fail for one that a list reports as
given up (`abandoned`, `unmaintained`). The lists hear of it late, so look at the date of the last release before adding a library, and prefer one with
several maintainers. What brings the library in often has a newer release that does without it.

**What has to wait** goes in the test's accepted list with the reason, the card and, in
`known_holes_test.php`, the last day it is accepted; after that day the test fails again.

**A browser script copied into `assets/vendor/NAME/`** says what it is in that folder's `README.md`: a line
`Source: package@1.2.3`, and `Bundles: package@1.2.3` for what is built into the file. A folder without
them fails the test.

## Plugin tests

A plugin's tests live in `plugins/{plugin}/tests/` and carry the same header.
They are discovered and listed alongside core tests (the dashboard includes
them), and are reachable directly at `/plugins/{plugin}/tests/{page}`
(superadmin). Follow the same harness conventions; the relative path to the
harness from a plugin test is `__DIR__ . '/../../../tests/lib/harness.php'`.
