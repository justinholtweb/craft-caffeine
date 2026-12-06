<?php

namespace justinholtweb\caffeine\services;

use Craft;
use Closure;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;
use justinholtweb\caffeine\migrations\Install;
use justinholtweb\caffeine\models\IndexDefinition;
use justinholtweb\caffeine\Plugin;
use justinholtweb\caffeine\search\Artifact;
use justinholtweb\caffeine\search\ArtifactDecoder;
use justinholtweb\caffeine\search\ArtifactEncoder;
use justinholtweb\caffeine\search\Compiler;
use RuntimeException;
use Throwable;

/**
 * Compiles, publishes and retires artifact versions.
 *
 * The ledger in `caffeine_artifacts` is not bookkeeping for its own sake. It answers the two
 * questions publishing cannot answer from the filesystem: which version is live right now, and
 * which files an older version still needs. Content-addressed filenames mean two versions
 * frequently share a shard — an edit that changes one product's title leaves the facet index
 * untouched — so "delete the old version's files" is only safe against a list of what everything
 * else still points at.
 */
class Artifacts extends Component
{
    public const STATUS_LIVE = 'live';
    public const STATUS_SUPERSEDED = 'superseded';
    public const STATUS_FAILED = 'failed';

    /**
     * How long a publish waits for another one on the same index to finish.
     *
     * Long enough to sit out a large rebuild; short enough that a stuck lock fails a queue job
     * rather than holding the worker indefinitely.
     */
    private const LOCK_TIMEOUT = 120;

    /**
     * How long an artifact for a site the index no longer publishes is kept after it is retired.
     *
     * Retired artifacts get no newer versions to be counted against, so they are kept by age
     * instead: long enough for a visitor mid-session, and for a page cache to be cleared.
     */
    private const RETIRED_GRACE = 86400;

    /** A temporary file left by an interrupted local write, collectable once it is this old. */
    private const STALE_TEMPORARY = 3600;

    /** `<checksum>.<kind>.json`, with or without a compressed sidecar's extension. */
    private const CONTENT_ADDRESSED = '/^[0-9a-f]{16}\.[a-z]+\.json(\.(gz|br))?$/';

    /**
     * Compiles, publishes if anything changed, and retires what it replaced.
     *
     * An index with `perSite` on publishes one artifact per site, each compared, versioned and
     * written on its own, all under the one lock. The result is then the sum of them, with
     * each site's own result under `sites`, keyed by site handle. A site that fails does not stop
     * the others: they publish, and the first failure is thrown once they have.
     *
     * @return array{published: bool, reason: string, version: int, checksum: string, records: int, bytes: int, buildMs: int, pruned: int, url: string|null, sites?: array<string, array<string, mixed>>}
     */
    public function publish(IndexDefinition $index): array
    {
        return $this->locked($index->uid, self::LOCK_TIMEOUT, function() use ($index): array {
            $scopes = $this->scopes($index);
            $results = [];
            $failure = null;

            foreach ($scopes as $siteId) {
                try {
                    $results[$this->scopeKey($siteId)] = $this->publishScope($index, $siteId);
                } catch (Throwable $e) {
                    $failure ??= $e;
                }
            }

            // An artifact for a site the index no longer publishes — the combined one after
            // `perSite` is turned on, or the other way round, or a site that was removed —
            // is taken out of service. Its files age out through pruning like any other
            // superseded version, so a page rendered against it a moment ago still loads.
            $this->retireOtherScopes($index, $scopes);

            $published = array_filter($results, fn(array $result) => $result['published']);

            if ($published !== []) {
                // Records for elements that have gone away have now fallen out of every
                // published artifact, so the rows that were only keeping the build honest can go.
                Plugin::getInstance()->records->purgeDeleted($index->uid);
            }

            $pruned = $published !== [] ? $this->pruneLocked($index) : 0;

            if ($failure !== null) {
                throw $failure;
            }

            return $this->combine($index, $results, $pruned);
        });
    }

