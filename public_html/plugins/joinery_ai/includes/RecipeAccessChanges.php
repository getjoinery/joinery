<?php
/**
 * RecipeAccessChanges: who a recipe runs as and where its results go, as a
 * change that is asked about, written down and told.
 *
 * A recipe runs as its owner: it reads the owner's mail and records and acts
 * for them, and its results can say what it read. So giving a recipe another
 * owner, or its results another address, opens one person's things to another,
 * as giving somebody a mailbox does (MailboxAccessChanges in the mailbox
 * plugin). The same three things happen here:
 *
 *   asked    the edit page shows what the change does and is saved only once
 *            that is confirmed. Nothing is asked about a change that concerns
 *            nobody but the person making it.
 *   recorded one ai_recipe_access_change row in the event log, written in the
 *            save's own transaction by Recipe::save(), so that no path to a
 *            recipe can change either without it. The edit page lists them.
 *   told     everyone it concerns, by notice, except the person who made it.
 *
 * What the runs found stays with the owner they ran for
 * (RecipeRun::access_owner_is()), and what the recipe keeps between runs goes
 * with it only when its owner hands it over themselves (Recipe::save()).
 *
 * The person making the change is the one really there: the administrator, in
 * an account they came into with Log in as user.
 *
 * The note: recipe={id} change=owner from={user id} to={user id}
 *           recipe={id} change=address owner={user id} to={address, or -}
 *
 * @version 1.0
 */
class RecipeAccessChanges {

    const EVENT = 'ai_recipe_access_change';
    const SIGNAL = 'ai_recipe.access_changed';

    /** The form field that confirms a change; its value is the question's key. */
    const FIELD = 'confirm_recipe_access';

    /** How far back the edit page lists the changes. */
    const LIST_DAYS = 90;

    /**
     * What saving $recipe changes about who it runs as and where its results
     * go; null when neither changes, or nobody is signed in (a scheduled run, a
     * release adding its recipes). A new recipe of one's own changes nothing.
     *
     * @return array{owner:bool, address:bool, from:int, to:int, email:string, actor:int, concerns:int[]}|null
     */
    public static function of(Recipe $recipe): ?array {
        $actor = (int)SessionControl::get_instance()->get_user_id(TRUE);
        if ($actor <= 0) return null;
        $stored = $recipe->stored_access();
        $is_new = !$recipe->key;
        $from = $stored['owner'];
        $to = (int)$recipe->get('rcp_owner_user_id');
        $email = trim((string)$recipe->get('rcp_delivery_email'));
        // A release's own recipe is given its first owner by the seeder, not by a person.
        $owner = $is_new ? ($to !== $actor && (string)$recipe->get('rcp_declared_key') === '') : $from !== $to;
        $address = $is_new ? ($owner && $email !== '') : $stored['email'] !== $email;
        if (!$owner && !$address) return null;
        // An address taken away, or one of the owner's own, opens nothing to anybody.
        $opens = $owner || ($email !== '' && !self::isOwnAddress($to, $email));
        $concerns = $opens ? array_values(array_unique(array_filter(array($from, $to),
            function ($id) use ($actor) { return $id > 0 && $id !== $actor; }))) : array();
        return array('owner' => $owner, 'address' => $address, 'from' => $from, 'to' => $to,
            'email' => $email, 'actor' => $actor, 'concerns' => $concerns);
    }

    /**
     * What must be confirmed before $recipe is saved, or null when there is
     * nothing to ask. The key names exactly this change, so a tick given for
     * one does not confirm another.
     *
     * @return array{key:string, text:string}|null
     */
    public static function confirmation(Recipe $recipe): ?array {
        $change = self::of($recipe);
        if ($change === null || !$change['concerns']) return null;
        $actor = $change['actor'];
        $to = $change['to'];
        $says = array();
        if ($change['owner']) {
            $runs = 'it can read what ' . ($to === $actor ? 'you' : 'they') . ' can, mail included, and acts for ' . ($to === $actor ? 'you.' : 'them.');
            if ($recipe->key) {
                $says[] = 'This change makes ' . self::name($to, $actor) . ' the owner of this recipe'
                    . ($change['from'] > 0 ? ', which is ' . ($change['from'] === $actor ? 'yours' : self::name($change['from'], $actor) . '\'s') : '')
                    . '. From then on it runs as ' . self::name($to, $actor) . ': ' . $runs;
                if ($change['from'] > 0) {
                    $says[] = 'What its runs have found stays with ' . self::name($change['from'], $actor)
                        . ($change['from'] === $actor ? '; what it keeps between runs goes with it.' : ', and what it keeps between runs is emptied.');
                }
            } else {
                $says[] = 'This recipe will run as ' . self::name($to, $actor) . ': ' . $runs;
            }
        }
        if ($change['email'] !== '' && $to !== $actor && !self::isOwnAddress($to, $change['email'])) {
            $says[] = 'Its results, which can say what is in ' . self::name($to, $actor) . '\'s mail, are sent to ' . $change['email'] . '.';
        }
        $told = array_map(function ($id) use ($actor) { return self::name($id, $actor); }, $change['concerns']);
        $says[] = 'The change is written down, and ' . implode(' and ', $told) . (count($told) === 1 ? ' is' : ' are') . ' told.';
        return array(
            'key'  => substr(hash('sha256', json_encode(array((int)$recipe->key, $change['from'], $to, $change['email']))), 0, 24),
            'text' => implode(' ', $says),
        );
    }

