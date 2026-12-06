<?php

declare(strict_types=1);

namespace JustinHoltWeb\Caffeine\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use CraftCms\Cms\Support\Facades\Sites;
use Illuminate\Console\Command;
use JustinHoltWeb\Caffeine\Console\Commands\Concerns\ResolvesIndexes;
use JustinHoltWeb\Caffeine\Services\Artifacts;
use JustinHoltWeb\Caffeine\Services\Indexes;

/**
 * Checks that what is published matches what the stored records would compile to.
 *
 * Reads the artifact back out of the store, decodes it, and compares it against a fresh compile
 * — so it exercises the encoder, the decoder and the publisher against real content rather than
 * fixtures. Answers the operational question too: is what visitors are being served actually
 * current?
 */
class ArtifactVerifyCommand extends Command
{
    use CraftCommand;
    use ResolvesIndexes;

    #[\Override]
    protected $signature = 'caffeine:artifact:verify {handle : The index handle.}';

    #[\Override]
    protected $description = 'Checks that a published Caffeine artifact matches a fresh compile of its records.';

    #[\Override]
    protected $aliases = ['caffeine/artifact/verify'];

    public function handle(Indexes $indexes, Artifacts $artifacts): int
    {
        $handle = (string) $this->argument('handle');
        $index = $indexes->getByHandle($handle);

        if ($index === null) {
            $this->error("No index with the handle “{$handle}”.");

            return self::FAILURE;
        }

        $failed = false;

        foreach ($artifacts->scopes($index) as $siteId) {
            $label = $siteId === null ? '' : $this->escape(Sites::getSiteById($siteId, true)->handle ?? "site {$siteId}").': ';
            $published = $artifacts->published($index, $siteId);

            if ($published === null) {
                $this->error("  {$label}Nothing is published for “{$handle}”.");
                $failed = true;

                continue;
            }

            $fresh = $artifacts->compile($index, $published->version, $siteId)->toArray();
            $live = $published->toArray();

            $this->line(sprintf('  %sv%d, %d records', $label, $published->version, $published->recordCount()));

            if ($live === $fresh) {
                $this->info("  {$label}Published artifact matches a fresh compile.");

                continue;
            }

            $failed = true;
            $this->error("  {$label}Published artifact differs from a fresh compile.");

            foreach (array_keys($fresh) as $section) {
                if (($live[$section] ?? null) !== $fresh[$section]) {
                    $this->error("    {$section} differs");
                }
            }
        }

        if (! $failed) {
            return self::SUCCESS;
        }

        $this->warn('  Run caffeine:index:build then caffeine:artifact:publish.');

        return self::FAILURE;
    }
}
