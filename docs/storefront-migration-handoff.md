# Rare and Rooted — Storefront Migration Handoff

## Development environment

- Frontend worktree: ~/plant-marketplace-ui
- Branch: feat/shopify-design-migration
- Shopify reference: ~/plant-marketplace-shopify-reference
- Drupal URL: https://plant-marketplace-ui.ddev.site
- Backend development remains in a separate worktree.

## Architecture

Shopify is the visual reference implementation.
Drupal provides native content, navigation, commerce,
search, configuration, SDC components and Canvas editing.

Prefer porting mature presentation code over reinventing it.

## Completed

- Configurable global design settings.
- Shared greenhouse glass materials.
- Botanical, neutral and canopy color schemes.
- Reusable Section and Group components.
- Heading, Eyebrow, Text and Button components.
- Native announcement and utility navigation.
- Repeatable navigation provisioning script.
- Shopify-inspired responsive header layout.
- Mobile search and account icons.
- Native Commerce cart link.
- Marketplace Search API form routing.
- Search-powered category navigation.
- Configurable header dimensions.
- Sticky header behavior configuration.
- Published Canvas homepage entity.
- Temporary homepage visual composition.

## Next session

1. Finish header material and color scheme bindings.
2. Resolve remaining responsive CSS conflicts.
3. Port the Shopify mobile drawer and category navigation.
4. Port the actual Shopify Discovery Hero.
5. Add native Drupal Media image support.
6. Replace the temporary Twig homepage with Canvas composition.
7. Add featured categories, products and auctions.
8. Continue visual refinement against the Shopify reference.

## Known limitations

- Homepage preview is temporary Twig composition.
- Header material settings are not fully connected.
- Category links currently use keyword search, not taxonomy.
- Mobile navigation is not yet the final drawer.
- Cart count and predictive search remain outstanding.
- Full responsive and accessibility testing remains outstanding.
- Dependency security updates must be coordinated before launch.

## Navigation provisioning

ddev drush php:script /var/www/html/scripts/provision-storefront-navigation.php

## Development policy

- Keep frontend and backend worktrees separate.
- Use native Drupal APIs and Drush where practical.
- Export intentional configuration only.
- Avoid blanket configuration exports.
- Preserve editor configurability.
- Commit verified, focused milestones.
