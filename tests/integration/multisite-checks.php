<?php
// Exercises per-site artifacts (issue #7) against the plugin-testing harness, which has two
// sites. Builds a temporary index over a section with entries on both, and deletes it after.
//
//   ddev exec bash -c "cd /var/www/html && php /var/www/craft-caffeine/tests/integration/multisite-checks.php"

// The harness's own bootstrap rather than the bare one the other checks use: it loads `.env`, so
// tokens signed here carry the security key the web server validates them against.
require '/var/www/html/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

use craft\db\Query;
use craft\elements\Entry;
use craft\web\View;
use justinholtweb\caffeine\migrations\Install;
use justinholtweb\caffeine\models\AttributeDefinition;
use justinholtweb\caffeine\models\IndexDefinition;
use justinholtweb\caffeine\models\SourceDefinition;
use justinholtweb\caffeine\Plugin;

$failures = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;

    echo $ok ? '  ok   ' : '  FAIL ', $label, $detail !== '' ? "  ({$detail})" : '', PHP_EOL;

    if (!$ok) {
        $failures++;
    }
}

/** Every object id's site, as the suffix of `<elementId>-<siteId>`. */
function sitesOf(array $objectIds): array
{
    $sites = array_values(array_unique(array_map(fn($id) => (int)substr((string)$id, strrpos((string)$id, '-') + 1), $objectIds)));
    sort($sites);

    return $sites;
}

$plugin = Plugin::getInstance();
$sites = Craft::$app->getSites();
$settings = $plugin->getSettings();
$view = Craft::$app->getView();

$all = array_map(fn($site) => (int)$site->id, $sites->getAllSites(true));
$primary = (int)$sites->getPrimarySite()->id;
$other = current(array_filter($all, fn(int $id) => $id !== $primary));

if (count($all) < 2) {
    echo "The harness needs at least two sites.\n";
    exit(1);
}

// Any section with entries on more than one site will do.
$section = null;

foreach (Craft::$app->getEntries()->getAllSections() as $candidate) {
    if (Entry::find()->sectionId($candidate->id)->siteId($other)->count() > 1
        && Entry::find()->sectionId($candidate->id)->siteId($primary)->count() > 1) {
        $section = $candidate->handle;
        break;
    }
}

if ($section === null) {
    echo "The harness needs a section with entries on two sites.\n";
    exit(1);
}

$handle = 'multisiteCheck';
$plugin->indexes->save(new IndexDefinition([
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
        // A facet whose value differs by site, standing in for a translated category name.
        new AttributeDefinition([
            'key' => 'site',
            'source' => AttributeDefinition::SOURCE_ATTRIBUTE,
            'path' => 'siteId',
            'roles' => [AttributeDefinition::ROLE_FACET],
        ]),
    ],
]));

// Written out now rather than when this script ends, so the web request below can see the index.
Craft::$app->getProjectConfig()->saveModifiedConfigData();

$originalKeep = $settings->keepVersions;
$template = '/var/www/html/templates/_caffeine_multisite_check.twig';
$artifacts = (new Query())->from(Install::TABLE_ARTIFACTS);