    /**
     * The sites an index publishes artifacts for: `[null]` for one artifact holding every site,
     * otherwise each site the index builds that still exists.
     *
     * @return list<int|null>
     */
    public function scopes(IndexDefinition $index): array
    {
        if (!$index->perSite) {
            return [null];
        }

        // Disabled sites included, whatever kind of request this is, so a publish run from a web
        // request's queue job and one run from the console agree on which sites there are.
        $existing = array_map(fn($site) => (int)$site->id, Craft::$app->getSites()->getAllSites(true));

        return $index->siteIds === [] ? $existing : array_values(array_intersect($index->siteIds, $existing));
    }

    /**
     * @param array<string, array<string, mixed>> $results keyed by `scopeKey()`
     * @return array<string, mixed>
     */
    private function combine(IndexDefinition $index, array $results, int $pruned): array
    {
        if (!$index->perSite) {
            return ['pruned' => $pruned] + ($results[$this->scopeKey(null)] ?? [
                'published' => false,
                'reason' => 'unchanged',
                'version' => 0,
                'checksum' => '',
                'records' => 0,
                'bytes' => 0,
                'buildMs' => 0,
                'url' => null,
            ]);
        }

        $sites = [];

        foreach ($results as $key => $result) {
            $site = Craft::$app->getSites()->getSiteById((int)$key, true);
            $sites[$site->handle ?? $key] = $result;
        }

        $published = array_filter($results, fn(array $result) => $result['published']);
        $first = reset($results) ?: [];

        return [
            'published' => $published !== [],
            'reason' => $published !== [] ? 'built' : 'unchanged',
            'version' => (int)max([0, ...array_column($results, 'version')]),
            'checksum' => hash('sha256', implode('|', array_column($results, 'checksum'))),
            'records' => array_sum(array_column($results, 'records')),
            'bytes' => array_sum(array_column($results, 'bytes')),
            'buildMs' => array_sum(array_column($results, 'buildMs')),
            'pruned' => $pruned,
            'url' => $first['url'] ?? null,
            'sites' => $sites,
        ];
    }

    /**
     * @return array{published: bool, reason: string, version: int, checksum: string, records: int, bytes: int, buildMs: int, pruned: int, url: string|null}
     */
    private function publishScope(IndexDefinition $index, ?int $siteId): array
    {
        $startedAt = microtime(true);
        $publisher = Plugin::getInstance()->publisher;
        $version = $this->nextVersion($index->uid);

        $artifact = $this->compile($index, $version, $siteId);
        $prepared = $publisher->prepare($index, $artifact);
        $live = $this->live($index->uid, $siteId);

        // Nothing was written, no version was spent, and the pointer still carries its original
        // timestamp — a rebuild that changed nothing leaves the store exactly as it found it.
        // Downstream caches never see a reason to refetch.
        if ($live !== null && $live['checksum'] === $prepared['checksum']) {
            // The definition can change without changing a byte of the artifact — a label, a
            // facet no record has values for yet. Recorded anyway, or every later build would
            // see the old fingerprint and rebuild everything again for nothing.
            if (($live['definitionHash'] ?? null) !== $index->fingerprint()) {
                Craft::$app->getDb()->createCommand()
                    ->update(Install::TABLE_ARTIFACTS, ['definitionHash' => $index->fingerprint()], ['id' => $live['id']])
                    ->execute();
            }

            return [
                'published' => false,
                'reason' => 'unchanged',
                'version' => (int)$live['version'],
                'checksum' => $prepared['checksum'],
                'records' => $prepared['nbRecords'],
                'bytes' => $prepared['bytes'],
                'buildMs' => (int)round((microtime(true) - $startedAt) * 1000),
                'pruned' => 0,
                'url' => $publisher->pointerUrl($index, $siteId),
            ];
        }

        try {
            $result = $publisher->commit($index, $prepared, $version, $siteId);
        } catch (Throwable $e) {
            $this->record($index, $version, self::STATUS_FAILED, [
                'siteId' => $siteId,
                'recordCount' => $prepared['nbRecords'],
                'checksum' => $prepared['checksum'],
                'error' => $e->getMessage(),
                'buildMs' => (int)round((microtime(true) - $startedAt) * 1000),
            ]);

            throw $e;
        }

        $buildMs = (int)round((microtime(true) - $startedAt) * 1000);

        Craft::$app->getDb()->createCommand()
            ->update(Install::TABLE_ARTIFACTS, [
                'status' => self::STATUS_SUPERSEDED,
                'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
            ], ['indexUid' => $index->uid, 'siteId' => $siteId, 'status' => self::STATUS_LIVE])
            ->execute();

        $this->record($index, $version, self::STATUS_LIVE, [
            'siteId' => $siteId,
            'recordCount' => $prepared['nbRecords'],
            'byteSize' => $prepared['bytes'],
            'checksum' => $prepared['checksum'],
            'files' => $result['files'],
            'buildMs' => $buildMs,
            'definitionHash' => $index->fingerprint(),
        ]);

        return [
            'published' => true,
            'reason' => $result['reused'] ? 'republished' : 'built',
            'version' => $version,
            'checksum' => $prepared['checksum'],
            'records' => $prepared['nbRecords'],
            'bytes' => $prepared['bytes'],
            'buildMs' => $buildMs,
            'pruned' => 0,
            'url' => $publisher->pointerUrl($index, $siteId),
        ];
    }

