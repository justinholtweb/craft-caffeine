# Changelog

All notable changes to Caffeine are documented here.

Caffeine follows [semantic versioning](https://semver.org). The major version tracks Craft, so
5.x supports Craft 5 — the same convention the rest of the family uses.

## 6.0.0-beta.3 — 2026-12-06

Everything in 5.4.0 below, for Craft 6: *One artifact per site* (`perSite`), the `site` option on
`{% caffeine %}` and the `algolia-json` endpoint, and the faster manual facet sort. Commands are
the Artisan ones, so `php artisan caffeine:artifact:publish` reports each site.

### Changed

- The fragment endpoint re-renders on the site the page was rendered on. Craft 6 sets the locale
  with it.

## 5.4.0 — 2026-12-06

Multi-site support, from [#7](https://github.com/justinholtweb/craft-caffeine/issues/7).

### Added

- *One artifact per site* (`perSite`), an index setting, off by default. The index publishes an
  artifact for each site it builds, under `<handle>/site-<id>/`, and a `{% caffeine %}` block
  reads the one for the site it is rendered on. A visitor on a second-language site gets that
  site's titles, URLs and facet values, counted over that site's records, rather than every
  site's records side by side. `artifact.facets` is per site too. Switching it doesn't rebuild
  records: with `autoUpdate` on it publishes straight away, and until it has, each site reads the
  artifact holding every site. Turning it on moves the pointer URL, so clear any full-page cache;
  the old pointer is kept for 24 hours. See "Multi-site" in `docs/TWIG.md`.
- A `site` option on `{% caffeine %}`, taking a handle, an id or a site, to show another site's
  results. A site the index isn't built for is answered from the primary site's artifact, and the
  log says so.
- A `site` parameter on the `algolia-json` endpoint (`/caffeine/search/<handle>?site=de`).
- `caffeine/artifact/publish`, `status`, `versions` and `verify` report each site of an index that
  publishes per site, and the control panel shows each site's version and pointer. The record
  preview and the query playground have a site picker.

### Changed

- The fragment endpoint re-renders on the site the page was rendered on, in its language, even when
  its own URL doesn't identify the site. Tokens issued by earlier versions behave as before.

### Fixed

- A facet with a manual value order sorted its buckets in time that grew faster than the square of
  its value count, which made a facet with thousands of listed values cost seconds per request
  ([#5](https://github.com/justinholtweb/craft-caffeine/issues/5)). Both engines now look up each
  value's position once. For 11,401 values the JavaScript engine sorts in 2 ms instead of 255 ms.

## 6.0.0-beta.2 — 2026-11-20

### Changed

- The changelog is now shared between the Craft 5 and Craft 6 branches, so each lists both release lines.

## 6.0.0-beta.1 — 2026-11-19

Caffeine for Craft CMS 6, rebuilt as a native Craft 6 plugin. It runs on Laravel and has no
dependency on the Yii 2 adapter. Craft 6 is in beta, and so is this release. Update to Caffeine
5.3.0 before upgrading Craft, and see [the upgrade guide](https://github.com/justinholtweb/craft-caffeine/blob/6.0.0/UPGRADING.md).

The query engines, the artifact format and the front-end runtime are unchanged, so published
artifacts, templates and front-end code keep working. Both engines still pass the shared
conformance suite.

### Added

- A `caffeineSearch` GraphQL query (Pro), with a scope per index in each schema's permissions.
  `hits`, `facets` and `facetsStats` use a new `CaffeineJSON` scalar.
- Settings for the control-panel sidebar item: its label, and its icon, from Craft's icon picker
  or as pasted SVG, which is sanitised before it's drawn.
- A Tools screen for each index, with *Update stale records*, *Rebuild everything* and *Publish
  now*, plus the record preview and query playground (Pro).

### Changed

- Requires Craft CMS 6 and PHP 8.5.
- Console commands are Artisan commands (`php artisan caffeine:index:build`). The Caffeine 5 names
  (`caffeine/index/build`) still work as aliases.
- The PHP namespace is `JustinHoltWeb\Caffeine` (was `justinholtweb\caffeine`), with `Services`,
  `Models`, `Sources`, `Extractors` and `Search` capitalised.
- Caffeine's events are Laravel events: `RegisterSources`, `RegisterExtractors`, `DefineIndex` and
  `DefineSourceQuery` in `JustinHoltWeb\Caffeine\Events`, registered with `Event::listen()`.
  Their payloads are unchanged.
- The control-panel screens are rebuilt with Craft 6's UI. Plugin settings moved to the standard
  plugin settings screen.
- *Filesystem* is now *Filesystem disk*, the name of a Laravel disk. Craft's upgrade turns each
  filesystem into a disk with the same name, so the setting carries over.
- Fragment tokens are encrypted with the app key instead of signed with the security key. Tokens
  in pages cached before the upgrade stop working; the page falls back to full page loads until it
  is re-rendered.
- Logs go to `storage/logs/caffeine-*.log` through a Laravel log channel.
- Publishing, update and OPcache locks use Laravel's cache locks, with a time limit so a crashed
  process can't hold one forever.
- `UpdateJob` is a Craft 6 queue job; requeueing dispatches a new delayed job.

### Removed

- The category and tag sources. Craft 6 has no categories or tags; convert them to entries before
  upgrading Craft, and point the index at those entries.
- The Commerce product source is inactive until Commerce 6 is released.

### Fixed

- The client transport's hit template escapes single quotes and backticks, and a hit value that
  lands in a link or image as a `javascript:`, `vbscript:` or `data:` URL is replaced with `#`.

## 5.3.2 — 2026-11-20

### Changed

- The changelog is now shared between the Craft 5 and Craft 6 branches, so each lists both release lines.

## 5.3.1 — 2026-11-19

### Security

- The `client` transport's hit template (`<template data-caffeine-hit>`) escaped double quotes but
  not single quotes or backticks, so a hit value placed in a single-quoted attribute could break
  out of it. It now escapes both. A hit value that lands in a link, image or form URL as a
  `javascript:`, `vbscript:` or `data:` URL is replaced with `#`. Sites whose editors can't be
  trusted with arbitrary text, or whose indexes include user-submitted content, should update.
  The `htmx` and `algolia-json` transports render hits in Twig or in your own code, and aren't
  affected.

## 5.3.0 — 2026-10-25

Server-side performance for large catalogues on the `htmx` transport, from the load test in
[#5](https://github.com/justinholtweb/craft-caffeine/issues/5). Measured on a catalogue of that
shape — 37,272 products, 134 facets, descriptions — decoding the artifact on each request went from
2.1 s and 967 MB to 0.5 s and 217 MB, or to nothing with the new OPcache setting, and an unrefined
listing from 155 ms to 17 ms. `tests/bench/heavy-catalogue.php` reproduces the numbers.

### Added

- *Keep artifacts in OPcache* (`cacheArtifacts`), off by default. The decoded artifact is written
  once per publish as a PHP file that OPcache holds in shared memory, so a request reads it
  without reading or decoding anything. It needs OPcache memory for the whole artifact — about
  180 MB for the catalogue above — and Caffeine checks that OPcache actually holds the file,
  logging a warning and decoding as before when it does not. See "Large catalogues" in
  `docs/TWIG.md`.
- With `shardPayload` on, a server render no longer reads the payload shard. Publishing writes a
  small server-only lookup file beside the shards (object ids and a hash of each payload), and
  the server loads the payloads for the page of hits it renders from the records table in one
  query. A record rebuilt or removed since the publish fails its hash check and is served from
  the payload shard, so the server still shows exactly what was published. For the catalogue
  above that is 179 MB per request instead of 217 MB, and the payloads stay out of OPcache when
  *Keep artifacts in OPcache* is on. See §5.1 of `docs/ARTIFACT.md`.
- `Builder::EVENT_DEFINE_SOURCE_QUERY`, fired with the query a build loads elements with, so an
  index can eager-load the variants and relations its mapping reads. See `docs/EXTENDING.md`.
- `caffeine/index/build --all --workers=N` splits a full build across N processes by element
  id. Records are pruned once, after every worker finishes, and not at all if one fails.
- A "Large catalogues" section in `docs/TWIG.md`, including when to give each product type its own
  index plus one index for site-wide search.

### Changed

- The server no longer holds each facet's record → values map. Decoded, it was one PHP array per
  record per facet, most of the memory on a catalogue with many facets. Token postings are held as
  flat lists for the same reason. `Artifact::$tokenPostings` is replaced by `$tokenIds`,
  `$tokenWeights` and `$tokenOffsets`, with `tokenPostings(int $token)` and `records(string $facet)`
  to rebuild the old shapes. `toArray()` still returns the old shape.
- Facets are counted from their postings rather than by walking every record in the base set once
  per facet, so a facet that only one product type carries costs a query in proportion to the
  products carrying it. A facet with no refinement of its own now reuses the result as its base
  set instead of recomputing it. Both engines, with a new conformance fixture covering each route
  a count can take. Facet stats are now summed in value order in both engines (QUERY_SPEC §3.3).
- The artifact format is unchanged, and a browser still running the previous runtime keeps
  working. A sharded index gets its lookup file on its next publish (its checksum now includes
  the lookup, so that publish is not skipped as unchanged); until then the server reads the
  payload shard as before. Run `caffeine/artifact/publish` to get it straight away.
- `caffeine/index/build --all` shows a real ETA instead of a nonsense one.

## 5.2.0 — 2026-10-20

### Added

- `Indexes::EVENT_DEFINE_INDEX`, so a plugin or module can add attributes and sortings to an
  index as it loads. Facets can then come from content editors manage, instead of from project
  config. What a handler adds is never saved to project config.
  ([#4](https://github.com/justinholtweb/craft-caffeine/issues/4))
- `Indexes::invalidate()`, which marks an index's records dirty and schedules an update, for a
  module whose attribute set just changed.
- `Indexes::getStoredByHandle()` / `getStoredByUid()` / `storedByUid()`, which return a definition
  exactly as project config stores it. The index edit screen now uses these.

### Changed

- Each publish records a fingerprint of the definition it was built from. A dirty build compares
  it with the current definition first and rebuilds every record when they differ, so a change in
  what a module adds is caught without `--all`. Artifacts published before this release have no
  fingerprint and are left alone until their next publish. Requires a database migration.

## 5.1.0 — 2026-10-18

The same code as 5.0.1, under the version it should have had. 5.0.1 added features, which calls
for a minor release, not a patch. Nothing changed between them, so upgrading from 5.0.1 is a
no-op.

## 5.0.1 — 2026-10-15

### Added

- A `filters` option on `{% caffeine %}` for refinements that always apply and stay out of the
  URL, so a category or brand page can share the shop's listing template. Fixed buckets come back
  with `fixed: true`. ([#2](https://github.com/justinholtweb/craft-caffeine/issues/2))
- `caffeine/index/prune-orphans`, which runs the same cleanup as Craft's garbage collection on
  demand. ([#3](https://github.com/justinholtweb/craft-caffeine/issues/3))

### Changed

- Garbage collection now also deletes content-addressed files in an index's publish directory
  that no ledger row lists and the live pointer does not name, such as files left behind by a
  database restore, plus temporary files from interrupted writes that are over an hour old.
- Publishing, pruning and the sweep take a per-index lock, so two publishes of the same index no
  longer race each other.

### Fixed

- Clicking a facet link in Chrome or Edge, which focus links on click, no longer leaves its
  region unchanged. Only a region with a text field being typed into is skipped, and focus goes
  back to the same control after the swap. Back and Forward are fixed by the same change.
  ([#1](https://github.com/justinholtweb/craft-caffeine/issues/1))
- A page passing a refinement through `params` that wasn't in its URL no longer re-fetches its
  results on every load; use `filters` for this instead.
  ([#2](https://github.com/justinholtweb/craft-caffeine/issues/2))
- Deleting an index through project config now removes its records, ledger rows and published
  files, and changing one marks its records dirty. Both handlers read the index uid from the
  wrong key and returned without doing anything.
  ([#3](https://github.com/justinholtweb/craft-caffeine/issues/3))

## 5.0.0 — 2026-08-14

Initial release.

### Indexes

- Model an index in the control panel: sources, attributes, facets, sortings, transport and
  paging. Definitions live in **project config**, so an index deploys with the code the way
  sections and fields do. Everything derived from one — records, artifacts, dependency edges — is
  environment-local.
- Sources for **entries, categories, tags, assets, users and Commerce products**, plus a registry
  so a plugin can add its own element type.
- **Value extractors** read field types that would otherwise index as an opaque object: links
  (Hyper, FreeLink, Craft's Link field), Google Maps addresses, Money, colours and dropdowns. They
  match on shape rather than class name, so a link field works whatever produced it, and a plugin
  can register its own.
- Facets can be **strings, hierarchies, numbers, booleans, dates or coordinates**. Geo facets are
  filtered by distance from a point.
- **Stopwords and synonyms** per index.
- Attribute values can be reached by dotted path, including into related elements and into an
  extractor's named parts — `venue.city`, `link.text`.

### Querying

- Two query engines, PHP and JavaScript, implementing one written specification
  (`docs/QUERY_SPEC.md`) and checked against one fixture suite. The server renders the first paint
  and the browser takes over refinement.
- Facet counting follows the disjunctive/conjunctive asymmetry that makes counts behave the way a
  visitor expects: a disjunctive facet is counted with its own refinements excluded, so
  "Globex (12)" keeps showing a useful number after "Acme" is ticked.
- Full-text search over an inverted index **built in PHP at index time and shipped inside the
  artifact**, so the browser needs no search library — just a binary search over a sorted token
  array.
- Numeric and date ranges, hierarchical refinement, precomputed sortings, and distance sorting.

### The front end

- `{% caffeine %}` and `{% caffeineresults %}` Twig tags, and eight widgets — search box,
  refinement list, hierarchical menu, range input, current refinements, sort, stats, pagination.
- **Everything works without JavaScript.** Every facet is a real `<a href>` and every widget a
  real form; the runtime intercepts controls that already work.
- Three transports per index: `htmx` (fragment swap, the default), `client` (the browser answers
  locally, no round trips) and `algolia-json` (the Algolia response shape, for InstantSearch and
  friends).
- Widget markup is overridable by dropping a template of the same name under `_caffeine/`.
- Designed for a full-page cache: cached HTML embeds a **stable pointer**, never a versioned URL,
  and the runtime refines a cached canonical page before paint.

### Publishing and updates

- Artifacts are **content-addressed and immutable**, published behind a small mutable pointer, so
  payloads can be cached forever and the pointer can be cached not at all.
- Publishes to the local web root or to any Craft filesystem (S3, a CDN volume). `.gz` and `.br`
  sidecars are written alongside.
- An identical rebuild writes nothing, spends no version and leaves the pointer's timestamp alone.
- Element saves mark the affected records stale and a **debounced** queue job rebuilds and
  republishes. A `resave` across thousands of entries collapses to one job.
- Denormalised values stay honest: `caffeine_deps` records every element read to build a record,
  so renaming a category marks every record that copied its title.
- A failed build leaves the previously published artifact live and untouched.

### The control panel

- Index list with health — record count, what is stale, live version, artifact size, last build.
- A definition builder, a **record preview** that shows what the mapper produces for one real
  element, and a **query playground** that runs a state against the published artifact.
- Manual rebuild and republish, and a settings screen.

### Console

`caffeine/index/status`, `build`, `preview`, `touch`; `caffeine/artifact/publish`, `status`,
`versions`, `verify`, `prune`.

### Editions

- **Lite** (free): one index, entries only, string and boolean facets, the fragment transport,
  relevance plus one named sorting.
- **Pro**: unlimited indexes, every element type, every facet type including geo, all three
  transports, unlimited sortings, stopwords and synonyms, and the control panel's preview and
  query playground.

A site whose Pro licence lapses is **downgraded rather than broken**: the stored definition is
left intact and the index keeps working with the Lite feature set, so renewing restores exactly
what was there.

### Requirements

Craft 5.3+ and PHP 8.2+. No runtime dependencies beyond Craft itself; the browser runtime ships
as ES modules with no build step.
