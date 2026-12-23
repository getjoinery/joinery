<?php
/**
 * FulfillmentRegistry + FulfillmentProvider
 *
 * A product can "do something" when purchased beyond recording the order — most
 * notably, an event ticket registers the buyer for an event. That coupling is
 * generalized so the store never has to know events exist: a product stores a
 * fulfillment provider key + a reference id, and the provider supplies the
 * admin picker, any extra purchase-time requirements, and the fulfill() action
 * run on successful purchase.
 *
 * A plugin offers a provider by declaring it in its plugin.json, under the
 * contract the store owns:
 *
 *   "contracts": { "store.fulfillment": [
 *       { "key": "event_registration", "class": "EventRegistrationFulfillment" } ] }
 *
 * The class implements FulfillmentProvider, takes no constructor arguments and
 * answers key() with the declared key; one that answers another key is left
 * out. Read from the manifests, so a page, a scheduled task and a command-line
 * run all know the same providers. register() is for a test's stand-in, which
 * holds its key over a declared provider.
 *
 * Store-owned registry. Fail soft: a product with no fulfillment provider simply
 * has nothing to fulfill.
 *
 * @version 1.11.0 - FulfillmentTakesBack: a provider ends what a line gave when its whole price goes back (takesBack());
 *                  a line of checkLinesTogether() says whose it is ('email')
 * @version 1.10.0 - the last of a limited supply is not sold twice: FulfillmentSharedSupply names what its lines take
 *                  (limitedSupplies()), which the checkout holds while it is paid for; fulfill() may return 'problem',
 *                  which reaches the operator
 * @version 1.9.0 - FulfillmentSharedSupply: a provider whose lines draw on one supply (an event's places) is asked
 *                  about all of its lines together; one at a time, two lines each took the last place
 * @version 1.8.0 - providers are declared in plugin.json (contract store.fulfillment); no bootstrap is loaded
 * @version 1.7.0 - FulfillmentTellsBuyer: a provider that tells a subscription's buyer of its cancel and ending itself
 * @version 1.6.0 - fulfill() may return 'after_purchase_message', the provider's own word for the line on the
 *                  confirmation page and receipt
 * @version 1.5.0 - FulfillmentCancelNotice: a provider may say what cancelling a line does to what it pays for
 * @version 1.4.0 - register(), get() and all() load the plugin bootstraps first, where providers register, so
 *                  a command-line run knows them too
 * @version 1.3.0 - cartRefusal(): one place asks every line's provider whether it can still be
 *                  delivered, so the checkout page asks before a hosted payment session exists and
 *                  the charge asks again only while declining is still free
 * @version 1.2.0 - checkAvailability() receives the cart line's form data, so a provider whose
 *                  availability depends on what the buyer answered can see the answer
 * @version 1.1.0
 */

interface FulfillmentProvider {
    /** Stable key stored in pro_fulfillment_provider. */
    public function key(): string;
    /** Human label for the product-edit picker. */
    public function label(): string;
    /** reference_id => label options for the product-edit picker. */
    public function options(): array;
    /**
     * Extra product requirements to auto-attach for this fulfillment (e.g. a
     * required survey). Returns AbstractProductRequirement[].
     */
    public function extraRequirements(Product $product, int $ref): array;
    /**
     * Whether this fulfillment can still be delivered, asked BEFORE the charge.
     *
     * fulfill() runs after payment succeeds, so it is the wrong place to
     * discover that a thing has run out: refusing there means the buyer has
     * already been charged for something they cannot be given. Anything with a
     * finite supply — event seats, workshop places, provisioned machines —
     * answers here instead, while the purchase can still be declined for free.
     *
     * Return NULL to proceed, or a buyer-facing sentence explaining the refusal
     * (it is shown to them as-is).
     *
     * $quantity is the number of units this cart line would consume. $data is
     * the line's form data — the buyer's validated answers as process() stored
     * them — for a provider whose availability depends on what was answered
     * (a Managed site's draft, say) rather than on the product alone.
     *
     * An answer, not a claim: two checkouts can ask this at once and both
     * proceed. A provider whose supply must not be sold twice names it
     * (FulfillmentSharedSupply::limitedSupplies()) and counts what others hold
     * of it (LimitedSupply::held_by_others()). A hosted payment is paid after
     * the question, so one can still go over: fulfill() reports it ('problem').
     */
    public function checkAvailability(Product $product, int $ref, int $quantity, array $data = []): ?string;
    /**
     * Run fulfillment on a successful, paid purchase. Returns
     * ['ref_id' => ?int, 'label' => ?string, 'labels' => ?array] for the
     * order line summary, plus optionally 'outcome' (bundle, event,
     * subscription, digital, plain) naming how the receipt describes the line;
     * without it, labels mean bundle and a ref_id means event. Optionally
     * 'after_purchase_message' (HTML): what the buyer is told about this line
     * on the confirmation page and in its receipt, in place of the product's
     * fixed message, for a provider that knows what this purchase needs next.
     * Optionally 'problem' (one sentence, for the operator): delivered, but
     * somebody has to look at it, as an event sold past its limit. The store
     * writes it on the order and emails it to the operator.
     * The provider owns any of its own notifications/signals.
     */
    public function fulfill(User $user, Product $product, OrderItem $order_item, Order $order, int $ref): array;
    /** Admin HTML label/link describing a reference. */
    public function displayReference(int $ref): string;
}