    /**
     * Takes out of service any live artifact of this index for a site it does not publish.
     *
     * @param list<int|null> $scopes
     */
    private function retireOtherScopes(IndexDefinition $index, array $scopes): void
    {
        $sites = array_values(array_filter($scopes, fn(?int $siteId) => $siteId !== null));

        if (in_array(null, $scopes, true)) {
            $other = ['not', ['siteId' => null]];
        } elseif ($sites === []) {
            // Per site, with no site left to publish for: nothing of this index stays live.
            $other = [];
        } else {
            $other = ['or', ['siteId' => null], ['not', ['siteId' => $sites]]];
        }

        Craft::$app->getDb()->createCommand()
            ->update(Install::TABLE_ARTIFACTS, [
                'status' => self::STATUS_SUPERSEDED,
                'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
            ], ['and', ['indexUid' => $index->uid, 'status' => self::STATUS_LIVE], $other])
            ->execute();
    }

    private function scopeKey(?int $siteId): string
    {
        return $siteId === null ? '' : (string)$siteId;
    }

    /**
     * Compiles the stored records into an artifact, without publishing it.
     */
    public function compile(IndexDefinition $index, int $version = 1, ?int $siteId = null): Artifact
    {
        return (new Compiler())->compile(
            // Downgraded here rather than at every call site: this is the only place a build
            // starts, so it is the only place the edition can change what gets built.
            Plugin::getInstance()->indexes->forEdition($index),
            Plugin::getInstance()->records->stream($index->uid, $siteId),
            $version,
        );
    }

    /**
     * Reads the published artifact back out of the store.
     *
     * The server side of the two-engine design: the same bytes the browser fetches, decoded by
     * the same rules, so a server-rendered first paint and the refinement that follows it are
     * answering from identical data.
     *
     * Not called `load()`: `craft\base\Component` inherits `Model::load()`, and overriding it
     * with a different signature is a fatal compile error rather than a warning.
     */
    public function published(IndexDefinition $index, ?int $siteId = null): ?Artifact
    {
        $publisher = Plugin::getInstance()->publisher;
        $manifest = $publisher->pointer($index, $siteId);

        if ($manifest === null) {
            return null;
        }

        // With the payload sharded out and a lookup beside it, the payload shard is never read
        // here unless a hit needs it: a page's payloads come from the records instead.
        $lazy = isset($manifest['shards']['payload']['file'], $manifest['lookup']['file']);
        $loader = $lazy ? $this->payloadLoader($index, $manifest, $siteId) : null;

        $cache = Plugin::getInstance()->artifactCache;
        $cached = $cache->get($index, $manifest, $loader);

        if ($cached !== null) {
            return $cached;
        }

        $documents = [];

        foreach ($lazy ? ['index', 'lookup'] : ['index', 'payload'] as $kind) {
            $file = $kind === 'lookup' ? $manifest['lookup']['file'] : ($manifest['shards'][$kind]['file'] ?? null);

            if ($file === null) {
                continue;
            }

            $document = $this->readDocument($index, (string)$file, $siteId);

            if ($document === null) {
                return null;
            }

            $documents[$kind] = $document;
        }

        if (!isset($documents['index'])) {
            return null;
        }

        $artifact = (new ArtifactDecoder())->decode(
            $documents['index'],
            $documents['payload'] ?? null,
            (int)($manifest['version'] ?? 0),
            $documents['lookup'] ?? null,
            $loader,
        );

        unset($documents);
        $cache->put($index, $manifest, $artifact);

        return $artifact;
    }

