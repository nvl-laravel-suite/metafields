<?php

declare(strict_types=1);

namespace Nvl\Metafields\Console\Commands;

use Illuminate\Console\Command;
use Nvl\Metafields\Models\Metafield;
use Nvl\Metafields\Models\MetafieldTranslation;
use Nvl\Support\Owners\PolymorphicOrphanScanner;

/**
 * Finds and removes metafield values whose polymorphic owners no longer exist.
 */
final class PruneOrphanMetafieldsCommand extends Command
{
    protected $signature = 'nvl:metafields:prune-orphans
        {--chunk=500 : Maximum rows inspected per database chunk (1-1000)}
        {--limit= : Maximum orphaned metafields to process}
        {--dry-run : Report orphaned metafields without deleting}';

    protected $description = 'Prune orphaned NVL metafield values whose owners have been permanently deleted';

    public function handle(): int
    {
        $chunk = $this->positiveIntOption('chunk', 500, 1000);
        if ($chunk === null) {
            $this->error('The --chunk option must be an integer between 1 and 1000.');

            return self::FAILURE;
        }

        $limitRaw = $this->option('limit');
        $limit = null;
        if ($limitRaw !== null) {
            $limit = $this->positiveIntOption('limit', 0, 1_000_000);
            if ($limit === null) {
                $this->error('The --limit option must be a positive integer.');

                return self::FAILURE;
            }
        }

        $dryRun = (bool) $this->option('dry-run');

        $result = PolymorphicOrphanScanner::pruneOrphans(
            Metafield::query()->withTrashed(),
            'metafieldable_type',
            'metafieldable_id',
            static function (array $orphanIds): int {
                MetafieldTranslation::query()->withTrashed()->whereIn('metafield_id', $orphanIds)->forceDelete();
                $deleted = Metafield::query()->withTrashed()->whereIn('id', $orphanIds)->forceDelete();

                return is_int($deleted) ? $deleted : 0;
            },
            dryRun: $dryRun,
            chunkSize: $chunk,
            limit: $limit,
        );

        $this->info(sprintf(
            '%s %d orphaned metafield(s) (scanned %d).',
            $dryRun ? 'Dry run: found' : 'Pruned',
            $dryRun ? $result['orphans'] : $result['deleted'],
            $result['scanned'],
        ));

        if ($result['unknown_types'] !== []) {
            $this->warn('Skipped unregistered/missing owner morph types: '.implode(', ', $result['unknown_types']));
        }

        return self::SUCCESS;
    }

    private function positiveIntOption(string $name, int $default, int $maximum): ?int
    {
        $raw = $this->option($name) ?? $default;
        if (! is_int($raw) && ! is_string($raw)) {
            return null;
        }
        $parsed = filter_var($raw, FILTER_VALIDATE_INT);

        return is_int($parsed) && $parsed >= 1 && $parsed <= $maximum ? $parsed : null;
    }
}