    /** Did this form confirm exactly $ask? */
    public static function confirmed(array $input, array $ask): bool {
        return is_string($input[self::FIELD] ?? null) && hash_equals($ask['key'], $input[self::FIELD]);
    }

    /** The message over a form that came back for its confirmation. */
    public static function notSavedYet(): string {
        return 'Nothing is saved yet: this change concerns somebody else. Read what it does at the end of the form, tick the box and save again.';
    }

    /** The question and its tick box, just above the form's save button. */
    public static function renderQuestion($formwriter, ?array $ask): void {
        if ($ask === null) return;
        echo '<div class="jy-callout"><p>' . htmlspecialchars($ask['text']) . '</p></div>';
        $formwriter->checkboxinput(self::FIELD, 'Yes, make this change', array('checked_value' => $ask['key'], 'checked' => false));
    }

    /** Write $change down. It throws when it cannot, so the save's transaction takes the change back. */
    public static function record(int $recipe_id, array $change): void {
        $notes = array();
        if ($change['owner']) $notes[] = 'change=owner from=' . $change['from'] . ' to=' . $change['to'];
        if ($change['address']) {
            $notes[] = 'change=address owner=' . $change['to'] . ' to=' . (preg_replace('/\s+/', '', $change['email']) ?: '-');
        }
        foreach ($notes as $note) {
            $log = new EventLog(NULL);
            $log->set('evl_event', self::EVENT);
            $log->set('evl_usr_user_id', $change['actor']);
            $log->set('evl_was_success', true);
            $log->set('evl_note', 'recipe=' . $recipe_id . ' ' . $note);
            $log->save();
        }
    }

    /** Tell everyone $change concerns. After the save is committed. */
    public static function tell(Recipe $recipe, array $change): void {
        if (!$change['concerns']) return;
        $what = array();
        if ($change['owner']) {
            $what[] = $change['from'] > 0
                ? 'It was ' . self::name($change['from'], 0) . '\'s and is now ' . self::name($change['to'], 0) . '\'s: it runs as them.'
                : 'It runs as ' . self::name($change['to'], 0) . '.';
        }
        if ($change['email'] !== '' && ($change['address'] || $change['owner'])) $what[] = 'Its results are sent to ' . $change['email'] . '.';
        // The recipe's page is the operators': a member whose recipe it is is not
        // sent to a page that refuses them.
        $by_link = array();
        foreach ($change['concerns'] as $id) {
            $opens = Access::allows('keys:read', (int)(new User($id, TRUE))->get('usr_permission'));
            $by_link[$opens ? '/admin/joinery_ai/edit?rcp_recipe_id=' . (int)$recipe->key : ''][] = $id;
        }
        foreach ($by_link as $link => $recipients) {
            SignalBus::dispatch(self::SIGNAL, array(
                'recipe_id'      => (int)$recipe->key,
                'recipe_name'    => (string)$recipe->get('rcp_name'),
                'who'            => self::name($change['actor'], 0),
                'what'           => implode(' ', $what),
                'link'           => $link,
                'source_user_id' => $change['actor'],
                'recipients'     => $recipients,
            ));
        }
    }

    /**
     * The changes to recipe $recipe_id in the last LIST_DAYS days, newest
     * first: when (UTC, as stored), who made it, and what, in words.
     *
     * @return array<int, array{time:string, who:string, what:string}>
     */
    public static function forRecipe(int $recipe_id): array {
        if ($recipe_id <= 0) return array();
        $q = DbConnector::get_instance()->get_db_link()->prepare(
            'SELECT evl_usr_user_id, evl_create_time, evl_note FROM evl_event_logs
             WHERE evl_event = ? AND evl_create_time > now() - make_interval(days => ?) AND evl_note LIKE ?
             ORDER BY evl_create_time DESC, evl_event_log_id DESC');
        $q->execute(array(self::EVENT, self::LIST_DAYS, 'recipe=' . $recipe_id . ' %'));
        $out = array();
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $what = self::inWords((string)$r['evl_note']);
            if ($what !== null) {
                $out[] = array('time' => (string)$r['evl_create_time'], 'who' => self::name((int)$r['evl_usr_user_id'], 0), 'what' => $what);
            }
        }
        return $out;
    }

    /** A note this class wrote, as a sentence; null for anything else. */
    private static function inWords(string $note): ?string {
        if (preg_match('/^recipe=\d+ change=owner from=(\d+) to=(\d+)$/', $note, $m)) {
            return 'Made ' . self::name((int)$m[2], 0) . ' the owner' . ((int)$m[1] > 0 ? '; it was ' . self::name((int)$m[1], 0) . '\'s' : '');
        }
        if (preg_match('/^recipe=\d+ change=address owner=\d+ to=(\S+)$/', $note, $m)) {
            return $m[1] === '-' ? 'Stopped sending its results by email' : 'Sends its results to ' . $m[1];
        }
        return null;
    }

    private static function isOwnAddress(int $user_id, string $email): bool {
        $user = $user_id > 0 ? User::GetByColumn('usr_user_id', $user_id) : null;
        return $user && strcasecmp(trim((string)$user->get('usr_email')), $email) === 0;
    }

    private static function name(int $user_id, int $you): string {
        if ($user_id > 0 && $user_id === $you) return 'you';
        $user = $user_id > 0 ? new User($user_id, TRUE) : null;
        if (!$user || !$user->key) return 'a removed account';
        return trim((string)$user->display_name()) ?: $user->login_label();
    }
}
