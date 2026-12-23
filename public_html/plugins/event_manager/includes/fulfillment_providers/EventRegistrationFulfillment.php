<?php
/**
 * EventRegistrationFulfillment — fulfills an event-ticket product by registering
 * the buyer for the event (single event) or for every event in a bundle group.
 *
 * Owns everything event-specific about a ticket purchase: creating the
 * registrant(s), writing the order item's registrant link, the "You're
 * registered" notification, the event.registered admin signal, auto-attaching a
 * required pre-purchase survey, and surfacing an optional post-purchase survey
 * on the confirmation page. The store never has to know events exist.
 *
 * Registered from event_manager's serve.php.
 *
 * @version 1.6 - the last place is not sold twice: places another checkout is paying for count as taken
 *                (limitedSupplies()); a purchase that leaves an event over its limit is reported to the operator
 * @version 1.5 - a cancelled or deleted event is refused before the charge; places are counted over the whole cart
 *                (checkLinesTogether); a bundle keeps the product's expiry and tells of each registration as a single
 *                ticket does; the confirmation survey is asked only of a buyer who holds the ticket
 * @version 1.4 - the required survey is made by its class name; the registry does not hold it, and its product page failed
 * @version 1.3 - the store's classes resolve by name; no require of its files
 * @version 1.2 - the notification links the event's own address (get_url())
 * @version 1.1 - checkAvailability() takes the line's form data (interface change); unused here
 */

class EventRegistrationFulfillment implements FulfillmentProvider, FulfillmentSharedSupply {

    public function key(): string {
        return 'event_registration';
    }

    public function label(): string {
        return 'Event registration';
    }

    public function options(): array {
        require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
        $events = new MultiEvent(array(), array('start_time' => 'DESC'), NULL, NULL);
        $events->load();
        return $events->get_dropdown_array();
    }

    public function extraRequirements(Product $product, int $ref): array {
        $out = array();
        if ($ref <= 0) {
            return $out; // bundles don't auto-attach a survey requirement
        }
        require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
        $event = new Event($ref, TRUE);
        if ($event->get('evt_svy_survey_id') && $event->get('evt_survey_display') === 'required_before_purchase') {
            // Made by name: it is not in the registry, whose classes the
            // product form offers as boxes to tick with no survey to name.
            $out[] = new SurveyRequirement(array(
                'survey_id' => $event->get('evt_svy_survey_id'),
                'event_id'  => $event->key,
            ));
        }
        return $out;
    }

    /**
     * Refuse a purchase of an event that is cancelled or deleted, and one that
     * would seat more people than the event holds.
     *
     * evt_max_signups decides whether the Register button renders, but the
     * button is not the only way to reach checkout — a product URL reaches it
     * directly. Asking here means a full event stops selling seats instead of
     * charging for one that does not exist.
     *
     * A bundle ($ref <= 0) registers the buyer into every event in its group,
     * so every capped event in the group must have room; the first full one
     * refuses the whole purchase, named so a buyer knows which event blocked
     * it. An event with no evt_max_signups is uncapped.
     */
    public function checkAvailability(Product $product, int $ref, int $quantity, array $data = []): ?string {
        return $this->checkLinesTogether(array(array('product' => $product, 'ref' => $ref, 'quantity' => $quantity, 'data' => $data)));
    }

    /** The places all the cart's tickets and bundles take of each event, against the places it has. */
    public function checkLinesTogether(array $lines): ?string {
        foreach ($this->placesTaken($lines) as list($event, $places)) {
            $answer = $this->eventAvailability($event, $places);
            if ($answer !== null) {
                return $answer;
            }
        }
        return null;
    }

    /** The places these lines take of each event that has a limit. */
    public function limitedSupplies(array $lines): array {
        $takes = array();
        foreach ($this->placesTaken($lines) as list($event, $places)) {
            if ((int)$event->get('evt_max_signups') > 0) {
                $takes[self::supplyName($event)] = $places;
            }
        }
        return $takes;
    }

    /** An event's places, as LimitedSupply knows them. */
    private static function supplyName(Event $event): string {
        return 'event:' . (int)$event->key;
    }

    /**
     * Every event these lines register for, and how many places they take of it.
     *
     * @return array<int, array{0: Event, 1: int}>
     */
    private function placesTaken(array $lines): array {
        $taken = array();
        foreach ($lines as $line) {
            foreach ($this->eventsOf($line['product'], $line['ref']) as $id => $event) {
                $taken[$id] = array($event, ($taken[$id][1] ?? 0) + $line['quantity']);
            }
        }
        return $taken;
    }

    /**
     * The events a product registers its buyer for, by id: its own, or every
     * one in its bundle's group. One that no longer exists is left out.
     *
     * @return array<int, Event>
     */
    private function eventsOf(Product $product, int $ref): array {
        $ids = array();
        if ($ref > 0) {
            $ids[] = $ref;
        } elseif ($product->get('pro_grp_group_id')) {
            $group = new Group($product->get('pro_grp_group_id'), TRUE);
            foreach ($group->key ? $group->get_member_list() : array() as $group_member) {
                $ids[] = (int)$group_member->get('grm_foreign_key_id');
            }
        }
        $events = array();
        foreach ($ids as $id) {
            $event = new Event($id, TRUE);
            if ($event->key) {
                $events[(int)$event->key] = $event;
            }
        }
        return $events;
    }