    /**
     * Loads a page's payloads from the records they were compiled from.
     *
     * A record's payload is used only when it still hashes to what was published; anything
     * rebuilt or removed since then is answered from the payload shard instead, decoded at
     * most once per request. So a hit is always the published one, and the shard is only read
     * in the window between a record changing and the next publish, and only by a page that
     * shows that record.
     *
     * @param array<string, mixed> $manifest
     * @return Closure(list<int>, Artifact): array<int, array<string, mixed>>
     */
    private function payloadLoader(IndexDefinition $index, array $manifest, ?int $siteId = null): Closure
    {
        /** @var list<array<string, mixed>>|null $shard */
        $shard = null;

        return function(array $ids, Artifact $artifact) use ($index, $manifest, $siteId, &$shard): array {
            $wanted = [];

            foreach ($ids as $id) {
                $objectId = $artifact->objectIds[$id] ?? null;

                if ($objectId !== null) {
                    $wanted[(string)$objectId] = $id;
                }
            }

            $payloads = $this->recordPayloads($index, $artifact, $wanted, $siteId);
            $missing = array_diff_key(array_flip($ids), $payloads);

            if ($missing === []) {
                return $payloads;
            }

            if ($shard === null) {
                $document = $this->readDocument($index, (string)$manifest['shards']['payload']['file'], $siteId);
                $shard = array_values((array)($document['payloads'] ?? []));

                if ($document === null) {
                    Craft::warning(
                        sprintf('Caffeine could not read the payload shard for “%s”; some hits are shown without their content.', $index->handle),
                        Plugin::LOG_CATEGORY,
                    );
                }
            }

            foreach (array_keys($missing) as $id) {
                $payloads[$id] = $shard[$id] ?? [];
            }

            return $payloads;
        };
    }

