# Example Form

Back in Stock deliberately provides an action rather than storefront markup or assets. Start with this unstyled Twig form, then adapt it to the project’s design and variant selector.

```twig
{% set variant = product.defaultVariant %}
{% set submittedEmail = craft.app.request.getBodyParam('email') %}

{% if variant and not craft.backInStock.isVariantInStock(variant) %}
    <form method="post">
        {{ csrfInput() }}
        {{ actionInput('craft-commerce-back-in-stock/base/register-interest') }}
        {{ hiddenInput('variantId', variant.id) }}

        <label for="back-in-stock-email">Email address</label>
        <input
            id="back-in-stock-email"
            type="email"
            name="email"
            value="{{ submittedEmail is string ? submittedEmail : (currentUser.email ?? '') }}"
            autocomplete="email"
            required
        >

        <button type="submit">Notify me when available</button>
    </form>
{% endif %}
```

`craft.backInStock.isVariantInStock()` applies the same rules as the registration action, including `stockThreshold`, `includeAvailableForPurchase` and [`stockFieldHandle`](docs:get-started/configuration#stockfieldhandle). Use it instead of `variant.hasStock()`, which only reads Commerce inventory: a variant with inventory tracking disabled always has stock, so the form would never appear.

After a successful submission, customers return to the page the form is on, without its query string or page number. To send them somewhere else, add `{{ redirectInput('thanks') }}` to the form, using the path you want.

Craft places the success message in the `notice` flash and validation or rate-limit failures in the `error` flash. Render those through the project’s usual flash-message component.

## Variant Selectors

A subscription belongs to a Commerce variant. If customers can choose a size, colour, or another option, update `variantId` before submission so it matches the selected variant rather than always submitting the default.

```twig
{% set submittedId = craft.app.request.getBodyParam('variantId') %}

<select name="variantId" required>
    {% for variant in product.variants %}
        {% if not craft.backInStock.isVariantInStock(variant) %}
            <option value="{{ variant.id }}" {{ variant.id == submittedId ? 'selected' }}>{{ variant.title }}</option>
        {% endif %}
    {% endfor %}
</select>
```

When a submission is refused, Craft shows the page again in the same request. The form and the select above read the submitted values with `craft.app.request.getBodyParam()`, so the customer’s address and chosen variant are still there when they try again. Do the same in your own variant selector.

## Optional Template Context

Pass a JSON object in `options` when an email template needs extra storefront information that is not convenient to derive from the variant. Options are limited to 8 KB, and changing them does not create another subscription for the same email address and variant.

```twig
{% set options = {
    productTitle: product.title,
    selectedLabel: variant.title,
} %}

{{ hiddenInput('options', options | json_encode) }}
```

These values are set when the page loads, so `selectedLabel` is always the title of the `variant` at the top of the form. In a form with a variant select, an email template can print `{{ variant.title }}` instead, which is always the variant the customer chose. To pass the label they saw in the select, remove `selectedLabel` from the Twig example and add it as the form is submitted, using a script placed after the form:

```js
const variantSelect = document.querySelector('select[name="variantId"]');

variantSelect?.form.addEventListener('formdata', ({ formData }) => {
    formData.set('options', JSON.stringify({
        ...JSON.parse(formData.get('options')),
        selectedLabel: variantSelect.selectedOptions[0].text,
    }));
});
```

This also works with the JSON request described below.

Custom email templates receive `variant`, `subscription`, `options`, `cancelUrl`, and `subject`. The verification System Message also receives `verifyUrl`.

## JSON and Progressive Enhancement

Send the same fields to the same action with an `Accept: application/json` header. A successful response contains `success`, `message`, and the subscription `state`:

```json
{
    "success": true,
    "message": "customer@example.com will be notified when Medium is available.",
    "state": "active"
}
```

When verification is required, `state` is `pendingVerification`. Validation failures return `success: false` with an `error` string. Duplicate active submissions intentionally return the same public success shape without adding another delivery job.

```js
const form = document.querySelector('[data-back-in-stock-form]');

form?.addEventListener('submit', async (event) => {
    event.preventDefault();

    const response = await fetch(form.getAttribute('action') || window.location.href, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
        },
        body: new FormData(form),
    });
    const result = await response.json();

    form.querySelector('[data-back-in-stock-status]').textContent = result.message || result.error;
});
```

Add `data-back-in-stock-form` to the form and a status element such as `<p data-back-in-stock-status aria-live="polite"></p>` if using this enhancement. The JavaScript is project-owned example code; the plugin does not enqueue it. The script reads the form’s `action` attribute with `getAttribute()`, because the hidden `action` field from `actionInput()` takes over the form’s `action` property.

## Rate Limiting

Registration is temporarily limited to ten attempts from the same IP address or recipient within five minutes. If your site is behind a load balancer or CDN, visitors who reach it through the same proxy share that allowance by default. To count each visitor's own address instead, list your proxies in Craft's [`trustedHosts`](https://craftcms.com/docs/5.x/reference/config/general.html#trustedhosts) config setting, in place of its default `any`. Multi-node installations should use shared cache and mutex backends so duplicate and abuse controls are consistent across application nodes.
