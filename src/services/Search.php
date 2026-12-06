<?php

namespace justinholtweb\caffeine\services;

use Craft;
use craft\base\Component;
use justinholtweb\caffeine\models\IndexDefinition;
use justinholtweb\caffeine\models\SearchContext;
use justinholtweb\caffeine\Plugin;
use justinholtweb\caffeine\search\Artifact;
use justinholtweb\caffeine\search\Engine;
use justinholtweb\caffeine\search\FacetValue;
use justinholtweb\caffeine\search\QueryState;
use justinholtweb\caffeine\search\UrlState;
use yii\base\InvalidConfigException;

/**
 * Runs a search for the front end.
 *
 * The entire request path is: read the published artifact, parse the query string, run the
 * engine. No element query, no database read beyond Craft's own bootstrap. That is the promise
 * the plugin is built on, and this is the only place on the front end that could break it.
 */
class Search extends Component
{
    /**
     * @var array<string, Artifact|false> Per-request, keyed by index handle and site.
     *
     * Decoding a large artifact is not free, and a page with two indexes, or a fragment request
     * that re-renders a template touching the same index twice, would otherwise pay for it more
     * than once. Across requests, `ArtifactCache` keeps it in OPcache when that is turned on.
     */
    private array $artifacts = [];

    /** @var array<string, SearchContext> Contexts built this request, for the fragment endpoint. */
    private array $contexts = [];

    /**
     * Set by the fragment endpoint before it re-renders.
     *
     * Without it every URL in the re-rendered block would point at `/caffeine/fragment` — the
     * endpoint's own path — instead of the page the visitor is actually on, and the first click
     * after a refinement would navigate them into a bare HTML fragment.
     */
    private ?string $pathOverride = null;

    /** @var array<string, true> Fallbacks already logged this request, so a page logs each once. */
    private array $fallbacks = [];

    public function overridePath(?string $path): void
    {
        $this->pathOverride = $path;
    }

    /**
     * Builds the context a `{% caffeine %}` block exposes.
     *
     * `site` picks the site whose artifact is queried, as a site, an id or a handle, for an
     * index that publishes per site. It defaults to the site being rendered.
     *
     * @param array{state?: QueryState|array<string, mixed>|null, path?: string, prefix?: string, params?: array<string, mixed>, filters?: array<string, mixed>, site?: \craft\models\Site|int|string|null} $options
     */
    public function context(string $handle, array $options = []): SearchContext
    {
        $index = Plugin::getInstance()->indexes->getByHandle($handle);

        if ($index === null) {
            throw new InvalidConfigException("No Caffeine index with the handle “{$handle}”.");
        }

        if (!Plugin::getInstance()->indexes->isAllowed($index)) {
            throw new InvalidConfigException(
                "The Caffeine index “{$handle}” is not available on this edition. Upgrade to Pro to use more than one index."
            );
        }

        // The same downgrade the build applies, so a Lite site queries exactly what it built.
        $index = Plugin::getInstance()->indexes->forEdition($index);

        $siteId = $this->scope($index, $this->siteId($options['site'] ?? null));
        $artifact = $this->artifact($index, $siteId);
        $prefix = (string)($options['prefix'] ?? '');
        $path = (string)($options['path'] ?? $this->currentPath());

        // Cloned, so filling in the filters never reaches a state object the caller passed in.
        $state = clone $this->resolveState($index, $artifact, $options, $prefix);
        $state->filters = $this->resolveFilters($artifact, (array)($options['filters'] ?? []));

        $result = (new Engine($artifact))->search($state, $index->hitsPerPage);

        $context = new SearchContext(
            index: $index,
            artifact: $artifact,
            state: $state,
            result: $result,
            path: $path,
            prefix: $prefix,
            version: $artifact->version,
            options: $options,
            siteId: $siteId,
        );

        $this->contexts[$this->contextKey($handle, $prefix)] = $context;

        return $context;
    }

    /**
     * A context already built this request, which is how the fragment endpoint gets hold of the
     * one the template just rendered rather than building a second one.
     */
    public function registered(string $handle, string $prefix = ''): ?SearchContext
    {
        return $this->contexts[$this->contextKey($handle, $prefix)] ?? null;
    }

