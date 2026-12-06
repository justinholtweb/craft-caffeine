<?php

// Exercises per-site artifacts (issue #7) against the Craft 6 plugin-testing harness. Builds a
// temporary index over a section with entries on every site, and deletes it after.
//
// Boots through Laravel, unlike the checks beside it that still use the Craft 5 bootstrap. With
// one site the checks that need a second are skipped; the rest still run.
//
//   ddev exec bash -c "cd /var/www/html && php /var/www/ports/craft-caffeine/tests/integration/multisite-checks.php"

use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Support\Facades\ProjectConfig;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\View\TemplateMode;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Caffeine\Database\Tables;
use JustinHoltWeb\Caffeine\Models\AttributeDefinition;
use JustinHoltWeb\Caffeine\Models\IndexDefinition;
use JustinHoltWeb\Caffeine\Models\SourceDefinition;
use JustinHoltWeb\Caffeine\Plugin;
use JustinHoltWeb\Caffeine\Services\Artifacts;
use JustinHoltWeb\Caffeine\Services\Builder;
use JustinHoltWeb\Caffeine\Services\Indexes;
use JustinHoltWeb\Caffeine\Services\Publisher;
use JustinHoltWeb\Caffeine\Services\Records;
use JustinHoltWeb\Caffeine\Services\Search;

use function CraftCms\Cms\template;

// After the imports rather than before them: an import applies only to the code below it.
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$failures = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;

    echo $ok ? '  ok   ' : '  FAIL ', $label, $detail !== '' ? "  ({$detail})" : '', PHP_EOL;

    if (! $ok) {
        $failures++;
    }
}

/** Every object id's site, as the suffix of `<elementId>-<siteId>`. */
function sitesOf(array $objectIds): array
{
    $sites = array_values(array_unique(array_map(fn ($id) => (int) substr((string) $id, strrpos((string) $id, '-') + 1), $objectIds)));
    sort($sites);

    return $sites;
}

$settings = Plugin::getInstance()->getSettings();
$indexes = app(Indexes::class);
$artifacts = app(Artifacts::class);
$publisher = app(Publisher::class);
$search = app(Search::class);

$all = Sites::getAllSites(true)->map(fn ($site) => (int) $site->id)->values()->all();
$primary = (int) Sites::getPrimarySite()->id;
$other = current(array_filter($all, fn (int $id) => $id !== $primary)) ?: null;

if ($other === null) {
    echo "One site only: the checks that need a second are skipped.\n\n";
}

// Any section with entries on every site will do.
$section = null;

foreach (Sections::getAllSections() as $candidate) {
    $everywhere = array_reduce($all, fn (bool $ok, int $siteId) => $ok && Entry::find()->sectionId($candidate->id)->siteId($siteId)->count() > 1, true);

    if ($everywhere) {
        $section = $candidate->handle;
        break;
    }
}

if ($section === null) {
    echo "The harness needs a section with entries on every site.\n";
    exit(1);
}

$handle = 'multisiteCheck';
$indexes->save(new IndexDefinition([
    'handle' => $handle,
    'name' => 'Multi-site check',
    'sources' => [new SourceDefinition(['type' => 'entry', 'containers' => [$section]])],
    'attributes' => [
        new AttributeDefinition([
            'key' => 'title',
            'source' => AttributeDefinition::SOURCE_ATTRIBUTE,
            'path' => 'title',
            'roles' => [AttributeDefinition::ROLE_SEARCHABLE, AttributeDefinition::ROLE_PAYLOAD],
        ]),
        new AttributeDefinition([
            'key' => 'site',
            'source' => AttributeDefinition::SOURCE_ATTRIBUTE,
            'path' => 'siteId',
            'roles' => [AttributeDefinition::ROLE_FACET],
        ]),
    ],
]));

// Written out now rather than when this script ends, so the web request below can see the index.
ProjectConfig::saveModifiedConfigData();

$originalKeep = $settings->keepVersions;
$template = '/var/www/html/resources/views/_caffeine_multisite_check.twig';
$ledger = fn () => DB::table(Tables::ARTIFACTS);

