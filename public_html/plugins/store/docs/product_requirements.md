# Product Requirements

Product Requirements are fields collected from a buyer on the product page, before or during checkout. They are the correct tool when a product needs information from the purchaser — never write custom form fields or cart scripts for this.

See also: [Questions & Surveys](../../../docs/questions_surveys.md) — the underlying question system that `QuestionRequirement` and `SurveyRequirement` wrap.

## How it works

1. An admin attaches one or more requirement instances to a product via the product edit page.
2. On the public product page, `$product->get_product_requirements()` returns the ordered list of requirements. Each requirement renders its fields via `render_fields($formwriter, $product)`.
3. On form submission, `$product->validate_form($form_data, $session)` calls `validate()` then `process()` on each requirement in order.
4. After successful payment, `cart_charge_logic.php` calls `post_purchase()` on each requirement **attached to the product as a `pri_` row** (e.g. to subscribe the buyer to a newsletter). Requirements injected at read time — the auto-added event survey, and anything a fulfillment provider contributes through `extraRequirements()` — render and validate normally but never receive `post_purchase()`. A requirement whose real work happens after payment has to be attached, not injected.

## Built-in requirement types

| Class name | Label | What it collects |
|---|---|---|
| `FullNameRequirement` | Name | First name + last name |
| `EmailRequirement` | Email | Email address |
| `PhoneNumberRequirement` | Phone | Phone number |
| `DOBRequirement` | Date of Birth | Date of birth |
| `AddressRequirement` | Address | Street / city / state / zip / country |
| `UserPriceRequirement` | User Chooses Price | An amount the buyer types, which prices the line (and adds the optional donation product) |
| `NewsletterSignupRequirement` | Newsletter Signup | Optional email opt-in checkbox; declared by the email_lists plugin, known while it is active |
| `QuestionRequirement` | Question | Any single `Question` (all types supported) |
| `SurveyRequirement` | Survey | All questions in the `Survey` of an event that asks it before purchase. Contributed by the event, never attached as a `pri_` row — see [Event surveys](#event-surveys) |
| `ManagedSiteRequirement` | Managed site | One hidden answer: the id of the site the buyer configured on Server Manager's configure page before paying. Renders no fields; refuses anything but the signed-in buyer's own frozen draft; adds the one-year domain line from the quote frozen on that draft. Contributed by the `customer_cloud` fulfillment provider, never attached as a `pri_` row — see [Server Manager](../../server_manager/docs/overview.md#the-buyer-configures-first-then-pays-payment-activates) |
| `JoineryServiceRequirement` | Site | One hidden answer: the id of one of the buyer's connected self-hosted site's service rows, posted by the Buy button on Server Manager's Connected sites page. Renders no fields; refuses anything but a live row of the signed-in buyer's whose key is still active. Contributed by the `joinery_services` fulfillment provider, never attached as a `pri_` row — see [Server Manager](../../server_manager/docs/overview.md#joinery-run-services-for-self-hosted-sites) |

## Admin UI

Requirements are managed on the product edit page at `/plugins/store/admin/admin_product_edit?pro_product_id={id}`. The requirements section lets you add, order, and remove requirement instances for that product.

## Attaching requirements programmatically

Use `$product->save_requirement_instances($requirements)` — it diffs against existing instances and soft-deletes anything removed.

```php
$product->save_requirement_instances([
    ['class_name' => 'FullNameRequirement', 'config' => []],
    ['class_name' => 'QuestionRequirement',  'config' => ['question_id' => 42]],
]);
```

For `QuestionRequirement`, `config` must contain `question_id`.

A survey cannot be attached to a product. `SurveyRequirement` is not in the registry, so the product edit page does not offer it, and a `pri_` row naming it is logged as unknown and asks nothing. To ask a survey's questions of a product's buyer, attach each question.

## Reading existing requirements

```php
// Returns ordered AbstractProductRequirement[] for a product
$requirements = AbstractProductRequirement::getProductRequirements($product_id);

// Or via the Product model (also adds what its fulfillment provider contributes, such as an event's survey):
$requirements = $product->get_product_requirements();
```

## Event surveys

A survey reaches a product through its event. When the product's fulfillment is an event registration and that event has a survey with `evt_survey_display = 'required_before_purchase'`, `EventRegistrationFulfillment::extraRequirements()` adds a `SurveyRequirement` to the list `Product::get_product_requirements()` returns. There is no `ProductRequirementInstance` row for it.

The buyer's answers are kept on the order line as labelled answers (`survey_q_{question_id}`), shown on the cart and on the admin's order page. No `SurveyAnswer` is saved for them, since a requirement added this way gets no `post_purchase()`.

## Writing a custom requirement (plugin use)

Subclass `AbstractProductRequirement`, implement the methods you need, and declare the class in your plugin's `plugin.json`:

```php
class MyCustomRequirement extends AbstractProductRequirement {

    const LABEL = 'My Custom Field';

    public function render_fields($formwriter, $product, $existing_data = []) {
        $formwriter->textinput('my_field', 'My Label', ['validation' => ['required' => true]]);
    }

    public function validate($post_data, $product) {
        if (empty($post_data['my_field'])) {
            return ['My field is required.'];
        }
        return [];
    }

    public function process($post_data, $product, $order_detail, $user) {
        $data_array    = ['my_field' => $post_data['my_field']];
        $display_array = ['My Label' => $post_data['my_field']];
        return [$data_array, $display_array];
    }

    public function post_purchase($data, $order_item, $user, $order) {
        // Called after successful payment — $data contains the merged output of all process() calls
    }
}

```

A requirement class in another plugin is declared in that plugin's `plugin.json`, under the contract the store owns; the class lives in the plugin's `includes/` and resolves by name:

```json
"contracts": {
    "store.checkout_requirement": [ { "class": "MyCustomRequirement" } ]
}
```

A requirement class inside the store registers itself at the foot of its own file: `AbstractProductRequirement::register('MyCustomRequirement', __FILE__);`.

### AbstractProductRequirement interface summary

| Method | Purpose |
|---|---|
| `render_fields($formwriter, $product, $existing_data)` | Output form fields |
| `validate($post_data, $product)` | Return array of error strings (empty = valid) |
| `process($post_data, $product, $order_detail, $user)` | Return `[$data_array, $display_array]` |
| `post_purchase($data, $order_item, $user, $order)` | Side effects after successful payment. Runs for `pri_`-attached requirements only |
| `extra_cart_lines($form_data, $product)` | Return `['product_id' => int, 'form_data' => array]` entries — companion cart lines this requirement contributes |
| `get_validation_info()` | Return client-side validation rules for JoineryValidation |
| `get_script_files()` | Return the script files the fields need, as paths from the site root; each loads once by `src` (a page runs no inline script) |
| `getFormGroup()` | Return `'info'`, `'address'`, or `'questions'` for card grouping |

Override only what you need; every method has a no-op default.

#### Answers on the cart and the order

A `$data_array` value shaped `['question' => 'Label', 'answer' => 'value']` is
saved on the order item as a labelled answer: the buyer sees it on the cart and
the admin sees it on the order page. Add `'internal' => true` to an answer that
is bookkeeping (a row id the fulfilment provider reads back, a freeze time):
it is still saved and shown on the admin's order page, and the cart skips it.

`answer` is the readable one. A requirement whose fields cannot be filled in
again from it (a choice, ticked boxes) puts what was posted beside it as
`'raw' => $posted`, and reads it back in `render_fields()` when the buyer edits
the cart line; no page or order shows `raw`. `QuestionRequirement` does this.

#### The scope of `extra_cart_lines()`

A requirement may contribute additional cart lines whose price it derives
**server-side, from the buyer's validated answers**, at the moment the item is
added to the cart. Called after `validate_form()` succeeds, with the merged
form data `process()` produced.

- **Not a parent-price modifier.** It cannot discount or surcharge the product
  it is attached to.
- **Not a fees engine.** Every contributed line is a real product with a real
  version — visible in orders, reports and refunds like any other.
- **Not buyer-priceable.** The line's form data is constructed by the
  requirement, never taken from the POST.
- **Deterministic.** The same form data must produce the same lines. Editing a
  cart item finds the lines it previously contributed by recomputing them from
  the old answers, then replaces them — a requirement that varied its output
  would strand its own stale line. A price that comes from a live lookup is
  therefore frozen into the form data at `process()` (a Managed site's domain
  quote lives on its draft row) and read back from there, never re-quoted here.

A separate line rather than a folded-in fee because a line carries its own
product version and therefore its own recurrence: a one-time charge folded
into a subscription line would be billed every cycle. See
[Store § How a cart line gets its price](overview.md#how-a-cart-line-gets-its-price).

## Data model

```
ProductRequirementInstance  (pri_product_requirement_instances)
  pri_pro_product_id    — which product
  pri_class_name        — e.g. 'QuestionRequirement'
  pri_config            — JSON config, e.g. {"question_id": 42}
  pri_order             — display order
  pri_delete_time       — soft delete
```

The registry and instantiation are managed entirely through `AbstractProductRequirement` — never instantiate requirement classes directly from `pri_class_name` without going through `AbstractProductRequirement::createInstance()`.