    /**
     * The published artifact for an index.
     *
     * Refuses rather than falling back to compiling from records on the fly: that would turn one
     * forgotten deploy step into a page that works in staging and takes three seconds in
     * production. In dev the exception says exactly which command to run; in production the page
     * renders empty and the reason goes to the log, because a 500 on a listing page is worse
     * than an empty one.
     *
     * @param int|null $siteId The site whose artifact to read, as `scope()` gives it: null for
     *                         an index that publishes one artifact for every site.
     */
    public function artifact(IndexDefinition $index, ?int $siteId = null): Artifact
    {
        $handle = $index->handle;
        $key = $handle . '|' . $siteId;

        if (isset($this->artifacts[$key])) {
            if ($this->artifacts[$key] === false) {
                return $this->emptyArtifact($index);
            }

            return $this->artifacts[$key];
        }

        $artifact = Plugin::getInstance()->artifacts->published($index, $siteId);

        // A site with no artifact of its own yet, just after the index was switched to one per
        // site and before the publish that follows: the artifact holding every site, while it is
        // still there, is closer to right than an empty page.
        if ($artifact === null && $siteId !== null) {
            $artifact = Plugin::getInstance()->artifacts->published($index);

            if ($artifact !== null) {
                Craft::warning(sprintf(
                    'Caffeine has no artifact for “%s” on site %d yet, so it is answered from the one holding every site. Publish the index.',
                    $handle,
                    $siteId,
                ), Plugin::LOG_CATEGORY);
            }
        }

        if ($artifact === null) {
            $this->artifacts[$key] = false;

            $message = sprintf(
                'Caffeine has nothing published for “%s”%s. Run `craft caffeine/index/build --all` then `craft caffeine/artifact/publish %s`.',
                $handle,
                $siteId !== null ? sprintf(' on the site “%s”', Craft::$app->getSites()->getSiteById($siteId, true)->handle ?? $siteId) : '',
                $handle,
            );

            Craft::error($message, Plugin::LOG_CATEGORY);

            if (Craft::$app->getConfig()->getGeneral()->devMode) {
                throw new InvalidConfigException($message);
            }

            return $this->emptyArtifact($index);
        }

        return $this->artifacts[$key] = $artifact;
    }

    /**
     * Which site's artifact answers a query on a site.
     *
     * Null for an index that publishes one artifact for every site. Otherwise the site's own,
     * when the index publishes one for it. A site the index does not build falls back to the
     * primary site's artifact, or the first site it does build, so a listing on that site shows
     * something rather than nothing. That is logged, once per request, because it is usually a
     * site missing from the index's sites rather than a choice.
     *
     * @param int|null $siteId The site being queried; the current site when null.
     */
    public function scope(IndexDefinition $index, ?int $siteId = null): ?int
    {
        if (!$index->perSite) {
            return null;
        }

        $sites = Craft::$app->getSites();
        $siteId ??= (int)$sites->getCurrentSite()->id;
        $scopes = Plugin::getInstance()->artifacts->scopes($index);

        if ($scopes === [] || in_array($siteId, $scopes, true)) {
            return $siteId;
        }

        $primary = (int)$sites->getPrimarySite()->id;
        $fallback = in_array($primary, $scopes, true) ? $primary : $scopes[0];

        if (!isset($this->fallbacks["{$index->handle}|{$siteId}"])) {
            $this->fallbacks["{$index->handle}|{$siteId}"] = true;

            Craft::warning(sprintf(
                'Caffeine’s “%s” index is not built for the site “%s”, so it is answered from “%s”. Add the site to the index, or pass `site` to the tag.',
                $index->handle,
                $sites->getSiteById($siteId, true)->handle ?? $siteId,
                $sites->getSiteById($fallback, true)->handle ?? $fallback,
            ), Plugin::LOG_CATEGORY);
        }

        return $fallback;
    }