/**
 * Optional, for a provider whose subscription keeps something running that
 * its buyer should hear about before cancelling: what happens to it, said in
 * one or two sentences, on the subscriptions page's cancel question.
 */
interface FulfillmentCancelNotice {
    /** What cancelling this line does to what it pays for, or '' for nothing to add. */
    public function cancelNotice(OrderItem $order_item): string;
}

/**
 * Optional, for a provider that tells a subscription's buyer itself when the
 * subscription is cancelled, when a payment for it fails and when it ends (a
 * hosted site's own notices). The store then sends no cancel, failed-payment
 * or ended email for the line
 * (SubscriptionEmails), so the buyer is told once.
 */
interface FulfillmentTellsBuyer {
    /** Does this provider tell this line's buyer of its cancel, a failed payment and its ending? */
    public function tellsBuyerOfEnding(OrderItem $order_item): bool;
}

/**
 * Optional, for a provider that can end what it gave (an event's place) when a
 * line's whole price goes back. The store asks it for a refund made here and
 * for one made at the payment provider alike (OrderItem::take_back()), and the
 * admin who refunds can leave what was given as it is.
 */
interface FulfillmentTakesBack {
    /**
     * What takeBack() would end for this line, each named as its buyer would
     * ('registration for Yoga'). Empty: nothing, or no more.
     *
     * @return string[]
     */
    public function givenBy(OrderItem $order_item): array;
    /**
     * What this line was bought for that its person has and takeBack() would
     * leave, because something else gave it: each named as givenBy() does, with
     * until when. For the admin who is about to refund.
     *
     * @return string[]
     */
    public function staysAfter(OrderItem $order_item): array;
    /**
     * End what this line gave, and only that. Called in the transaction that
     * records the refund, so it sends nothing itself: it answers with what it
     * ended, each as 'label' (as givenBy() names it) and the 'signal' and
     * 'payload' the store dispatches once the refund is kept.
     *
     * @return array<int, array{label: string, signal: string, payload: array}>
     */
    public function takeBack(OrderItem $order_item): array;
}

/**
 * Optional, for a provider whose cart lines can draw on the same finite supply
 * (two tickets to one event, or a ticket and a bundle that holds the event).
 * checkAvailability() sees one line, so each of them finds the last place
 * free; this one is asked once, about all of the provider's lines together,
 * when every line has passed alone.
 */
interface FulfillmentSharedSupply {
    /**
     * Why these lines cannot all be delivered, as the buyer-facing sentence, or
     * null. 'email' is whose the line is: the person named on it, else the
     * buyer; '' while nobody has said who buys.
     *
     * @param array<int, array{product: Product, ref: int, quantity: int, data: array, email: string}> $lines
     */
    public function checkLinesTogether(array $lines): ?string;
    /**
     * What these lines take that can run out, by a name of the provider's own
     * ('event:34'), and how many of each. The checkout holds them while the
     * buyer pays, and checkLinesTogether() counts what others hold
     * (LimitedSupply::held_by_others()). A supply with no limit is left out.
     *
     * @param array<int, array{product: Product, ref: int, quantity: int, data: array, email: string}> $lines
     * @return array<string, int>
     */
    public function limitedSupplies(array $lines): array;
}

class FulfillmentRegistry {

    const CONTRACT = 'store.fulfillment';

    /** @var array<string,FulfillmentProvider> registered in code, keyed by provider key */
    private static $providers = [];

    /** @var array<string,true> declared providers already reported as unusable, once per process */
    private static $reported = [];

    /** Register a provider in code (a test's stand-in). Idempotent (last-wins by key). */
    public static function register(FulfillmentProvider $provider): void {
        self::$providers[$provider->key()] = $provider;
    }

    /** Get a provider by key, or null. */
    public static function get(string $key): ?FulfillmentProvider {
        return self::providers()[$key] ?? null;
    }

    /** All providers: those registered in code, then the declared ones in active-plugin order. */
    public static function all(): array {
        return array_values(self::providers());
    }

