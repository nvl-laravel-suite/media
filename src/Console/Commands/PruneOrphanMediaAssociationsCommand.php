<?php

declare(strict_types=1);

namespace Nvl\Media\Console\Commands;

use Illuminate\Console\Command;
use Nvl\Media\Models\MediaAssociation;
use Nvl\Support\Owners\PolymorphicOrphanScanner;

/**
 * Finds and removes media associations whose polymorphic owners no longer exist.
 */
final class PruneOrphanMediaAssociationsCommand extends Command
{
    protected $signature = 'nvl:media:prune-orphans
        {--chunk=500 : Maximum rows inspected per database chunk (1-1000)}
        {--limit= : Maximum orphaned associations to process}
        {--dry-run : Report orphaned associations without deleting}';

    protected $description = 'Prune orphaned NVL media associations whose owners have been permanently deleted';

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
            MediaAssociation::query(),
            'associable_type',
            'associable_id',
            static function (array $orphanIds): int {
                $deleted = MediaAssociation::query()->whereIn('id', $orphanIds)->delete();

                return is_int($deleted) ? $deleted : 0;
            },
            dryRun: $dryRun,
            chunkSize: $chunk,
            limit: $limit,
        );

        $this->info(sprintf(
            '%s %d orphaned media association(s) (scanned %d).',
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
