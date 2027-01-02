# Drupal Kit

[![Packagist Version](https://img.shields.io/packagist/v/parisek/drupal-kit)](https://packagist.org/packages/parisek/drupal-kit)
[![PHP Version](https://img.shields.io/packagist/php-v/parisek/drupal-kit)](https://packagist.org/packages/parisek/drupal-kit)
[![Packagist Downloads](https://img.shields.io/packagist/dt/parisek/drupal-kit)](https://packagist.org/packages/parisek/drupal-kit/stats)
[![CI](https://github.com/parisek/drupal-kit/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/parisek/drupal-kit/actions/workflows/ci.yml)
[![Drupal](https://img.shields.io/badge/Drupal-%5E11.4-0678BE?logo=drupal&logoColor=white)](https://www.drupal.org)
[![PHPStan](https://img.shields.io/badge/PHPStan-level%208-2ecc40)](https://phpstan.org/)
[![Coverage](https://img.shields.io/badge/Coverage-%E2%89%A578%25-2ecc40)](.github/workflows/ci.yml)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/License-GPL--2.0--or--later-blue.svg)](https://spdx.org/licenses/GPL-2.0-or-later.html)

`parisek/drupal-kit` — base library module for [Drupal](https://www.drupal.org) sites built on the **PORTA** component pattern. Provides shared infrastructure (services, base classes, [Twig](https://twig.symfony.com/) extensions, image resizer) reused across projects. The [Drupal](https://www.drupal.org) counterpart of [`parisek/timber-kit`](https://github.com/parisek/timber-kit) (WordPress).

Requires [PHP 8.3+](https://www.php.net/releases/8.3/) and [Drupal](https://www.drupal.org/about/11) 11.4 or later.

## Installation

Published on [Packagist](https://packagist.org/packages/parisek/drupal-kit):

```bash
composer require parisek/drupal-kit drupal/image_effects
drush en drupal_kit image_effects
```

`|resizer` needs [Image Effects](https://www.drupal.org/project/image_effects) for a local raster image. Without that module it throws an exception. Composer does not install it with the kit, so the command above names it. A site that never calls `|resizer` can leave it out.

[Drush](https://www.drush.org/latest/) 15 has no `drush` command. It adds its commands to `dr`, the command line tool of Drupal core. On such a site write `vendor/bin/dr` where this README writes `drush`: `dr en`, `dr updb`, `dr cr`.

Pulled automatically by Composer when you install:

- [`drupal/components`](https://www.drupal.org/project/components) — Twig component discovery (`@component/` namespace).
- [`drupal/config_pages`](https://www.drupal.org/project/config_pages) — single-instance config entities for site-wide content.
- [`drupal/extra_field`](https://www.drupal.org/project/extra_field) — extra field display plugins on entities.
- [`drupal/twig_real_content`](https://www.drupal.org/project/twig_real_content) — Twig filter to extract plain text from render arrays.
- [`drupal/twig_tweak`](https://www.drupal.org/project/twig_tweak) — collection of helpful Twig extensions.
- [`parisek/twig-typography`](https://github.com/parisek/twig-typography) — upstream typography filter (powers `|typography`).

## What this module provides

**Services**

- `drupal_kit.entity_helper` — high-level entity loading and rendering helpers consumed by display plugins and Twig templates. Facade over the three builders below. `getMediaField()` leaves out media that the current user may not view, so each role that sees the site needs the `view media` permission.
- `drupal_kit.media_array_builder` — builds the documented array shapes for Media and File entities (image, SVG, video, remote video, document, Lottie).
- `drupal_kit.menu_tree_builder` — renders a menu into the documented item shape (active trail, `field_*` enrichment, subtree scoping via `params['root']`).
- `drupal_kit.taxonomy_tree_builder` — builds nested taxonomy term trees.
- `Drupal\drupal_kit\Services\FeatureFlags` (`drupal_kit.feature_flags`) — reads the opt-in flags in the `drupal_kit.feature_flags` config object, the shape core uses for `system.feature_flags`. `enabled('<flag>')` is FALSE unless the module declares the flag **and** the project set it, which is how hook-level behaviour ships opt-in.
- `Drupal\drupal_kit\Services\Resizer` (`drupal_kit.resizer`) — image style + focal point + responsive variant generator. Take the service, or call the static `Resizer::resizer($images, $variants)` facade, which delegates to it and is kept for backwards compatibility. `$variants` is a list of positional tuples, or an orientation map (`landscape` / `portrait` / `square`) that picks its tuples from the image's own aspect ratio — see [Orientation-aware variants](#orientation-aware-variants).
- `drupal_kit.menu_active_trail_resolver` — resolves the active menu trail accounting for entity references and aliases.
- `drupal_kit.twig_extension` — registers Twig functions used by component templates, including the typography-aware translation helpers `_xt` / `__t` / `_nt` / `_nxt` (translate, then pipe through `|typography`). See [Template errors and `|date`](#template-errors-and-date).
- `drupal_kit.typography_twig_extension` — provides the `|typography` Twig filter; delegates to [`parisek/twig-typography`](https://github.com/parisek/twig-typography) and resolves typography config from `{active_theme}/static/typography.yml`.
- `drupal_kit.route_subscriber` — shows the feed page and the item list of [Feeds](https://www.drupal.org/project/feeds) in the admin theme.
- `drupal_kit.vite_manifest` (`Drupal\drupal_kit\Services\ViteManifest`) — gives a library the content-hashed file name of its JS entry from `.vite/manifest.json`. A library opts in with `vite_entry`: the manifest key, or `true` for `src/js/script.js`. A theme with no manifest keeps the path it declares. Rebuild the cache after each build. See [ADR 0002](docs/adr/0002-own-vite-manifest-reader.md).
- `drupal_kit.schedule_announcer` (`Drupal\drupal_kit\Services\ScheduleAnnouncer`) — returns the messages with the planned publish and unpublish date of an entity. Without [Scheduler](https://www.drupal.org/project/scheduler) it returns none.
- `drupal_kit.config_applier` (`Drupal\drupal_kit\Services\ConfigApplier`) — creates (and, opt-in, updates) an explicit list of config objects through the entity/config API, in dependency order. See [Applying config on deploy](#applying-config-on-deploy).
- `drupal_kit.menu_locations` (`Drupal\drupal_kit\Services\MenuLocations`) — resolves a theme-declared menu "slot" (`menu_locations:` in `<theme>.info.yml`) to the menu assigned to it, and returns its items in `EntityHelper::getMenu()`'s shape. One menu per slot in the default language, assigned on the admin form at `/admin/structure/menu/locations`; a genuinely different menu per language is optional, through Drupal's native `config_translation` module. See [Menu locations](#menu-locations).

**Base classes**

- `Drupal\drupal_kit\ComponentBase` — base for component [block plugins](https://www.drupal.org/docs/drupal-apis/block-api/block-api-overview).
- `Drupal\drupal_kit\DisplayBase` — base for [`extra_field`](https://www.drupal.org/project/extra_field) display plugins that render components.

**Twig functions and filters**

| Name | What it does |
| --- | --- |
| `component_*()`, `page_*()` | Render `@component/<name>/<name>.twig` or `@page/<name>/<name>.twig`. |
| `template_exists(name)` | Tells if a template can be found. |
| `__()`, `_x()`, `_n()`, `_nx()` | Translate a string, with a context or a plural. |
| `__t()`, `_xt()`, `_nt()`, `_nxt()` | The same, and then `\|typography`. |
| `uniqueId()` | Gives a random HTML id, unique in the request. |
| `merge_resizer(desktop, mobile, …)` | Merges several `\|resizer` results into one `<picture>` set. An empty result is skipped. |
| `\|resizer` | Gives the responsive files of an image. |
| `\|typography` | Applies the typography rules of the theme. |
| `\|date` | Formats a date in the content language. |
| `\|option_label` | Gives the label of a list field item. |
| `\|country_name` | Gives the name of a country code. |

**What runs with no setting**

- A page that is not published, or has no translation in the current language, shows a warning to the users who may see it. With Scheduler the warning also names the date.
- An anonymous visitor gets no private file (`hook_file_download()` returns `-1`).
- The sitemap of [Simple XML Sitemap](https://www.drupal.org/project/simple_sitemap) leaves out the node path of the front page. See [ADR 0003](docs/adr/0003-sitemap-front-page-filter-is-always-on.md).
- Drupal imports the interface translations that ship in `translations/`.

**Text format filters**

`FilterImage`, `FilterLinks`, `FilterTable`, `FilterTypography`, `FilterYoutube` — [filters](https://api.drupal.org/api/drupal/core!modules!filter!src!Plugin!FilterInterface.php/interface/FilterInterface/11.x) that normalize editor output into PORTA's component shape. `FilterYoutube` embeds a paragraph that holds only a `?v=` link to `youtube.com`, `youtube-nocookie.com` or `youtu.be`; any other link stays text.

### Orientation-aware variants

`|resizer` takes either positional tuples or one orientation map. The map is
recognised by its keys, so a template that never writes one never changes:

```twig
{# tuples — the historical shape #}
{{ image|resizer(['960', '720', '1280', 'crop'], ['480', '360', '', 'crop']) }}

{# orientation map — the image's own aspect ratio picks the bucket #}
{{ image|resizer({
  landscape: [['960', '720', '1280', 'crop'], ['480', '360', '', 'crop']],
  portrait:  [['720', '960', '1280', 'crop'], ['360', '480', '', 'crop']],
  square:    [['800', '800', '1280', 'crop'], ['400', '400', '', 'crop']],
}) }}
```

An image counts as square while its sides differ by no more than 10 %,
inclusive at both edges; otherwise the longer side decides. A bucket that is
absent or empty falls through to `landscape`, so a map carries only the
orientations that actually differ.

An image with no width or height is classified as `landscape`. That is the
ordinary case rather than an edge case: `MediaArrayBuilder` fills the
dimensions only when the file exists and is a valid image, so a remote file, a
missing file or a broken one arrives with neither.

The same call shape works in [`parisek/timber-kit`](https://github.com/parisek/timber-kit)
and in the styleguide preview, so one template renders on every stack.

### Several files per variant (`srcset`)

`|resizer` writes one file per variant. So a picture is soft on a dense display, or larger than a small slot needs. A list of factors adds files of the same cut. It ships empty, and then the output does not change:

```yaml
# drupal_kit.resizer
srcset: [0.5, 2]
```

A variant then gains `srcset`. `src`, `width` and `height` still describe the file of the variant:

```php
[
  'src' => '…/styles/600-400-crop/public/photo.jpg.avif',
  'type' => 'image/avif',
  'width' => 600,
  'height' => 400,
  'media' => '',
  'srcset' => [
    ['src' => '…/styles/300-200-crop/public/photo.jpg.avif', 'width' => 300],
    ['src' => '…/styles/600-400-crop/public/photo.jpg.avif', 'width' => 600],
    ['src' => '…/styles/1200-800-crop/public/photo.jpg.avif', 'width' => 1200],
  ],
]
```

The template prints the list. A template that does not know the key shows the same picture as before:

```twig
<source
  srcset="{{ image.srcset ? image.srcset|map(f => f.src ~ ' ' ~ f.width ~ 'w')|join(', ') : image.src }}"
  {% if image.srcset %}sizes="auto, 100vw"{% endif %}
  type="{{ image.type }}" media="{{ image.media }}">
```

`sizes="auto"` works only on a lazy image whose width does not come from the file. Any other image needs a `sizes` value that describes its slot.

- An additional file never enlarges its source. A factor above the source stops at the source, so a 1000 px upload at a 600 px variant gives 300, 600 and 1000.
- There is no list for `smart_crop`, for an image of unknown size, for the original at the end of the result, and for a source that only the origin of Stage File Proxy has.
- The first render after a change writes the additional files, and the `styles` directory grows with them. Rebuild the cache after the change, because cached pages keep the old markup.

[`parisek/timber-kit`](https://github.com/parisek/timber-kit) gives the same list, so one template serves both.

### Template errors and `|date`

`component_*()` and `page_*()` render `@component/<name>/<name>.twig` or `@page/<name>/<name>.twig`. When that fails, the function writes an error to the `drupal_kit` log channel, with the template path and the exception. The page renders on.

- A missing template gives the message "Component template **name.twig** not found".
- An exception thrown while the template loads or renders (a syntax error, a filter that throws, a missing include) gives "Component template **name.twig** failed to render: `<exception message>`".

Only a user with the `access site reports` permission sees the message, in the `alert` component or, without one, in a bare `<div>`. Everyone else, anonymous visitors included, gets an empty string. It is the permission that opens the log at `/admin/reports/dblog`, so the alert shows nothing that user cannot read there. Render caches already vary by `user.permissions`.

The kit replaces Twig's `|date` filter with one that formats through Drupal's date formatter, so month names follow the content language. It reads a Unix timestamp, a numeric string, a string that `strtotime()` reads, or a `\DateTimeInterface`. `NULL`, `''` and `'now'` mean the current time, as in Twig. Any other value renders an empty string and writes a warning to the `drupal_kit` channel.

## Applying config on deploy

Sites on this stack never run `drush config:import` on deploy — a full import
diffs the *whole* active config store against the repository and would
overwrite production UI edits (menu links, block placement, view filters —
anything an editor changed after launch). `ConfigApplier` and
`kit:config-apply` are the supported alternative: they create (and,
opt-in, update) an **explicit, named list** of config objects through the
same entity API core's own config sync uses — `ConfigEntityStorage::createFromStorageRecord()`
/ `updateFromStorageRecord()` — never a raw `\Drupal::configFactory()->save()`.
That matters for config like `field.storage.*`: going through the entity API
is what creates the database column and refreshes the entity field map, not
just the config object.

Guarantees:

- **Never "everything".** You always name the config objects, directly or
  via a list file (`--names-file`, one name per line, `#` comments allowed).
- **Never deletes.** A config present in the active store but absent from
  your list is left untouched, full stop — it is never even considered.
- **Create-only by default.** An existing config is reported `SKIP-EXISTS`
  unless its name is also in `--update`.
- **Update guard.** Pass `--expect-hash name=<sha256>` (from `ConfigApplier::activeHash()`)
  to refuse an update whose *active* value has drifted from the hash you
  captured — protects a production UI edit you didn't know about.
- **Dependency order.** Names are topologically sorted from each config's own
  `dependencies.config` list (`field.storage.*` before `field.field.*`,
  a bundle before its fields, …) — you don't have to list them in order.
  A dependency that is neither in your list nor already active is reported
  `ERROR`.
- **The ID must match the name.** The entity API saves a config entity under
  the ID in the file, not under the file name. A file to create or update whose
  ID differs from its name (a copy that kept the old ID) is reported `ERROR`.
- **All or nothing only through `applySlice()`.** `apply()` and the CLI write
  every `CREATE`/`UPDATE` entry of the plan, even when another entry of the
  same plan is `ERROR` or `REFUSE`. `applySlice()` writes nothing in that case
  (see below).
- **Idempotent.** Safe to run on every deploy; the second run reports
  `SKIP-EXISTS` for everything it already created.
- **Same UUID as `config/sync`.** A created config entity takes the `uuid` of
  the same name in the sync directory, so every environment creates it with
  the UUID the site exported, and `drush config:status` stays clean. A `uuid`
  in the source file wins. A fresh UUID is used when the sync directory is not
  defined, holds no `uuid` for the name, or another entity of the same type
  already holds that UUID. Simple config and updates are not changed.

### CLI

`dr` is the command line tool of Drupal core (`vendor/bin/dr`). It runs the
commands of the kit without Drush. With Drush 13.7 or later,
`drush kit:config-apply` runs the same command. Drush 15 has no `drush`
command, so use `dr` there.

```bash
# Preview only — prints CREATE / SKIP-EXISTS / UPDATE / REFUSE / ERROR, changes nothing.
dr kit:config-apply --names=paragraphs.paragraphs_type.hero,field.storage.paragraph.field_hero_image,field.field.paragraph.hero.field_hero_image --dry-run

# Apply for real.
dr kit:config-apply --names-file=../config-deploy/hero.txt

# Allow one already-existing config to change, guarded by a hash captured earlier.
dr kit:config-apply --names=language.content_settings.paragraph.hero \
  --update=language.content_settings.paragraph.hero \
  --expect-hash=language.content_settings.paragraph.hero=3f9c…
```

`--config-dir` defaults to `config/sync`. `--format` is `yaml` (the default),
`json` or `table`.

The exit code is 0 even when a row says `ERROR` or `REFUSE`. A deploy script
must read the rows, or use `applySlice()` below, which throws.

### `hook_post_update_NAME()` pattern

The command above is a manual front end for the same PHP API. Call
`applySlice()` from a `hook_post_update_NAME()` in a project module, so a new
paragraph type (or any other config) ships through `drush updb` on deploy, the
same way schema changes do.

A slice is a directory shipped with the module. It holds the exported config
files and a `slice.yml` that names them:

```yaml
# my_project/config/slices/0001_hero/slice.yml
names:                  # required: the config to apply, in any order
  - paragraphs.paragraphs_type.hero
  - field.storage.paragraph.field_hero_image
  - field.field.paragraph.hero.field_hero_image
  - core.entity_view_display.paragraph.hero.default
  - core.entity_form_display.paragraph.hero.default
update: []              # optional: names that may be updated when they exist
hashes: {}              # optional: name => expected sha256 of the active value
                        # of an update name (ConfigApplier::activeHash())
```

```
my_project/config/slices/0001_hero/
  slice.yml
  paragraphs.paragraphs_type.hero.yml
  field.storage.paragraph.field_hero_image.yml
  field.field.paragraph.hero.field_hero_image.yml
  core.entity_view_display.paragraph.hero.default.yml
  core.entity_form_display.paragraph.hero.default.yml
```

The manifest is YAML on purpose. Drupal's `.htaccess` denies `.yml` files but
serves `.txt`, so a list in a `.txt` file under `modules/` is web readable.
`applySlice()` refuses a slice that still holds a `names.txt`, `update.txt` or
`hashes.txt` from the older, project-local layout.

```php
/**
 * Creates the "hero" paragraph type and its fields.
 */
function my_project_post_update_0001_hero(): string {
  $dir = \Drupal::service('extension.list.module')->getPath('my_project') . '/config/slices/0001_hero';
  $plan = \Drupal::service('drupal_kit.config_applier')->applySlice($dir);

  $created = array_column(array_filter($plan, static fn (array $entry): bool => $entry['action'] === 'CREATE'), 'name');
  return $created ? 'Created ' . implode(', ', $created) . '.' : 'Nothing to do.';
}
```

`applySlice()` plans the whole slice first. When any entry is `ERROR` or
`REFUSE`, it throws `UpdateException` before the first write, so `drush updb`
stops with the site unchanged and runs the update again on the next deploy.
`planSlice()` returns the same plan and writes nothing.

The slice plan checks more than `apply()` does:

- An entry whose owner (the first segment of its name, `node` in
  `node.type.hero`) or a `dependencies.module`/`dependencies.theme` extension
  is not enabled is `ERROR`.
- `slice.yml` must be a map with only the keys `names`, `update` and
  `hashes`, and `names` must list at least one config. A list must not repeat
  a name. An empty `update` or `hashes` may be written as `[]` or `{}`: YAML
  decodes both to the same empty PHP array.
- Every `update` name must be in `names`. Every `hashes` key must be an
  `update` name, with a 64-character sha256 as its value. A typo would
  otherwise turn the update guard off without a word.

The plan cannot foresee every failure. A database error while creating a
field table happens during the write, and table creation is not
transactional, so the entries before it stay written.

Re-running `drush updb` on a site that already has the paragraph type is a
no-op: every name comes back `SKIP-EXISTS`. Keep the slice next to the code
that needs it, never in `config/sync`. The site's own export keeps changing
after the update is written; a journaled update must apply what it was
written for.

## Menu locations

A theme declares named "slots" for the menus it renders — header, hamburger,
footer columns. A site builder assigns ONE real menu to each slot on one
admin form. The theme reads the slot's items as data. This is the pattern
WordPress calls `register_nav_menus()`; `MenuLocations` is the Drupal
equivalent.

It replaces a pattern several projects grew independently: a "menu_block"
block plugin placed in a theme region, configured with a per-language menu
select, used only to hand that menu's items to a component template. The
block placement carried no visual meaning — the region was never printed —
so the block was a menu picker wearing a block. `MenuLocations` is that
picker, without the block.

**One menu per slot in the default language.** A menu link
(`menu_link_content`) is itself content-translatable, and
`EntityHelper::getMenu()` already returns the current content language's
translation — that is how every other menu-driven part of this module has
always worked, and it is enough for most sites: one menu, its links
translated. Point the slot at that one menu; translate its links with
content translation, the same as any other translatable content, and leave
the per-language assignment below alone entirely.

A site that genuinely needs a DIFFERENT menu per language — not just
different translated links in the same menu — gets that through Drupal's
own, optional **config_translation** module (see
[Per-language menus](#per-language-menus-optional) below), never through a
second key bolted onto this config. A config-level "menu per language"
layer sitting next to content translation is a second translation
mechanism for the same fact, and the two drift: one theme had a footer
address in `main-en` that read "Example, DE", while `main`'s own German
translation read "Example GmbH, DE" — two independent copies of the same
fact, disagreeing.

### Declaring slots

Add a `menu_locations` key to the theme's `<theme>.info.yml`, machine name to
label, the same shape as `regions:`:

```yaml
menu_locations:
  header_menu: 'Header'
  hamburger_menu: 'Header (mobile)'
  footer_menu1: 'Footer (primary)'
  footer_menu2: 'Footer (secondary)'
  footer_menu3: 'Footer (tertiary)'
```

`MenuLocations::slots()` reads this from the currently **active** theme —
theme negotiation's answer for the request, read through `theme.manager`,
not `system.theme:default`. That matters on a site running more than one
front-end theme (domain-negotiated multi-brand, for instance): each active
theme reads its own declared slots and its own assignment, not always the
site's configured default. An unset key, or a theme with no such key,
returns an empty array — a theme with no `menu_locations` behaves exactly
as one without any menu slots.

### Assigning menus

`/admin/structure/menu/locations` — a local task next to core's own **Menus**
page — lists ONE `<select>` per slot, offering every menu on the site plus
"- None -". No per-language fieldsets: a slot takes one menu, full stop.
Requires the `administer menu` permission, the same one menu_ui itself
requires: assigning a menu to a slot needs no more authority than placing a
menu block does.

Unlike the runtime lookup above, **the form always edits the site's default
(frontend) theme** (`system.theme:default`), never the theme rendering the
admin route it lives on — an admin theme's own `menu_locations` (if it
declared any) has no form of its own. This is deliberate: an editor opening
this page expects to configure the theme visitors normally see, not
whichever theme happens to be active on the admin page they are looking at.
A project running more than one *front-end* theme calls `MenuLocations`
with an explicit `$theme` argument from its own code for the themes this
form doesn't cover.

Saved into config object `drupal_kit.menu_locations`, keyed by theme first —
two themes on one site (a default theme and an admin theme, or a multi-brand
site) can declare the same slot name for unrelated content:

```yaml
locations:
  mytheme:
    header_menu: main
    hamburger_menu: main
    footer_menu1: footer-company
```

An unassigned slot resolves to `NULL` and `items()` returns an empty array.

### Per-language menus (optional)

Install [`config_translation`](https://www.drupal.org/docs/8/core/modules/config-translation)
(a core module, `drush en config_translation`) and a **Translate** local
task appears next to the menu locations form's own tabs. It lists every
enabled language; opening one shows a `<select>` per slot, pre-filled with
the default-language assignment, offering every menu on the site plus
"- None -" — the exact same choice the default-language form makes, on a
per-language override.

This is Drupal's own, native mechanism for translating configuration
(`config_translation`'s `ConfigTranslationFormBase`), not a bespoke
per-language field of this module's own — `config/schema/drupal_kit.schema.yml`
marks the slot value `translatable: true` with a `form_element_class`
(`Drupal\drupal_kit\FormElement\MenuSelect`) that renders as the same kind
of `<select>` the default-language form uses, instead of
`config_translation`'s own default (a plain textfield, wrong for a menu
machine name a translator should pick from a list). Saved as a language
config override — `language.<langcode>/drupal_kit.menu_locations` in config
sync terms — never as a second key in `drupal_kit.menu_locations` itself.

`config_translation` stays entirely **optional**. Nothing in `MenuLocations`
checks whether it is installed or behaves differently based on it —
`menuName()` and `items()` read the assignment through the injected config
factory exactly like any other config value a project might translate, and
`\Drupal\Core\Config\ConfigFactory::get()` transparently returns the
current language's override when one exists (via `language` module's own
`LanguageConfigFactoryOverride`) and the plain default-language value when
none does. A site with `config_translation` never installed sees exactly
that second case, always — no code path here treats its absence as
anything other than "no override exists".

One subtlety worth knowing: that override follows the **interface**
language (`languages:language_interface`), not the content language this
module's menu **items** vary by — core's own `LanguageConfigFactoryOverride`
declares that context, and it is set from the interface language on every
request. On a site where content and interface language are
both negotiated from the same URL path prefix, the two are always equal in
practice and this distinction is invisible. A site where they can diverge
(a multilingual admin UI over otherwise-monolingual content, for instance)
would see the slot **assignment** follow the interface language while the
resolved menu's **items** still follow the content language — two
different translation mechanisms, each answering its own question.

### Reading a slot from a preprocess function

`MenuLocations::items()` returns a slot's items in `EntityHelper::getMenu()`'s
shape — the array a component template already expects:

```php
function mytheme_preprocess_page(array &$variables): void {
  /** @var \Drupal\drupal_kit\Services\MenuLocations $menu_locations */
  $menu_locations = \Drupal::service('drupal_kit.menu_locations');

  $collected = new CacheableMetadata();
  $header_items = $menu_locations->items('header_menu', $collected);
  $hamburger_items = $menu_locations->items('hamburger_menu', $collected);

  $header = [
    '#theme' => 'custom_component',
    '#template' => 'header',
    '#content' => [
      'menu' => $header_items,
      'hamburger_menu' => $hamburger_items,
    ],
    '#cache' => ['keys' => ['mytheme_layout', 'header']],
  ];
  $collected->applyTo($header);
  $variables['header_output'] = $header;
}
```

Pass the **same** `CacheableMetadata` instance across several `items()` calls
that feed one render element — the metadata accumulates once and applies
once, rather than needing a separate `merge()` per call.

`items()` render-caches its own build in the `render` cache bin, keyed by
theme, slot AND the resolved menu name (so a reassignment is reflected
immediately rather than serving the old menu from a stale entry). The
`languages:language_content` cache context on the entry — carried by the
menu's own cache metadata, not by the assignment — is what makes the SAME
key correctly serve a different translation per language: the entry varies
by content language because `EntityHelper::getMenu()`'s own output does, not
because of anything MenuLocations adds. A cache hit carries the same tags,
contexts and max-age the original build had, so a cached slot is
indistinguishable from a fresh one to the caller.

### Change log (optional)

A wrong menu in a header or footer changes every page of the site. With
the `menu_locations_log` flag in `drupal_kit.feature_flags` on, the
module writes one `notice` entry to the `drupal_kit` log channel for each
real change to an assignment:

```
header (en) [mytheme]: main-en -> main-de, by editor (uid 5)
```

The entry names the slot, the language, the theme, the old and the new menu,
and the user. One listener covers the form, the Translate tab and a direct
config write such as `drush config:set`. A save that changes no assignment
writes nothing. A change without a logged-in user (drush, an update hook)
reads `by anonymous (cli)`. Removing a language override reads
`main-de -> (inherited)`. A slot with no menu reads `(none)`.

The flag is on by default, on a fresh install and, through an update
function, on a site that already had the module enabled. A site that does not
want the entries sets `menu_locations_log: false` in `drupal_kit.feature_flags`.
The log itself adds the IP address, the time and the request, so the module
does not add them again.

`dblog` keeps 100000 rows by default and then drops the oldest. A site that
needs a permanent record sends the `drupal_kit` channel to `syslog` or
another log service. That is site configuration, not module code.

### Migrating from a menu-block-in-a-region theme

A theme that placed a `menu_block`-family plugin in a region only to pick a
menu moves the assignment into config with a `post_update` hook, then
deletes the blocks:

```php
/**
 * Move menu-picker block config into drupal_kit.menu_locations.
 */
function mytheme_post_update_menu_locations(): void {
  $region_to_slot = [
    'header_menu' => 'header_menu',
    'hamburger_menu' => 'hamburger_menu',
    'footer_menu1' => 'footer_menu1',
    'footer_menu2' => 'footer_menu2',
    'footer_menu3' => 'footer_menu3',
  ];

  $theme = \Drupal::configFactory()->get('system.theme')->get('default');
  $config = \Drupal::configFactory()->getEditable('drupal_kit.menu_locations');
  $locations = $config->get('locations') ?? [];

  $default_langcode = \Drupal::languageManager()->getDefaultLanguage()->getId();
  $blocks = \Drupal::entityTypeManager()->getStorage('block')->loadByProperties([
    'theme' => $theme,
  ]);
  foreach ($blocks as $block) {
    $region = $block->getRegion();
    if (!isset($region_to_slot[$region])) {
      continue;
    }
    // The old block config carried one menu PER LANGUAGE. Content
    // translation replaces that: point the slot at the site's default
    // language's menu, and translate that menu's LINKS from there on —
    // never assign the other languages' separate menu copies. If those
    // copies diverged from the default (see the drift example above), that
    // divergence is now a content-translation task, not a config choice.
    $per_language_menu = $block->get('settings')['menu'] ?? [];
    $locations[$theme][$region_to_slot[$region]] = $per_language_menu[$default_langcode] ?? reset($per_language_menu) ?: NULL;
    $block->delete();
  }

  $config->set('locations', $locations)->save();
}
```

Add the theme's `menu_locations:` key to its `.info.yml` in the same
release, and remove the preprocess helper that read the region-only-for-menus
blocks once every slot reads
through `MenuLocations` instead. Translate the KEPT menu's links for every
other language the site needs, through the normal content translation UI —
`/admin/structure/menu/manage/<menu_name>` → *Translate* on each link — and
delete the other languages' now-redundant menu copies once their content is
confirmed to be folded into the kept menu's translations.

### A site that already had drupal_kit enabled

`config/install/drupal_kit.menu_locations.yml` only runs on a fresh
`drush en drupal_kit` — a site that had the module enabled *before* this
feature shipped never gets the config object through that path, and
`drush updb` alone reports nothing pending for it (there is no schema
change). `drupal_kit_post_update_menu_locations()` is the fix: it runs on
the next `drush updb` on any site, and creates `drupal_kit.menu_locations`
(as an empty `locations: {}`) if, and only if, it does not already exist —
a fresh install, or a site that already ran this update, gets
`SKIP-EXISTS` and nothing changes. It uses `ConfigApplier` against the
module's own `config/install` directory, the same `hook_post_update_NAME()`
pattern documented above.

Both the service and the form already tolerate the config object being
entirely absent (not just empty) without this update — every read goes
through `?? []` / `?? NULL`, and Drupal's config system itself returns an
empty `Config` object for a name nothing has saved yet, never `NULL` — so a
site that has not run `drush updb` yet sees exactly the same behavior as
one that has: every slot resolves to "nothing assigned".

## Front page per language

An editor picks the front page of each language in a field of a config page, instead of a site owner in the translation of the site settings. It ships off.

1. Add an entity reference field, for example to nodes, to a config page type. With the context "Language" the type has a page per language; without a context one page serves all languages.
2. Name the type and the field, and turn the flag on:

```yaml
# drupal_kit.front_page
config_page_type: global_settings
field: field_front_page

# drupal_kit.feature_flags
front_page_per_language: true
```

The kit overrides `system.site:page.front` for the reader only. So the address of the language (`/`, `/cs`), "is front page", the breadcrumb, the redirect from the page's own address (Redirect module) and the sitemap follow the field, and a config export does not change. The picked page wins over a translated `page.front`; a `$config` line in `settings.php` wins over both.

The setting of the site stays when the field is empty, or when the page is deleted, not published, not translated into that language or closed to an anonymous visitor. A type with another context, such as a domain, is not supported. The fallback language of a config page type is not followed: a language with no page of its own gets the setting of the site.

A change of the field clears the cached front page, and so does a picked page that is published, unpublished, translated or deleted. Other pages stay cached. If the lookup fails, the setting of the site counts and the log has the error. The sitemap follows at its next generation.

## dataLayer

One thin layer that replaces the `custom_datalayer` module each site used to carry. It pushes the objects a tag manager reads onto `window.dataLayer`. It ships off: nothing is sent until a site turns the flag on.

```yaml
# config/sync/drupal_kit.feature_flags.yml
datalayer: true
```

With the flag on and every setting at its default, the layer sends one thing: `generate_lead` after a webform submission. A site adds the rest one switch at a time in `drupal_kit.datalayer`:

| Setting | Default | What it adds |
| --- | --- | --- |
| `status_codes` | `false` | `{statusCode: 403}` or `{statusCode: 404}` on the error pages |
| `page_context` | `false` | `drupalSettings.drupal_kit.datalayer.page`: `type`, `name`, `id` of the current node |
| `click_events` | `false` | A click on an element with a `gtm-event-*` class pushes an event |
| `lead_form_data` | `all` | Which submitted values the lead carries: `all`, `none`, or `keys` |
| `lead_form_keys` | `[]` | The submission keys sent when `lead_form_data` is `keys` |

### The lead

A completed webform submission becomes:

```js
{event: 'generate_lead', form_type: '<webform id>', form_data: {…}}
```

It reaches the page two ways. A webform that redirects carries `?token=` to its confirmation page, and the layer builds the push there. A webform that confirms inline gets the push in its AJAX response, and `js/datalayer.js` applies it. Both are built by one call, so the event name, the form type and the values are decided in one place.

`form_data` carries the values the visitor typed: names, e-mail addresses, phone numbers, messages. They go to the tag manager and on to every tag in the container. `all` keeps a container that reads them working. Set `none`, or `keys` with a list, to send only what the tags use.

### Click events

With `click_events` on, a click inside an element with a `gtm-event-foo-bar` class pushes `{event: 'foo_bar'}`. Each `data-gtm-*` attribute becomes a key (`data-gtm-item-id="7"` becomes `item_id: "7"`) and overrides the page context.

```twig
<a href="/pdf" class="gtm-event-download" data-gtm-file-name="brochure">Download</a>
```

### Adding your own pushes

Do not edit the layer. Subscribe to one of two events.

`DataLayerEvents::COLLECT` runs on every page build. Add a push, add page context, and say what the push depends on:

```php
public function onCollect(DataLayerCollectEvent $event): void {
  $node = $event->routeMatch()->getParameter('node');
  if ($node instanceof NodeInterface && $node->bundle() === 'product') {
    $event->add(['event' => 'view_item', 'item_id' => $node->id()]);
    $event->cacheability()->addCacheableDependency($node);
  }
}
```

The page is cached. A push that reads the session, a cookie or a query argument has to declare it through `$event->cacheability()`, or a cached page shows it to the wrong visitor or not at all. This is why the layer has no "push on the next page" helper: a flag in the session cannot be delivered correctly through a cached page, and each site that needs one has to decide what to do about that.

`DataLayerEvents::LEAD` runs once for each completed submission. Rename the event for a container that expects an old name, change the form type or the data, or suppress the push:

```php
public function onLead(DataLayerLeadEvent $event): void {
  if ($event->webformId() === 'newsletter') {
    $event->setEvent('newsletterSubmitted');
  }
}
```

The values a LEAD subscriber sees are already filtered by `lead_form_data`. The event also carries the submission, for a subscriber that needs more than the values the site chose to send. A site that sends no values can add back one field:

```php
public function onLead(DataLayerLeadEvent $event): void {
  $event->setFormData(['topic' => $event->submission()?->getElementData('topic')]);
}
```

The submission holds every value, so a subscriber that reads from it decides for itself what leaves the site.

On the redirect path the page that carries the lead is cached. The layer already makes it depend on the submission, its webform and its source entity. A subscriber that reads anything else adds a tag through `$event->cacheability()`, as a COLLECT subscriber does.

### Migrating from a site-local `custom_datalayer`

1. Turn the flag on and set the switches so the output matches what the site sends today. A site that sends only the lead changes nothing but the flag.
2. Move the site's own events into a subscriber.
3. Uninstall `custom_datalayer`, then delete its code. While that module is installed, this layer sends nothing and the status report shows a warning, so the two never send every lead twice.

Drupal cannot uninstall a module whose code is gone. Uninstall it in a deploy that still has the code, or in the same deploy before the code is removed.

## Paragraph components (`drupal_kit_paragraphs`)

The `drupal_kit_paragraphs` submodule maps a Paragraph to its Twig component from the component definition (`<component>.yaml`). It needs Paragraphs. Enable it, then turn on the `paragraph_component` extra field on the view display of each paragraph bundle. Never enable it on a display that also shows another component display.

The generic rules read the `fields` tree of the definition. A field with `role: field` maps. `drupal.field` names the Drupal field; without it the name is `field_<key>`. `EntityHelper` picks the formatter from the real field definition. A definition that says `multiple: false` on a many-value field gets a bare value when the field holds one value, and a list when it holds two or more. A template must handle both. A node with child `fields` (a list of referenced entities) ignores `multiple: false` and always gives a list.

### PHP for one component: `<component>.php`

When the definition is not enough, put a file next to the template and the definition:

```text
article-video/
  article-video.twig
  article-video.yaml
  article-video.php
```

The Components registry picks the folder, so the active theme wins over a base theme, and a base theme wins over a module. The file is not a class. It has no namespace. It has no top-level code. It returns a Closure or an array:

```php
<?php

use Drupal\drupal_kit\Services\EntityHelper;
use Drupal\drupal_kit_paragraphs\Mapping\MappingContext;
use Drupal\drupal_kit_paragraphs\Mapping\ParagraphMapping;

return static function (ParagraphMapping $mapping, MappingContext $context, EntityHelper $fields): void {
  $paragraph = $context->getParagraph();
  $image = $fields->getMediaField($paragraph, 'image');
  $media = $fields->getMediaField($paragraph, 'media');
  $mapping->set('video', $media['iframe'] ?? NULL);
  $mapping->set('image', !empty($image) ? $image : ($media['image'] ?? NULL));
};
```

- A Closure is the `alter` step. It runs after the generic mapping.
- An array may hold `alter` and `replace`. `replace` is `Closure(ParagraphInterface $paragraph, string $viewMode, EntityHelper $fields, MappingContext $context): ParagraphMapping`. It builds the data instead of the generic rules. The framework fields (container, heading, wrapper_id, wrapper_classes, spacing, border) are set first, and the data of `replace` merges over them, so they stay unless the step sets them.
- `$context->service('id')` gives any other service.
- The closures have no class scope and no `$this`: `self::` and `static::` do not work.
- After the file, `hook_drupal_kit_paragraph_mapping_alter()` and `hook_drupal_kit_paragraph_mapping_COMPONENT_alter()` run: modules first, then the theme chain.
- A component with `role: query` fields and no such file renders the `alert` component and writes a log warning, because nothing would fill those fields.
- A missing definition, a malformed definition and a broken file also render the alert and write a log entry. Any other exception from your code passes through.

What the loader checks before it includes the file (the file never runs if a check fails): the first token is `<?php`; before the first `return` there may be only whitespace, comments, `declare(strict_types=1);` as the first statement, and `use` statements; no named function, class, interface, trait, enum or namespace appears anywhere. It also refuses a file that prints anything, at any output buffer level, and a file that changes the buffer level.

Limits you should know:

- Only a syntax error (`ParseError`) is recoverable. A redeclared function or class is a fatal error that PHP cannot catch. The loader refuses named declarations for that reason, but run `php -l` on `templates/**/*.php` in CI as well.
- `exit` or `die` in the file ends the request. Do not use them.
- A sub theme that copies only the `.twig` and `.yaml` of a component silently loses the `.php` of the base theme. Copy all three files, or none.
- A Fiber that suspends while a mapping runs is not supported.

### Commands

Each command runs with `dr`, and with `drush` from Drush 13.7 on. Drush 15 has only `dr`. `--format` is `yaml` (the default), `json` or `table`.

| Command | What it does |
| --- | --- |
| `drupal-kit:paragraph-map <id>` (`dkpm`) | Explains how one paragraph maps to its component: the files, the content keys, the step that wrote each key, and the cache metadata. Changes nothing. Options: `--view-mode`, `--langcode`. |
| `drupal-kit:paragraph-switch <bundle> component\|legacy` (`dkps`) | Swaps the extra field on the view display of a paragraph bundle, and back. Options: `--dry-run`, `--view-mode`, `--legacy-field`. |
| `drupal-kit:lint-components [folders]` (`dklc`) | Checks the component PHP files against the rules above, for CI. Fails when a file breaks them, and when it finds no file. The default folder is `themes/custom`. |

### Deny direct requests

The loader cannot stop a web server from running a component file when someone requests its URL. Because of the checks above, such a request runs only the `return` expression, which builds closures and prints nothing. Still, deny it at the web server. The loader only ever includes the fixed `<component>.php` name, never the `.twig` or `.yaml`.

Drupal core's `web/.htaccess` already denies direct `.php` requests under folders (the rule `RewriteRule "^(.+/.*|autoload)\.php($|/)" - [F]`). The Apache rule below is only for servers that do not use that file. The real exposure is an nginx configuration that sends every `.php` file to PHP-FPM. No test in this repository covers the server rule; check it by requesting a component file on your site and expecting 403 or 404.

Apache, scoped to the folder that holds the components (an `.htaccess` file there, or the same rule in a `<Directory>` block of the vhost):

```apache
<FilesMatch "\.php$">
  Require all denied
</FilesMatch>
```

nginx, before the PHP location. It covers themes and modules:

```nginx
location ~* ^/(themes|modules)/.+\.php$ {
  deny all;
}
```

## Paragraphs per language (`drupal_kit_paragraphs_i18n`)

The languages of a page share one list of paragraphs, and each language translates the texts in it. This submodule lets one language leave the shared list, while the page stays one node:

| Mode | The language shows |
| --- | --- |
| `default` | its translation of the shared paragraphs |
| `modify` | paragraphs of its own, which start as a copy of what it showed |
| `source` | what another language of the page shows |

It needs Paragraphs. Enable it, then add these fields to the content type, all translatable:

| Field | Type | Holds |
| --- | --- | --- |
| `field_paragraphs_i18n` | Entity reference revisions to Paragraph | the own paragraphs |
| `field_paragraphs_i18n_type` | List (text): `default`, `modify`, `source` | the mode |
| `field_paragraphs_i18n_source` | a field whose main property is `value` | the language for `source`; without this field the mode is not offered |

The shared list is `field_paragraphs` and is not translatable. Use the widget "Own paragraphs of a language" for `field_paragraphs_i18n`: the widget of Paragraphs offers no add button in a translation.

Everyone who may edit the page gets the tab "Paragraphs per language" on the page. Each switch first shows what changes, then saves a new revision. The way back to `default` empties the own list; the paragraphs stay in the revisions of the page.

The renderer must ask the service which paragraphs to show:

```php
use Drupal\drupal_kit_paragraphs_i18n\TranslationModes;

$modes = \Drupal::service(TranslationModes::class);
$paragraphs = array_filter($modes->shown($node), static fn ($paragraph) => $paragraph->isPublished());
```

`shown()` also returns the unpublished paragraphs, because the admin pages need them. So a renderer must leave them out, as `EntityHelper::getEntityReferenceField()` does.

Each paragraph comes in the language to show. In the mode `source` that is not the language of the page, so read what is inside a paragraph in that language too:

```php
$children = $fields->getEntityReferenceField($paragraph, 'items', [
  'return_format' => 'array',
  'langcode' => $modes->source($node),
]);
```

Without `langcode`, or with NULL, the children come in the current content language. `mapFields()` and the components of `drupal_kit_paragraphs` do not know the source, so with them the children stay in the language of the page: map such a field by hand. A paragraph whose type has no translations comes as it is, in every language.

A published language never shows a source that is not published. The switch refuses it. When the source is unpublished later, the language shows the shared paragraphs until the source is published again, and the tab says so. The tab also refuses to take or copy the paragraphs of a language that the user may not view. Code that calls `change()` must check that access itself.

Limits: the switch works on the whole list, not on one paragraph. The default language always shows the shared list. A new translation starts with `default`. A language with an unpublished draft cannot switch. On a page with a workflow the switch keeps the state of the page, so the user needs a transition that allows it.

What to know before a site uses it:

- Keep `field_paragraphs_i18n_type` and `field_paragraphs_i18n_source` off the edit form of the page. An edit there skips the copy and the rules of the switch.
- The own list shows on the edit form only in a language with own paragraphs.
- Paragraphs shows a warning about a translatable paragraph field on the language settings page. Here the field is translatable on purpose.
- A new translation always starts with `default`, so the values that a call of `addTranslation()` gives to these fields are dropped. Set them after it.
- A language goes back to `default` when the page loses the language that it takes from.
- Entity Reference Revisions does not delete the own paragraphs of a deleted page, because the field is translatable.

## Optional integrations

The following modules are optional. When a module is absent, its code path does nothing.

Contrib (install via Composer):

- [`drupal/address`](https://www.drupal.org/project/address) — address fields in `EntityHelper`.
- [`drupal/commerce`](https://www.drupal.org/project/commerce) — `commerce_product` entities and `commerce_price` fields in `EntityHelper`.
- [`drupal/double_field`](https://www.drupal.org/project/double_field) — `double_field` fields in `EntityHelper`.
- [`drupal/focal_point`](https://www.drupal.org/project/focal_point) — the `crop` style of `|resizer` cuts around the focal point. Without it, around the centre.
- [`drupal/geofield`](https://www.drupal.org/project/geofield) — `geofield` fields in `EntityHelper`.
- [`drupal/office_hours`](https://www.drupal.org/project/office_hours) — `office_hours` fields in `EntityHelper`.
- [`drupal/paragraphs`](https://www.drupal.org/project/paragraphs) — needed by the submodules `drupal_kit_paragraphs` and `drupal_kit_paragraphs_i18n`.
- [`drupal/scheduler`](https://www.drupal.org/project/scheduler) — the planned publish and unpublish date in the warning on a page.
- [`drupal/simple_sitemap`](https://www.drupal.org/project/simple_sitemap) — the sitemap leaves out the node path of the front page.
- [`drupal/stage_file_proxy`](https://www.drupal.org/project/stage_file_proxy) — `|resizer` also gives the addresses of files that only the origin has.
- [`drupal/webform`](https://www.drupal.org/project/webform) — webform fields in `EntityHelper`, and the lead of the [dataLayer](#datalayer).

Drupal core (enable via `drush en …`):

- [`comment`](https://www.drupal.org/docs/8/core/modules/comment) — comment entity support (`comment_body` field on Comment entities).
- [`config_translation`](https://www.drupal.org/docs/8/core/modules/config-translation) — a different menu for each language. See [Per-language menus](#per-language-menus-optional).

Drupal core patches (apply via [`cweagans/composer-patches`](https://github.com/cweagans/composer-patches)):

- [drupal.org#2466553](https://www.drupal.org/project/drupal/issues/2466553) — adds `menu.language_tree_manipulator` to Drupal core. When applied, `EntityHelper::getMenu()` filters menu links by the current content language. When absent, the filter step is silently skipped and menu items for all languages appear — on multilingual sites the status report (`/admin/reports/status`) shows a warning so the gap is visible.

## Local development

Local environment is [DDEV](https://ddev.com/) — pinned to PHP 8.3 in `.ddev/config.yaml`, the lowest version that the kit supports. CI runs the tests on PHP 8.3 and 8.4. The database container is omitted; kernel tests use sqlite in-memory.

```bash
ddev start
ddev composer install
ddev exec scripts/dev-link-module.sh   # symlink module into web/modules/contrib + bridge web/autoload.php
ddev exec vendor/bin/phpunit
```

`scripts/dev-link-module.sh` resolves paths relative to where it runs, so it must be invoked inside the container — otherwise the symlinks point to host paths the container can't see.

### Tests

Tests are self-contained — Composer scaffolds Drupal via [`installer-paths`](https://github.com/composer/installers); PHPUnit bootstraps from `web/core/tests/bootstrap.php`.

```bash
ddev exec vendor/bin/phpunit --testsuite unit
ddev exec vendor/bin/phpunit --testsuite kernel
```

### Coverage

`ddev coverage` is a custom command (defined in `.ddev/commands/web/coverage`) that runs PHPUnit with `xdebug.mode=coverage` and emits both clover XML and a textual summary:

```bash
ddev coverage
ddev coverage --filter ResizerTest   # any phpunit args pass through
```

CI uses the same flags so local + CI numbers stay aligned.

### Step-debugging

```bash
ddev xdebug on    # loads xdebug in debug mode; listen on host port 9003
ddev xdebug off   # debug mode is a heavy perf hit; keep it off by default
```

See [CONTRIBUTING.md](CONTRIBUTING.md) for how to add tests and the unit-vs-kernel decision tree.

### Without DDEV

DDEV is the canonical local environment, but the repo doesn't hard-depend on it — CI runs vanilla `composer install` + `vendor/bin/phpunit` against PHP 8.3 and 8.4 from the [shivammathur/setup-php](https://github.com/shivammathur/setup-php) GitHub Action. If you prefer host-PHP, use one of these versions. The repo has no `composer.lock` on purpose, see [ADR 0001](docs/adr/0001-no-composer-lock.md).

## Releasing

Tag-driven; published on [Packagist](https://packagist.org/packages/parisek/drupal-kit), which syncs tags automatically via the GitHub webhook. Version bumps follow Conventional Commits, the public-API surface and deprecation lifecycle are defined in [RELEASING.md](RELEASING.md) — read it before tagging.

**Distribution scope:** `composer require` ships the module, its submodules, `config/`, `js/`, `templates/`, `translations/` and `docs/`. The tests and the development files stay out (`export-ignore` in `.gitattributes`).

## Related projects

Part of the **PORTA** ecosystem:

- [`parisek/timber-kit`](https://github.com/parisek/timber-kit) — the WordPress counterpart: shared Timber/ACF infrastructure for PORTA themes.
- [`parisek/twig-typography`](https://github.com/parisek/twig-typography) — framework-agnostic typography Twig extension that powers our `|typography` filter.

## License

[GPL-2.0-or-later](https://spdx.org/licenses/GPL-2.0-or-later.html). See [`LICENSE`](LICENSE).
