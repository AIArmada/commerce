# Checkout

Checkout orchestrates cart pricing, discounts, shipping, tax, payment and order finalization. The checkout session is an owner-scoped runtime record, not a cart or order replacement.

- Use `AIArmada\Checkout\Facades\Checkout` or the runtime `CheckoutServiceInterface` after authorizing the actor's cart and session. Set only host input fields before processing; never accept client totals, payment evidence, status or owner tuples.
- Treat `Data\CheckoutResult` and payment/step results as immutable. Checkout result status is `Data\CheckoutStatus`; persisted session state is distinct. Payment and step statuses are `Data\PaymentStatus` and `Data\StepStatus`.
- Computed session writes belong to `Persistence\CheckoutSessionStore`. Do not bypass attempt fencing or write raw session records from controllers, jobs or integrations.
- Runtime checkout step, gateway and transformer interfaces live in `Runtime/`. Public pure contracts and DTOs live in `Contracts/` and `Data/`. Drivers are resolved through interfaces by `CheckoutServiceProvider`.
- Register custom steps and payment processors using the documented tagged extension seams. Keep callbacks gateway-specific and validate signatures, attempt identity, amount, currency and the browser token under the session lock. Never expose secrets or callback tokens in client logs.
- Preserve frozen cart composition and payment identity on reconciliation; never charge again merely because a response was lost. Respect owner scoping for every related package operation.
