<?php
/**
 * LimitedSupply: what a checkout is paying for at this moment, seen by every
 * other checkout, so the last of something is not sold twice.
 *
 * Whether there is enough left is counted from what has been bought, and a
 * purchase is written only after its payment. Two buyers paying at the same
 * moment would each find the last place free. So the checkout holds what its
 * cart takes (hold()) from the question until the purchase is written
 * (release()), and the question counts what others hold as taken.
 *
 * A hold is a PostgreSQL advisory lock that this database connection shares:
 * its first key is the supply, its second how many. Nothing ever waits for
 * one. A buyer who finds the rest held is told so at once, a payment that
 * hangs holds back only its own places, and a request that dies takes its
 * holds with it.
 *
 * A supply is named by whoever counts it: 'product:12' for a product sold in
 * a limited number and 'coupon:56' for the uses of a code (ShoppingCart),
 * 'event:34' for an event's places (its fulfillment provider,
 * FulfillmentSharedSupply::limitedSupplies()).
 *
 * @version 1.1 - a code with a limit is one too
 * @version 1.0
 */
class LimitedSupply {

    /** Taken for the moment of asking and holding, so two checkouts do not ask at once. */
    const ASKING = 'store_limited_supply';

    /** @var array<int, array{0: string, 1: int}> what this request holds: the supply's key, how many */
    private static $held = array();

    /**
     * Ask whether everything in the cart can be supplied, and hold what it
     * takes when it can. The caller releases it, whatever happens next.
     *
     * @return string|null the buyer-facing sentence of a refusal, when nothing is held
     */
    public static function hold(ShoppingCart $cart): ?string {
        $takes = $cart->limited_supplies();
        if (!$takes) {
            return $cart->supply_refusal();
        }
        $db = DbConnector::get_instance()->get_db_link();
        $db->prepare('SELECT pg_advisory_lock(hashtext(?))')->execute(array(self::ASKING));
        try {
            $refusal = $cart->supply_refusal();
            foreach ($refusal === null ? $takes : array() as $name => $count) {
                $hold = array('supply:' . $name, (int)$count);
                $db->prepare('SELECT pg_advisory_lock_shared(hashtext(?), ?)')->execute($hold);
                self::$held[] = $hold;
            }
            return $refusal;
        } finally {
            $db->prepare('SELECT pg_advisory_unlock(hashtext(?))')->execute(array(self::ASKING));
        }
    }

    /** Let go of what this request holds: the purchase is written, or will not be. Never throws. */
    public static function release(): void {
        $held = self::$held;
        self::$held = array();
        try {
            foreach ($held as $hold) {
                DbConnector::get_instance()->get_db_link()->prepare('SELECT pg_advisory_unlock_shared(hashtext(?), ?)')->execute($hold);
            }
        } catch (\Throwable $e) {
            // They end with this request's connection.
            error_log('LimitedSupply: a hold was not released: ' . $e->getMessage());
        }
    }

    /**
     * How many of a supply other checkouts hold. Ask this BEFORE counting what
     * has been bought: a purchase written in between is then counted twice, and
     * never missed.
     */
    public static function held_by_others(string $name): int {
        $q = DbConnector::get_instance()->get_db_link()->prepare("SELECT COALESCE(SUM(objid::bigint), 0) FROM pg_locks
            WHERE locktype = 'advisory' AND objsubid = 2 AND granted AND pid <> pg_backend_pid()
            AND database = (SELECT oid FROM pg_database WHERE datname = current_database())
            AND classid::bigint = (hashtext(?)::bigint & 4294967295)");
        $q->execute(array('supply:' . $name));
        return (int)$q->fetchColumn();
    }

    /** What a buyer is told when there would be enough of $what if nobody else were paying for it. */
    public static function held_sentence(string $what): string {
        return 'Someone else is paying for the last of ' . $what . ' right now. Please try again in a minute.';
    }
}