    /** One event's answer for $quantity places: is it still on, and has it room? */
    private function eventAvailability(Event $event, int $quantity): ?string {
        // A finished event stays on sale: a bundle sells its recordings.
        if ($event->get('evt_delete_time')) {
            return trim((string)$event->get('evt_name')) . ' is no longer available.';
        }
        if ((int)$event->get('evt_status') === Event::STATUS_CANCELED) {
            return trim((string)$event->get('evt_name')) . ' has been cancelled.';
        }

        $max = (int)$event->get('evt_max_signups');
        if ($max <= 0) {
            return null;
        }

        $held = LimitedSupply::held_by_others(self::supplyName($event));   // before the count
        $remaining = $max - self::registered($event);

        if ($remaining <= 0) {
            return trim((string)$event->get('evt_name')) . ' is full.';
        }
        if ($quantity > $remaining) {
            return trim((string)$event->get('evt_name')) . ' has only ' . $remaining
                . ' ' . ($remaining === 1 ? 'place' : 'places') . ' left.';
        }
        if ($quantity > $remaining - $held) {
            return LimitedSupply::held_sentence(trim((string)$event->get('evt_name')));
        }
        return null;
    }

    /** How many places are taken. An expired registration holds none, matching the count the event page shows. */
    private static function registered(Event $event): int {
        return (int)(new MultiEventRegistrant(array('event_id' => $event->key, 'expired' => false)))->count_all();
    }

    /**
     * Register someone for an event. When that leaves the event over its limit
     * (a hosted payment is paid after the last place was asked about) the
     * buyer keeps the place, and $problem gains a sentence for the operator.
     */
    private function register(Event $event, User $user, OrderItem $order_item, $bundle_id, $expires, ?string &$problem): EventRegistrant {
        $max = (int)$event->get('evt_max_signups');
        $before = $max > 0 ? self::registered($event) : 0;
        $registrant = $event->add_registrant($user->key, $order_item, $bundle_id, $expires);
        // Someone already registered takes no second place, so the count stands still.
        if ($max > 0 && ($now = self::registered($event)) > max($max, $before)) {
            $problem = trim($problem . ' ' . trim((string)$event->get('evt_name')) . ' is over its limit: '
                . $now . ' registered, ' . $max . ' ' . ($max === 1 ? 'place' : 'places') . '.');
        }
        return $registrant;
    }

    public function fulfill(User $user, Product $product, OrderItem $order_item, Order $order, int $ref): array {
        require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
        $problem = null;

        if ($ref > 0) {
            // Single event ticket.
            $event = new Event($ref, TRUE);
            $registrant = $this->register($event, $user, $order_item, NULL, $product->get('pro_expires'), $problem);
            $order_item->set('odi_evr_event_registrant_id', $registrant->key);
            $order_item->save();

            $this->notify_and_signal($user, $product, $order, $event);

            $result = array(
                'ref_id' => $registrant->key,
                'label'  => $event->get('evt_name'),
                'labels' => null,
                'problem' => $problem,
            );
            // Optional post-purchase survey shown on the confirmation page,
            // which the buyer sees: only a buyer who holds the ticket may
            // answer it (checkout_submit_survey_logic).
            if ((int)$user->key === (int)$order->get('ord_usr_user_id')
                    && $event->get('evt_svy_survey_id') && $event->get('evt_survey_display') === 'optional_at_confirmation') {
                $result['confirmation_survey'] = array(
                    'survey_id'  => $event->get('evt_svy_survey_id'),
                    'event_id'   => $event->key,
                    'event_name' => $event->get('evt_name'),
                );
            }
            return $result;
        }

        // Event bundle: register for every event in the bundle group.
        if ($product->get('pro_grp_group_id')) {
            $labels = array();
            $last_registrant = null;
            foreach ($this->eventsOf($product, $ref) as $bundle_event) {
                $labels[] = $bundle_event->get('evt_name');
                $last_registrant = $this->register($bundle_event, $user, $order_item, $product->get('pro_grp_group_id'), $product->get('pro_expires'), $problem);
                $last_registrant->save();
                // Each is a registration of its own, with its own event to name and link.
                $this->notify_and_signal($user, $product, $order, $bundle_event);
            }
            return array(
                'ref_id' => $last_registrant ? $last_registrant->key : null,
                'label'  => null,
                'labels' => $labels,
                'problem' => $problem,
            );
        }

        return array('ref_id' => null, 'label' => null, 'labels' => null);
    }

    public function displayReference(int $ref): string {
        if ($ref <= 0) {
            return '';
        }
        require_once(PathHelper::getIncludePath('plugins/event_manager/data/events_class.php'));
        try {
            $event = new Event($ref, TRUE);
        } catch (\Throwable $e) {
            return 'Event #' . $ref;
        }
        if (!$event->key) {
            return 'Event #' . $ref;
        }
        return '<a href="/plugins/event_manager/admin/admin_event?evt_event_id=' . $event->key . '">'
            . htmlspecialchars($event->get('evt_name')) . '</a>';
    }

    /** Best-effort notice to the person registered, and the admin signal, for one registration. */
    private function notify_and_signal(User $user, Product $product, Order $order, Event $event): void {
        try {
            require_once(PathHelper::getIncludePath('data/notifications_class.php'));
            Notification::create_notification(
                $user->key,
                'event',
                "You're registered for " . $event->get('evt_name'),
                null,
                $event->get_url(),
                null
            );
        } catch (\Throwable $e) { /* notification system not available */ }

        try {
            require_once(PathHelper::getIncludePath('includes/SignalBus.php'));
            SignalBus::dispatch('event.registered', array(
                'event_id'        => $event->key,
                'product_id'      => $product->key,
                'product_name'    => $product->get('pro_name'),
                'user_id'         => $user->key,
                'registrant_name' => $user->display_name(),
                'order_id'        => $order->key,
                'source_user_id'  => $user->key,
            ));
        } catch (\Throwable $e) { /* signal bus not available */ }
    }
}