try {
    echo "One artifact for every site (the default)\n";

    $index = $plugin->indexes->getByHandle($handle);

    $plugin->builder->buildAll($index);
    $plugin->artifacts->publish($index);

    $combined = $plugin->artifacts->published($index);
    check('holds every site’s records', $combined !== null && count(sitesOf($combined->objectIds)) === count($all),
        $combined ? implode(',', sitesOf($combined->objectIds)) : 'nothing published');
    check('scopes() is the single combined artifact', $plugin->artifacts->scopes($index) === [null]);
    check('scope() is null whatever the site', $plugin->search->scope($index, $other) === null);
    $combinedPointer = $plugin->publisher->pointerUrl($index);

    echo "\nOne artifact per site\n";

    // No more versions kept than there are sites, so one per-site publish writes enough of them
    // to push the retired combined artifact past the count. It has to survive that anyway.
    $settings->keepVersions = count($all);

    $index->perSite = true;
    $fingerprint = $index->fingerprint();
    $plugin->indexes->save($index);
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    $index = $plugin->indexes->getByHandle($handle);

    check('turning it on does not change the fingerprint', $index->fingerprint() === $fingerprint);
    check('or mark any record for rebuilding', $plugin->records->countFor($index->uid, true) === 0, $plugin->records->countFor($index->uid, true) . ' dirty');
    check('scopes() lists every site', $plugin->artifacts->scopes($index) === $all, json_encode($plugin->artifacts->scopes($index)));

    $result = $plugin->artifacts->publish($index);

    check('publishes once per site', count($result['sites'] ?? []) === count($all), implode(', ', array_keys($result['sites'] ?? [])));

    $total = 0;

    foreach ($all as $siteId) {
        $artifact = $plugin->artifacts->published($index, $siteId);
        $total += $artifact?->recordCount() ?? 0;

        check("site {$siteId}’s artifact holds only its own records", $artifact !== null && sitesOf($artifact->objectIds) === [$siteId],
            $artifact ? $artifact->recordCount() . ' records' : 'nothing published');
        check("site {$siteId}’s pointer is under site-{$siteId}/", str_contains((string)$plugin->publisher->pointerUrl($index, $siteId), "/{$handle}/site-{$siteId}/current.json"));
        check("site {$siteId}’s manifest names the site", ($plugin->publisher->pointer($index, $siteId)['siteId'] ?? null) === $siteId);
    }

    check('the sites add up to the combined artifact', $total === $combined->recordCount(), "{$total} vs {$combined->recordCount()}");

    $buckets = array_map('strval', $plugin->artifacts->published($index, $other)->facets['site']['values'] ?? []);
    check('a site’s facet holds only that site’s values', $buckets === [(string)$other], json_encode($buckets));
    check('the combined artifact is retired', $plugin->artifacts->live($index->uid) === null);
    check('but its pointer survives the publish that retired it', $plugin->publisher->pointer($index) !== null);
    check('a republish with nothing changed publishes nothing', $plugin->artifacts->publish($index)['published'] === false);

    $status = $plugin->artifacts->status($index);
    check('status() reports each site', count($status['sites'] ?? []) === count($all) && !in_array(null, array_column($status['sites'], 'version'), true));

    echo "\nScoping a query\n";

    check('the current site reads its own artifact', $plugin->search->scope($index) === $primary);
    check('another site reads its own', $plugin->search->scope($index, $other) === $other);
    check('a site given by handle resolves', $plugin->search->siteId($sites->getSiteById($other)->handle) === $other);

    $narrowed = clone $index;
    $narrowed->siteIds = [$primary];
    check('a site the index does not build falls back to the primary', $plugin->search->scope($narrowed, $other) === $primary);

    // What a site sees between the switch and the publish that follows: no artifact of its own.
    $unpublished = max($all) + 1000;
    check('a site with no artifact yet is answered from the combined one', $plugin->search->artifact($index, $unpublished)->recordCount() === $combined->recordCount());

    try {
        $plugin->search->siteId(['x']);
        check('a site given as an array is refused as an unknown site', false);
    } catch (yii\base\InvalidConfigException) {
        check('a site given as an array is refused as an unknown site', true);
    }

    file_put_contents($template, <<<'TWIG'
{% caffeine 'multisiteCheck' with (site is defined ? { site: site } : {}) as search %}
  {% caffeineresults %}{% for hit in search.hits %}<li>{{ hit.objectID }}</li>{% endfor %}{% endcaffeineresults %}
{% endcaffeine %}
TWIG);

    $render = function(?string $site = null) use ($view): array {
        $html = $view->renderTemplate('_caffeine_multisite_check', $site !== null ? ['site' => $site] : [], View::TEMPLATE_MODE_SITE);
        preg_match_all('/<li>([^<]+)<\/li>/', $html, $m);
        preg_match('/data-caffeine="([^"]+)"/', $html, $c);

        return [sitesOf($m[1]), json_decode(html_entity_decode($c[1] ?? '{}'), true), count($m[1])];
    };

    $sites->setCurrentSite($other);
    [$hitSites, $config, $count] = $render();
    check('rendered on another site, the tag shows only that site’s hits', $count > 0 && $hitSites === [$other], json_encode($hitSites));
    check('and hands the runtime that site’s pointer', str_contains((string)($config['pointer'] ?? ''), "/site-{$other}/"));

    [$hitSites] = $render($sites->getSiteById($primary)->handle);
    check('`site` on the tag overrides the current site', $hitSites === [$primary], json_encode($hitSites));

    echo "\nThe fragment endpoint\n";

    // The other site has no URL of its own in the harness, so the fragment request lands on the
    // primary site. The token is what puts it back on the site the page was rendered on.
    $context = $plugin->search->registered($handle);
    $token = $context->token();
    $payload = json_decode((string)Craft::$app->getSecurity()->validateData($token), true);
    check('the token carries the site the page was rendered on', ($payload['site'] ?? null) === $other);

    $sites->setCurrentSite($primary);

    $response = shell_exec('curl -s -H "Accept: application/json" ' . escapeshellarg('http://localhost/caffeine/fragment?caffeineToken=' . rawurlencode($token)));
    $body = json_decode((string)$response, true);
    preg_match_all('/<li>([^<]+)<\/li>/', (string)($body['html'] ?? ''), $m);
    check('re-renders on that site, whatever the request’s own', $m[1] !== [] && sitesOf($m[1]) === [$other],
        is_array($body) && $m[1] !== [] ? json_encode(sitesOf($m[1])) : substr((string)$response, 0, 300));

    echo "\nRetention\n";

    $settings->keepVersions = 1;

    foreach ([1, 2] as $round) {
        $plugin->artifacts->forget($index);
        $plugin->artifacts->publish($index);
    }

    $rows = (clone $artifacts)->select(['siteId', 'status'])->where(['indexUid' => $index->uid])->all();
    $perSite = array_count_values(array_map(fn($row) => (string)$row['siteId'], $rows));

    check('keepVersions is counted per site', max(array_diff_key($perSite, ['' => true])) <= 2, json_encode($perSite));
    check('the retired combined artifact is kept through its grace period', isset($perSite['']) && $plugin->publisher->pointer($index) !== null, json_encode($perSite));

    Craft::$app->getDb()->createCommand()->update(
        Install::TABLE_ARTIFACTS,
        ['dateUpdated' => craft\helpers\Db::prepareDateForDb(new DateTime('-2 days'))],
        ['indexUid' => $index->uid, 'siteId' => null],
    )->execute();
    $plugin->artifacts->prune($index);

    check('and goes once that is over', (int)(clone $artifacts)->where(['indexUid' => $index->uid, 'siteId' => null])->count() === 0);
    check('its pointer file with it', $plugin->publisher->pointer($index) === null);

    $liveFiles = [];

    foreach ($all as $siteId) {
        foreach ($plugin->publisher->pointer($index, $siteId)['shards'] ?? [] as $shard) {
            $liveFiles[] = $plugin->publisher->path($index, $shard['file'], $siteId);
        }
    }

    $swept = $plugin->artifacts->sweep($index) ?? [];
    check('sweeping deletes nothing a site’s live pointer names', array_intersect($swept, $liveFiles) === [], count($swept) . ' swept');

    foreach ($all as $siteId) {
        check("site {$siteId} still loads after pruning and sweeping", $plugin->artifacts->published($index, $siteId) !== null);
    }

    echo "\nTurning it off again\n";

    $index->perSite = false;
    $plugin->indexes->save($index);
    Craft::$app->getProjectConfig()->saveModifiedConfigData();
    $index = $plugin->indexes->getByHandle($handle);
    $plugin->artifacts->publish($index);

    $back = $plugin->artifacts->published($index);
    check('publishes the combined artifact again', $back !== null && $back->recordCount() === $combined->recordCount());
    $stillLive = (clone $artifacts)->select(['version', 'siteId'])->where(['indexUid' => $index->uid, 'status' => 'live'])->andWhere(['not', ['siteId' => null]])->all();
    check('retires every per-site artifact', $stillLive === [], json_encode($stillLive));
    check('the pointer URL is the original one', $plugin->publisher->pointerUrl($index) === $combinedPointer);
    check('each site’s pointer is kept through the grace period', $plugin->publisher->pointer($index, $other) !== null);
} finally {
    @unlink($template);
    $settings->keepVersions = $originalKeep;

    // Deleting the index takes its records, ledger rows and published files with it.
    if (($index = $plugin->indexes->getByHandle($handle)) !== null) {
        $plugin->indexes->delete($index);
        Craft::$app->getProjectConfig()->saveModifiedConfigData();
    }
}

echo $failures === 0 ? "\nAll checks passed.\n" : "\n{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