    /**
     * A site given as a site, an id or a handle, as its id; null when none was given.
     */
    public function siteId(mixed $site): ?int
    {
        if ($site === null || $site === '') {
            return null;
        }

        if (!$site instanceof \craft\models\Site && !is_int($site) && !is_string($site)) {
            throw new InvalidConfigException(sprintf('No site “%s” for Caffeine to search.', get_debug_type($site)));
        }

        $sites = Craft::$app->getSites();

        $resolved = match (true) {
            $site instanceof \craft\models\Site => $site,
            is_int($site), ctype_digit($site) => $sites->getSiteById((int)$site, true),
            default => $sites->getSiteByHandle((string)$site, true),
        };

        if ($resolved === null) {
            throw new InvalidConfigException(sprintf('No site “%s” for Caffeine to search.', $site));
        }

        return (int)$resolved->id;
    }

    /**
     * Resolves what the visitor asked for.
     *
     * An explicitly passed state wins — that is the fragment endpoint handing over what the
     * runtime posted. Otherwise it comes from the query string, which is what a plain page load
     * and a no-JavaScript facet click both look like.
     *
     * @param array<string, mixed> $options
     */
    public function resolveState(IndexDefinition $index, Artifact $artifact, array $options, string $prefix = ''): QueryState
    {
        $given = $options['state'] ?? null;

        if ($given instanceof QueryState) {
            return $given;
        }

        if (is_array($given)) {
            return QueryState::fromArray($given);
        }

        $params = $options['params'] ?? $this->requestParams();

        return UrlState::parse((array)$params, $artifact->facets, [
            'prefix' => $prefix,
            'defaultSort' => $index->defaultSorting()->name,
        ]);
    }

    /**
     * Resolves the tag's `filters` option against the artifact's stored values.
     *
     * Not taken from the request, and not carried in the fragment token either: the endpoint
     * re-renders the same template, which passes the same filters again, so there is nothing in
     * the query string a visitor could edit to strip them.
     *
     * @param array<string, mixed> $filters facet key → value or list of values
     * @return array<string, list<string|bool|float>>
     */
    private function resolveFilters(Artifact $artifact, array $filters): array
    {
        $resolved = [];

        foreach ($filters as $key => $values) {
            $facet = $artifact->facets[$key] ?? null;

            if ($facet === null) {
                continue;
            }

            foreach ((array)$values as $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                // Through the key and back, so `'10'` and `10` both land on whatever the artifact
                // actually stores — the engine compares strictly.
                $resolved[(string)$key][] = FacetValue::fromKey(FacetValue::toKey($value), $facet['values']);
            }
        }

        return $resolved;
    }

    /**
     * Query parameters from the request, where there is one.
     *
     * A console request has no query string and no `getQueryParams()` to ask for it — which is
     * the case whenever a template is rendered outside a web request: a console command, a
     * queue job, the CP's query playground.
     *
     * @return array<string, mixed>
     */
    private function requestParams(): array
    {
        $request = Craft::$app->getRequest();

        return $request instanceof \craft\web\Request ? $request->getQueryParams() : [];
    }

    /**
     * The path facet links point back at.
     *
     * Deliberately without the query string: every URL the context builds rewrites it from the
     * state, so carrying the old one through would double up parameters.
     */
    private function currentPath(): string
    {
        $request = Craft::$app->getRequest();

        if ($this->pathOverride !== null) {
            return $this->pathOverride;
        }

        if ($request->getIsConsoleRequest()) {
            return '/';
        }

        return \craft\helpers\UrlHelper::url($request->getPathInfo());
    }

    /**
     * A valid artifact with nothing in it, so a page whose index has never been published still
     * renders its markup — empty results, empty facets — rather than throwing in production.
     */
    private function emptyArtifact(IndexDefinition $index): Artifact
    {
        $facets = [];

        foreach ($index->facets() as $facet) {
            $facets[$facet->key] = [
                'type' => $facet->facetType,
                'operator' => $facet->isDisjunctive() ? 'or' : 'and',
                'sort' => $facet->facetSort,
                'valueOrder' => $facet->facetValueOrder,
                'maxValues' => $facet->maxValuesPerFacet ?: $index->maxValuesPerFacet,
                'values' => [],
                'postings' => [],
            ];
        }

        return new Artifact(
            index: $index->handle,
            version: 0,
            objectIds: [],
            payloads: [],
            facets: $facets,
            sortings: [],
            tokens: [],
        );
    }

    private function contextKey(string $handle, string $prefix): string
    {
        return $prefix . '|' . $handle;
    }
}
