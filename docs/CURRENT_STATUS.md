# Plant Marketplace — Development Handoff

## Buyer and seller accounts, December 10, 2026

The account menu exposes bid history, settled wins and seller applications according to route access. Wins lead to the winner's draft checkout or placed order details. Sellers with the sales permission and an active profile can manage their own settled sales. The fulfillment workflow checks collected payment balances and the actor before dispatch.

Registration remains admin-only in the export and the running DDEV site. Email verification is enabled. The authenticated role can view auctions and its own orders. Bidding and applying require additional permissions supplied by the marketplace buyer role. Assign that role through the existing trusted account administration process. Public enrollment and automatic buyer-role assignment require owner approval.

A buyer can submit a single pending seller application at `/seller/apply`. Administrators review it at `/admin/marketplace/sellers`. Approval grants the buyer and seller roles to the active owner. Suspension revokes the seller role and preserves buyer access. The admin status filter now uses the seller field's configured options. Seller payment setup requires both the permission and an active profile. Publishing requires a ready connected account with details submitted, payouts enabled, active transfers and no disabling reason. Seller approval alone leaves that check in effect.

Isolated functional tests exercised admin-only and visitor policies, test-mail capture with verification enabled, bidding permission, pending application restrictions, authorized approval, suspension, and payment-page access. Deliverability from the production mail system and the production seller payout policy remain launch decisions. The current integration supports US test onboarding.

## Auction marketplace checkpoint, December 8, 2026

The main checkout started clean on `feat/stripe-connect` at `1de28d9`, aligned with its local origin tracking ref. The separate `feat/auction-experience` worktree was clean at `22ac53b`. Since that older checkpoint, `fa448e4` closed the native gateway fallback and `1de28d9` recorded a successful sandbox checkout for order 7. The earlier storefront notes below are historical.

| Journey | Implemented at the checkpoint | Launch work |
| --- | --- | --- |
| Auction winner | Lifecycle and settlement services close auctions and verify the winning bid. The order manager serializes conversion, creates the Commerce order and invokes the financial agreement hook in the same transaction. | The missing handoff was between those services and the winner. An operator had to create the order and supply the checkout URL. |
| Seller | Application, approval, seller profile, dashboard, listing creation, editing, scheduling, cancellation and bid-sensitive term locks exist. Commerce supports shipments and the fulfillment order state. | Expose paid sales, shipping details, shipment entry and fulfillment status to the owning seller. Verify that another seller cannot read or act on the order. |
| Buyer | Drupal accounts, bidder permissions, direct and proxy bidding, soft close, private bid maxima, winner checkout access and Commerce order history exist. | The exported registration policy is admin-only. Decide how buyers join and receive bidding permission. Exercise registration through order history with ordinary accounts. |
| Payments and operations | Order 7 reached fulfillment with one completed test payment, a genuine forwarded success returning HTTP 200, and a matched transfer and fee. Recovery, reservation guards, reconciliation retries and audited refund proposals exist. | Verify independent overlapping completion requests, explicit duplicate delivery and temporary configuration cleanup. Refund execution and live payment support remain separate implementation and policy work. |
| Administration | Seller approval, admin auction and Commerce order views, finance reporting, commission settings and permission-gated recovery commands exist. | Verify an operator can identify and resolve a failed settlement handoff and a retained payment attempt using the intended privileges. Assign operational ownership before launch. |

Order 6 is a retained example of the historical native gateway fallback. Its intended seller transfer did not occur. Preserve that evidence and handle any accounting disposition separately. The payment handoff records fixture IDs, amounts and recovery procedures. [Payment reliability handoff](payment-reliability-handoff.md)

## Earlier storefront checkpoint

## Project
Drupal 11 marketplace for plants, seeds, fruits, and gardening products.

## Stack
- Drupal 11 + DDEV
- Custom theme: web/themes/custom/marketplace
- Drupal Canvas for visual page building
- Single Directory Components (SDC)
- Shopify integration / Shopify Collective
- Initial checkout through Shopify
- Future: botanical relationships, vendors, Stripe Connect

## Current Progress
- Drupal and DDEV running locally.
- Custom marketplace theme active.
- Design tokens, base styles, and global styles created.
- Canvas hero component working on homepage.
- Header SDC created and rendering Drupal's Header region.
- Branding, Main navigation, and Account menu blocks rendering.
- Twig development mode enabled locally.

## Architecture Decisions
- Keep one Drupal Header region.
- Keep Header as an SDC.
- Drupal Block Layout manages header content and block order.
- Header SDC manages visual presentation and behavior.
- Avoid unnecessary region/block templates.
- Avoid hardcoding block positions or navigation links.
- Keep component CSS/JS inside its component directory.
- Use Canvas for storefront page composition.

## Current Files
- templates/page.html.twig
- components/header/header.twig
- components/header/header.component.yml
- components/header/header.css
- components/header/header.js
- css/tokens.css
- css/base.css
- css/global.css

## Next Steps
1. Polish header styling and responsiveness.
2. Configure actual storefront navigation in Drupal.
3. Build shop/product listing pages.
4. Display Shopify products through Drupal.
5. Connect product purchase actions to Shopify checkout.

## Development Notes
- Twig caching disabled locally.
- CSS/JS aggregation should be disabled for development.
- Twig/CSS edits generally need only browser refresh.
- YAML/component discovery changes may require ddev drush cr.
- No npm watch/build pipeline currently configured.

## Important
Prioritize getting the storefront selling.
Avoid overengineering.
Work incrementally, explaining architecture when needed.