try {
    echo "One artifact for every site (the default)\n";

    $index = $indexes->getByHandle($handle);

    app(Builder::class)->buildAll($index);
    $artifacts->publish($index);

    $combined = $artifacts->published($index);
    check('holds every site’s records', $combined !== null && sitesOf($combined->objectIds) === $all,
        $combined ? implode(',', sitesOf($combined->objectIds)) : 'nothing published');
    check('scopes() is the single combined artifact', $artifacts->scopes($index) === [null]);
    check('scope() is null', $search->scope($index, $primary) === null);
    $combinedPointer = $publisher->pointerUrl($index);

    echo "\nOne artifact per site\n";

    // No more versions kept than there are sites, so one per-site publish writes enough of them
    // to push the retired combined artifact past the count. It has to survive that anyway.
    $settings->keepVersions = count($all);

    $index->perSite = true;
    $fingerprint = $index->fingerprint();
    $indexes->save($index);
    ProjectConfig::saveModifiedConfigData();
    $index = $indexes->getByHandle($handle);

    check('turning it on does not change the fingerprint', $index->fingerprint() === $fingerprint);
    check('or mark any record for rebuilding', app(Records::class)->countFor($index->uid, true) === 0);
    check('scopes() lists every site', $artifacts->scopes($index) === $all, json_encode($artifacts->scopes($index)));

    $result = $artifacts->publish($index);
    check('publishes once per site', count($result['sites'] ?? []) === count($all), implode(', ', array_keys($result['sites'] ?? [])));

    $total = 0;

    foreach ($all as $siteId) {
        $artifact = $artifacts->published($index, $siteId);
        $total += $artifact?->recordCount() ?? 0;

        check("site {$siteId}’s artifact holds only its own records", $artifact !== null && sitesOf($artifact->objectIds) === [$siteId],
            $artifact ? $artifact->recordCount().' records' : 'nothing published');
        check("site {$siteId}’s pointer is under site-{$siteId}/", str_contains((string) $publisher->pointerUrl($index, $siteId), "/{$handle}/site-{$siteId}/current.json"));
        check("site {$siteId}’s manifest names the site", ($publisher->pointer($index, $siteId)['siteId'] ?? null) === $siteId);
        check("site {$siteId}’s facet holds only its own values",
            array_map('strval', $artifact?->facets['site']['values'] ?? []) === [(string) $siteId]);
    }

    check('the sites add up to the combined artifact', $total === $combined->recordCount(), "{$total} vs {$combined->recordCount()}");
    check('the combined artifact is retired', $artifacts->live($index->uid) === null);
    check('but its pointer survives the publish that retired it', $publisher->pointer($index) !== null);
    check('a republish with nothing changed publishes nothing', $artifacts->publish($index)['published'] === false);

    $status = $artifacts->status($index);
    check('status() reports each site', count($status['sites'] ?? []) === count($all) && ! in_array(null, array_column($status['sites'], 'version'), true));

    echo "\nScoping a query\n";

    check('the current site reads its own artifact', $search->scope($index) === (int) Sites::getCurrentSite()->id);
    check('a site given by handle resolves', $search->siteId(Sites::getPrimarySite()->handle) === $primary);
    check('a site the index does not build falls back to the primary', $search->scope($index, max($all) + 1000) === $primary);
    check('a site with no artifact yet is answered from the combined one',
        $search->artifact($index, max($all) + 1000)->recordCount() === $combined->recordCount());

    try {
        $search->siteId(['x']);
        check('a site given as an array is refused as an unknown site', false);
    } catch (InvalidArgumentException) {
        check('a site given as an array is refused as an unknown site', true);
    }

    if ($other !== null) {
        check('another site reads its own', $search->scope($index, $other) === $other);
    }

    file_put_contents($template, <<<'TWIG'
{% caffeine 'multisiteCheck' with (site is defined ? { site: site } : {}) as search %}
  {% caffeineresults %}{% for hit in search.hits %}<li>{{ hit.objectID }}</li>{% endfor %}{% endcaffeineresults %}
{% endcaffeine %}
TWIG);

    $render = function (?string $site = null): array {
        $html = template('_caffeine_multisite_check', $site !== null ? ['site' => $site] : [], TemplateMode::Site);
        preg_match_all('/<li>([^<]+)<\/li>/', $html, $m);
        preg_match('/data-caffeine="([^"]+)"/', $html, $c);

        return [sitesOf($m[1]), json_decode(html_entity_decode($c[1] ?? '{}'), true), count($m[1])];
    };

    $renderOn = $other ?? $primary;
    Sites::setCurrentSite($renderOn);

    [$hitSites, $config, $count] = $render();
    check('the tag shows only the current site’s hits', $count > 0 && $hitSites === [$renderOn], json_encode($hitSites));
    check('and hands the runtime that site’s pointer', str_contains((string) ($config['pointer'] ?? ''), "/site-{$renderOn}/"));

    if ($other !== null) {
        [$hitSites] = $render(Sites::getPrimarySite()->handle);
        check('`site` on the tag overrides the current site', $hitSites === [$primary], json_encode($hitSites));
    }

    echo "\nThe fragment endpoint\n";

    [, $config] = $render();
    $token = (string) ($config['token'] ?? '');
    $payload = json_decode(Crypt::decryptString($token), true);
    check('the token carries the site the page was rendered on', ($payload['site'] ?? null) === $renderOn);

    Sites::setCurrentSite($primary);

    $response = shell_exec('curl -s -H "Accept: application/json" '.escapeshellarg('http://localhost/caffeine/fragment?caffeineToken='.rawurlencode($token)));
    $body = json_decode((string) $response, true);
    preg_match_all('/<li>([^<]+)<\/li>/', (string) ($body['html'] ?? ''), $m);
    check('re-renders on that site', $m[1] !== [] && sitesOf($m[1]) === [$renderOn],
        is_array($body) && $m[1] !== [] ? json_encode(sitesOf($m[1])) : substr((string) $response, 0, 300));

    echo "\nRetention\n";

    $settings->keepVersions = 1;

    foreach ([1, 2] as $round) {
        $artifacts->forget($index);
        $artifacts->publish($index);
    }

    $perSite = array_count_values(array_map(fn ($row) => (string) $row->siteId, $ledger()->where('indexUid', $index->uid)->get()->all()));

    check('keepVersions is counted per site', max(array_diff_key($perSite, ['' => true])) <= 2, json_encode($perSite));
    check('the retired combined artifact is kept through its grace period', isset($perSite['']) && $publisher->pointer($index) !== null, json_encode($perSite));

    $ledger()->where('indexUid', $index->uid)->whereNull('siteId')->update(['dateUpdated' => now()->subDays(2)->format('Y-m-d H:i:s')]);
    $artifacts->prune($index);

    check('and goes once that is over', $ledger()->where('indexUid', $index->uid)->whereNull('siteId')->count() === 0);
    check('its pointer file with it', $publisher->pointer($index) === null);

    $liveFiles = [];

    foreach ($all as $siteId) {
        foreach ($publisher->pointer($index, $siteId)['shards'] ?? [] as $shard) {
            $liveFiles[] = $publisher->path($index, $shard['file'], $siteId);
        }
    }

    $swept = $artifacts->sweep($index) ?? [];
    check('sweeping deletes nothing a site’s live pointer names', array_intersect($swept, $liveFiles) === [], count($swept).' swept');

    foreach ($all as $siteId) {
        check("site {$siteId} still loads after pruning and sweeping", $artifacts->published($index, $siteId) !== null);
    }

    echo "\nTurning it off again\n";

    $index->perSite = false;
    $indexes->save($index);
    ProjectConfig::saveModifiedConfigData();
    $index = $indexes->getByHandle($handle);
    $artifacts->publish($index);

    $back = $artifacts->published($index);
    check('publishes the combined artifact again', $back !== null && $back->recordCount() === $combined->recordCount());
    check('retires every per-site artifact', $ledger()->where(['indexUid' => $index->uid, 'status' => 'live'])->whereNotNull('siteId')->count() === 0);
    check('the pointer URL is the original one', $publisher->pointerUrl($index) === $combinedPointer);
    check('each site’s pointer is kept through the grace period', $publisher->pointer($index, $renderOn) !== null);
} finally {
    @unlink($template);
    $settings->keepVersions = $originalKeep;

    // Deleting the index takes its records, ledger rows and published files with it.
    if (($index = $indexes->getByHandle($handle)) !== null) {
        $indexes->delete($index);
        ProjectConfig::saveModifiedConfigData();
    }
}

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