    /**
     * Payloads from the records table, for the records whose content still matches what was
     * published.
     *
     * Looked up by element id, which the records table indexes, and matched on object id after:
     * a record's object id is `<elementId>-<siteId>` (see `Mapper::objectId()`), and anything
     * else simply falls through to the shard.
     *
     * @param array<string, int> $wanted objectId → internal id
     * @return array<int, array<string, mixed>> internal id → payload
     */
    private function recordPayloads(IndexDefinition $index, Artifact $artifact, array $wanted, ?int $siteId = null): array
    {
        $elementIds = [];

        foreach (array_keys($wanted) as $objectId) {
            if (preg_match('/^(\d+)-\d+$/', (string)$objectId, $m) === 1) {
                $elementIds[(int)$m[1]] = true;
            }
        }

        if ($elementIds === []) {
            return [];
        }

        $rows = (new Query())
            ->select(['objectId', 'content'])
            ->from(Install::TABLE_RECORDS)
            ->where(['indexUid' => $index->uid, 'elementId' => array_keys($elementIds)])
            ->andFilterWhere(['siteId' => $siteId])
            ->all();

        $payloads = [];

        foreach ($rows as $row) {
            $id = $wanted[(string)$row['objectId']] ?? null;

            if ($id === null || $row['content'] === null) {
                continue;
            }

            // Decoded exactly the way `Records::stream()` hands content to the compiler, so an
            // unchanged record produces the very array that was published, and the same hash.
            $content = Json::decodeIfJson($row['content']) ?: [];
            $payload = (array)($content['payload'] ?? []);

            if (ArtifactEncoder::payloadHash($payload) === $artifact->payloadHash($id)) {
                $payloads[$id] = $payload;
            }
        }

        return $payloads;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readDocument(IndexDefinition $index, string $file, ?int $siteId = null): ?array
    {
        $publisher = Plugin::getInstance()->publisher;
        $contents = $publisher->store()->read($publisher->path($index, $file, $siteId));

        if ($contents === null) {
            return null;
        }

        $document = Json::decode($contents);

        return is_array($document) ? $document : null;
    }

    /**
     * Deletes versions beyond `keepVersions`, and the files only they referenced.
     *
     * @return int Versions retired.
     */
    public function prune(IndexDefinition $index): int
    {
        return $this->locked($index->uid, self::LOCK_TIMEOUT, fn() => $this->pruneLocked($index));
    }

    private function pruneLocked(IndexDefinition $index): int
    {
        $keep = max(1, Plugin::getInstance()->getSettings()->keepVersions);

        $rows = (new Query())
            ->select(['id', 'siteId', 'version', 'status', 'files', 'dateUpdated'])
            ->from(Install::TABLE_ARTIFACTS)
            ->where(['indexUid' => $index->uid])
            ->orderBy(['version' => SORT_DESC])
            ->all();

        $scopes = array_flip(array_map(fn(?int $siteId) => $this->scopeKey($siteId), $this->scopes($index)));
        $cutoff = Db::prepareDateForDb(new \DateTime('@' . (time() - self::RETIRED_GRACE)));
        $seen = [];
        $retiredAt = [];
        $retained = [];
        $doomed = [];

        foreach ($rows as $row) {
            $scope = $this->scopeKey($row['siteId'] === null ? null : (int)$row['siteId']);
            $position = $seen[$scope] = ($seen[$scope] ?? -1) + 1;
            // A scope's newest row was the last one taken out of service, so its date is when
            // the whole scope was retired.
            $retiredAt[$scope] ??= (string)$row['dateUpdated'];

            // The live version is never a candidate however deep it sits, and the newest
            // `keepVersions` rows are held back because a visitor who loaded the page a moment
            // before the last rebuild is still fetching one of them. Counted per site, so each
            // site keeps as many as an index of one would. A site the index no longer publishes
            // gets no newer versions to count against, so it keeps its newest for a grace period
            // after it was retired, and then goes.
            $current = isset($scopes[$scope]) || $retiredAt[$scope] > $cutoff;

            if ($row['status'] === self::STATUS_LIVE || ($current && $position < $keep)) {
                $retained[] = $row;
                continue;
            }

            $doomed[] = $row;
        }

        if ($doomed === []) {
            return 0;
        }

        $keepFiles = [];

        foreach ($retained as $row) {
            foreach ((array)Json::decodeIfJson($row['files'] ?? '[]') as $file) {
                $keepFiles[$file] = true;
            }
        }

        $delete = [];

        foreach ($doomed as $row) {
            foreach ((array)Json::decodeIfJson($row['files'] ?? '[]') as $file) {
                // Shared with something still live or still retained. Content-addressed names
                // make this the common case rather than the exception: a rebuild that only
                // touched payload leaves the whole facet index sitting at its original path.
                if (isset($keepFiles[$file])) {
                    continue;
                }

                $delete[$file] = true;
            }
        }

        Plugin::getInstance()->publisher->prune(array_keys($delete));

        Craft::$app->getDb()->createCommand()
            ->delete(Install::TABLE_ARTIFACTS, ['id' => array_column($doomed, 'id')])
            ->execute();

        return count($doomed);
    }

    /**
     * The live version's ledger row, or null when the index has never published.
     *
     * @return array<string, mixed>|null
     */
    public function live(string $indexUid, ?int $siteId = null): ?array
    {
        $row = (new Query())
            ->from(Install::TABLE_ARTIFACTS)
            ->where(['indexUid' => $indexUid, 'siteId' => $siteId, 'status' => self::STATUS_LIVE])
            ->orderBy(['version' => SORT_DESC])
            ->one();

        return $row ?: null;
    }

    /**
     * Fingerprint of the definition the live artifact was published from, or null when nothing
     * is live or it was published before fingerprints were recorded.
     */
    public function definitionHash(string $indexUid): ?string
    {
        // Whichever site published last: every site of an index is built under one definition.
        $hash = (new Query())
            ->select(['definitionHash'])
            ->from(Install::TABLE_ARTIFACTS)
            ->where(['indexUid' => $indexUid, 'status' => self::STATUS_LIVE])
            ->orderBy(['version' => SORT_DESC])
            ->scalar();

        return is_string($hash) && $hash !== '' ? $hash : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function versions(string $indexUid, int $limit = 20): array
    {
        return (new Query())
            ->select(['version', 'siteId', 'status', 'recordCount', 'byteSize', 'checksum', 'buildMs', 'error', 'dateCreated'])
            ->from(Install::TABLE_ARTIFACTS)
            ->where(['indexUid' => $indexUid])
            ->orderBy(['version' => SORT_DESC])
            ->limit($limit)
            ->all();
    }

    /**
     * Everything the CP and the console need to describe an index's health in one call.
     *
     * @return array{records: int, dirty: int, version: int|null, status: string|null, checksum: string|null, bytes: int, publishedAt: string|null, buildMs: int|null, url: string|null, stale: bool, sites?: list<array{siteId: int|null, site: string|null, version: int|null, records: int, bytes: int, publishedAt: string|null, buildMs: int|null, url: string|null}>}
     */
    public function status(IndexDefinition $index): array
    {
        $records = Plugin::getInstance()->records;
        $dirty = $records->countFor($index->uid, true);

        if ($index->perSite) {
            return $this->siteStatus($index, $records->countFor($index->uid), $dirty);
        }

        $live = $this->live($index->uid);

        return [
            'records' => $records->countFor($index->uid),
            'dirty' => $dirty,
            'version' => $live !== null ? (int)$live['version'] : null,
            'status' => $live !== null ? (string)$live['status'] : null,
            'checksum' => $live !== null ? (string)$live['checksum'] : null,
            'bytes' => $live !== null ? (int)$live['byteSize'] : 0,
            'publishedAt' => $live !== null ? (string)$live['dateCreated'] : null,
            'buildMs' => $live !== null ? (int)$live['buildMs'] : null,
            'url' => Plugin::getInstance()->publisher->pointerUrl($index),
            // Records have moved since the live artifact was cut, so what visitors are being
            // served is behind the CMS.
            'stale' => $live === null || $dirty > 0,
        ];
    }

    /**
     * `status()` for an index that publishes per site: the totals across its sites, with each
     * site's own figures under `sites`.
     *
     * @return array<string, mixed>
     */
    private function siteStatus(IndexDefinition $index, int $records, int $dirty): array
    {
        $publisher = Plugin::getInstance()->publisher;
        $sites = [];
        $missing = false;

        foreach ($this->scopes($index) as $siteId) {
            $live = $this->live($index->uid, $siteId);
            $missing = $missing || $live === null;

            $sites[] = [
                'siteId' => $siteId,
                'site' => Craft::$app->getSites()->getSiteById((int)$siteId, true)?->handle,
                'version' => $live !== null ? (int)$live['version'] : null,
                'records' => $live !== null ? (int)$live['recordCount'] : 0,
                'bytes' => $live !== null ? (int)$live['byteSize'] : 0,
                'publishedAt' => $live !== null ? (string)$live['dateCreated'] : null,
                'buildMs' => $live !== null ? (int)$live['buildMs'] : null,
                'url' => $publisher->pointerUrl($index, $siteId),
            ];
        }

        $published = array_filter($sites, fn(array $site) => $site['version'] !== null);
        $dates = array_filter(array_column($sites, 'publishedAt'));

        return [
            'records' => $records,
            'dirty' => $dirty,
            'version' => $published !== [] ? max(array_column($published, 'version')) : null,
            'status' => $published !== [] ? self::STATUS_LIVE : null,
            'checksum' => null,
            'bytes' => array_sum(array_column($sites, 'bytes')),
            'publishedAt' => $dates !== [] ? max($dates) : null,
            'buildMs' => $published !== [] ? array_sum(array_column($published, 'buildMs')) : null,
            'url' => $sites[0]['url'] ?? null,
            'stale' => $missing || $sites === [] || $dirty > 0,
            'sites' => $sites,
        ];
    }

    /**
     * Retires the live version without deleting anything, so the next publish cannot decide the
     * artifact is unchanged.
     *
     * The escape hatch for the one case the checksum comparison gets wrong: the ledger says an
     * identical artifact is already published, but the files are not actually there — a wiped
     * web root, a fresh environment restored from a database dump, a filesystem handle repointed
     * somewhere new. Nothing here inspects the store, so nothing here can notice.
     */
    public function forget(IndexDefinition $index): void
    {
        Craft::$app->getDb()->createCommand()
            ->update(Install::TABLE_ARTIFACTS, [
                'status' => self::STATUS_SUPERSEDED,
                'dateUpdated' => Db::prepareDateForDb(new \DateTime()),
            ], ['indexUid' => $index->uid, 'status' => self::STATUS_LIVE])
            ->execute();
    }

    public function nextVersion(string $indexUid): int
    {
        $max = (new Query())
            ->from(Install::TABLE_ARTIFACTS)
            ->where(['indexUid' => $indexUid])
            ->max('version');

        return $max === null ? 1 : (int)$max + 1;
    }

    /**
     * Removes every published file and ledger row for an index.
     *
     * Takes a uid rather than a definition because the caller is usually the project-config
     * handler reacting to a deletion, by which point the definition is already gone. The ledger's
     * `files` column is a complete inventory — the pointer included — so nothing here needs to
     * know the index's handle to find what it published.
     */
    public function deleteForIndex(string $indexUid): void
    {
        $rows = (new Query())
            ->select(['files'])
            ->from(Install::TABLE_ARTIFACTS)
            ->where(['indexUid' => $indexUid])
            ->all();

        $files = [];

        foreach ($rows as $row) {
            foreach ((array)Json::decodeIfJson($row['files'] ?? '[]') as $file) {
                $files[$file] = true;
            }
        }

        Plugin::getInstance()->publisher->prune(array_keys($files));

        Craft::$app->getDb()->createCommand()
            ->delete(Install::TABLE_ARTIFACTS, ['indexUid' => $indexUid])
            ->execute();
    }

    /**
     * Removes published files and ledger rows for indexes that no longer exist.
     *
     * The counterpart to `Records::deleteOrphans()`, and the more important half: orphaned rows
     * waste a little storage, but orphaned *artifacts* sit in the web root being served forever.
     *
     * @param list<string> $keepUids Uids currently defined in project config.
     * @return int Indexes cleaned up.
     */
    public function deleteOrphans(array $keepUids): int
    {
        $query = (new Query())
            ->select(['indexUid'])
            ->distinct()
            ->from(Install::TABLE_ARTIFACTS);

        if ($keepUids !== []) {
            $query->where(['not', ['indexUid' => $keepUids]]);
        }

        $orphans = $query->column();

        foreach ($orphans as $uid) {
            $this->deleteForIndex((string)$uid);
        }

        return count($orphans);
    }

    /**
     * Deletes files in an index's publish directory that nothing references.
     *
     * Pruning only ever deletes what a ledger row lists, so a file no row lists is invisible to
     * it and stays forever: shards from a publish that failed after writing them, or files left
     * behind when the database was restored to a point before they were published. Their names
     * are content-addressed, so a shard no retained row lists and the live pointer does not name
     * is unreachable by construction, and safe to remove.
     *
     * Takes the same lock as publishing, without waiting. A publish can adopt an existing shard
     * by name before its ledger row exists, and sweeping in that window would delete a file the
     * new pointer is about to name.
     *
     * @return list<string>|null Paths deleted, or null when a publish held the lock.
     */
    public function sweep(IndexDefinition $index): ?array
    {
        return $this->locked($index->uid, 0, function() use ($index): array {
            $publisher = Plugin::getInstance()->publisher;
            $store = $publisher->store();
            $keep = [];

            $rows = (new Query())
                ->select(['siteId', 'files'])
                ->from(Install::TABLE_ARTIFACTS)
                ->where(['indexUid' => $index->uid])
                ->all();

            // Every directory this index has published into: the combined one, each site it
            // publishes now, and any site it published before.
            $scopes = [null => null];

            foreach ([...$this->scopes($index), ...array_column($rows, 'siteId')] as $siteId) {
                $scopes[$this->scopeKey($siteId === null ? null : (int)$siteId)] = $siteId === null ? null : (int)$siteId;
            }

            foreach ($rows as $row) {
                foreach ((array)Json::decodeIfJson($row['files'] ?? '[]') as $file) {
                    $keep[$file] = true;
                }
            }

            $listed = [];

            foreach ($scopes as $siteId) {
                $keep[$publisher->path($index, Publisher::POINTER, $siteId)] = true;

                // Whatever a live pointer names is kept even if the ledger has lost track of it:
                // a restored database can be older than the pointer, and that pointer is being
                // served.
                $pointer = $publisher->pointer($index, $siteId);

                foreach ($pointer['shards'] ?? [] as $shard) {
                    $path = $publisher->path($index, (string)($shard['file'] ?? ''), $siteId);
                    $keep[$path] = $keep["{$path}.gz"] = $keep["{$path}.br"] = true;
                }

                if (isset($pointer['lookup']['file'])) {
                    $keep[$publisher->path($index, (string)$pointer['lookup']['file'], $siteId)] = true;
                }

                $listed += $store->files($publisher->directory($index, $siteId));
            }

            $deleted = [];

            foreach ($listed as $path => $modified) {
                if (isset($keep[$path])) {
                    continue;
                }

                $name = basename($path);
                $stray = preg_match(self::CONTENT_ADDRESSED, $name) === 1
                    || (str_contains($name, '.tmp.') && $modified !== null && $modified < time() - self::STALE_TEMPORARY);

                if ($stray) {
                    $store->delete($path);
                    $deleted[] = $path;
                }
            }

            return $deleted;
        });
    }

    /**
     * Runs a callback holding the index's publish lock.
     *
     * @template T
     * @param callable(): T $callback
     * @param mixed $busy Returned instead when `$timeout` is zero and the lock is taken.
     * @return T
     */
    private function locked(string $indexUid, int $timeout, callable $callback, mixed $busy = null): mixed
    {
        $mutex = Craft::$app->getMutex();
        $name = "caffeine:publish:{$indexUid}";

        if (!$mutex->acquire($name, $timeout)) {
            if ($timeout === 0) {
                return $busy;
            }

            throw new RuntimeException("Another Caffeine publish of this index has held the lock for over {$timeout}s.");
        }

        try {
            return $callback();
        } finally {
            $mutex->release($name);
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private function record(IndexDefinition $index, int $version, string $status, array $values): void
    {
        $now = Db::prepareDateForDb(new \DateTime());

        Craft::$app->getDb()->createCommand()->insert(Install::TABLE_ARTIFACTS, array_merge([
            'indexUid' => $index->uid,
            'version' => $version,
            'status' => $status,
            'recordCount' => 0,
            'byteSize' => 0,
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ], array_map(
            fn($value) => is_array($value) ? Json::encode($value) : $value,
            $values,
        )))->execute();
    }
}