    /**
     * Every provider by key. A declared provider that cannot be read is
     * logged and missing, as a provider whose plugin is off is: the checkout
     * does not go down for it.
     */
    private static function providers(): array {
        $providers = self::$providers;
        try {
            $declared = PluginContracts::instances(self::CONTRACT);
        } catch (\Throwable $e) {
            error_log('[FulfillmentRegistry] declared providers could not be read: ' . $e->getMessage());
            return $providers;
        }
        foreach ($declared as $made) {
            $key = $made['entry']['key'];
            if (isset($providers[$key])) {
                continue;
            }
            // One provider that throws or answers another key is left out alone.
            try {
                $answers = $made['object']->key();
            } catch (\Throwable $e) {
                $answers = '(threw ' . get_class($e) . ')';
            }
            if ($answers !== $key) {
                if (!isset(self::$reported[$key])) {
                    self::$reported[$key] = true;
                    error_log("[FulfillmentRegistry] plugin '{$made['entry']['_plugin']}' declares provider '{$key}' but "
                        . get_class($made['object']) . " reports key '{$answers}'; left out.");
                }
                continue;
            }
            $providers[$key] = $made['object'];
        }
        return $providers;
    }

    /**
     * The first line in the cart whose provider says it cannot be delivered,
     * as the buyer-facing sentence — or null when every line may proceed.
     *
     * Asked wherever a payment step is about to start: on the checkout page
     * before a hosted payment session is created, and by the charge handler
     * before it charges a card. Never asked after money has moved — a line
     * that goes bad between the session and the return is fulfill()'s to
     * report ('problem'), because the order is paid by then.
     *
     * A provider that throws is treated as available: the checkout must not
     * go down because one provider cannot answer, and fulfil() reports the
     * truth afterwards.
     */
    public static function cartRefusal($cart): ?string {
        foreach ($cart->items as $cart_item) {
            list($quantity, $product, $data) = $cart_item;
            if (!$product->get('pro_fulfillment_provider')) {
                continue;
            }
            $provider = self::get($product->get('pro_fulfillment_provider'));
            if (!$provider) {
                // An unresolvable provider is handled after the charge, where
                // it is already logged and stamped onto the order.
                continue;
            }
            try {
                $unavailable = $provider->checkAvailability(
                    $product, (int)$product->get('pro_fulfillment_ref'), (int)$quantity, (array)$data);
            } catch (\Throwable $e) {
                error_log('FulfillmentRegistry::cartRefusal: checkAvailability failed for product #'
                    . $product->key . ': ' . $e->getMessage());
                $unavailable = null;
            }
            if ($unavailable !== null) {
                return $unavailable;
            }
        }
        foreach (self::linesSharingSupply($cart) as $key => $lines) {
            try {
                $unavailable = self::get($key)->checkLinesTogether($lines);
            } catch (\Throwable $e) {
                error_log('FulfillmentRegistry::cartRefusal: checkLinesTogether failed for provider ' . $key . ': ' . $e->getMessage());
                $unavailable = null;
            }
            if ($unavailable !== null) {
                return $unavailable;
            }
        }
        return null;
    }

    /**
     * What the cart's lines take that can run out, as their providers name it:
     * supply name => how many.
     *
     * @return array<string, int>
     */
    public static function cartLimitedSupplies($cart): array {
        $takes = array();
        foreach (self::linesSharingSupply($cart) as $key => $lines) {
            try {
                $takes += self::get($key)->limitedSupplies($lines);
            } catch (\Throwable $e) {
                error_log('FulfillmentRegistry::cartLimitedSupplies: limitedSupplies failed for provider ' . $key . ': ' . $e->getMessage());
            }
        }
        return $takes;
    }

    /** The cart's lines whose provider says they share a supply: provider key => its lines. */
    private static function linesSharingSupply($cart): array {
        $together = array();
        foreach ($cart->items as $cart_item) {
            list($quantity, $product, $data) = $cart_item;
            $key = (string)$product->get('pro_fulfillment_provider');
            if ($key !== '' && self::get($key) instanceof FulfillmentSharedSupply) {
                $together[$key][] = array('product' => $product,
                    'ref' => (int)$product->get('pro_fulfillment_ref'), 'quantity' => (int)$quantity, 'data' => (array)$data,
                    'email' => self::holderEmail($cart, (array)$data));
            }
        }
        return $together;
    }

    /** Whose a cart line is, as the charge decides it (cart_charge_logic): the person named on it, else the buyer. */
    private static function holderEmail($cart, array $data): string {
        return strtolower(trim((string)($data['email'] ?? '')) ?: trim((string)($cart->billing_user['billing_email'] ?? '')));
    }

    /** The provider that can end what this line gave, or null when nothing it bought can be. */
    public static function takesBack(OrderItem $order_item): ?FulfillmentTakesBack {
        // A product removed for good leaves its lines.
        $product = Product::GetByColumn('pro_product_id', (int)$order_item->get('odi_pro_product_id'), true);
        $provider = $product ? self::get((string)$product->get('pro_fulfillment_provider')) : null;
        return $provider instanceof FulfillmentTakesBack ? $provider : null;
    }

    /** Clear what was registered in code (tests only). */
    public static function resetCache(): void {
        self::$providers = [];
    }
}
