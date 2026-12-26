<?php

namespace App\Console\Commands;

use App\Manufacturing\LegacyMissingNetReconciliation;
use Illuminate\Console\Command;
use Throwable;

final class ReconcileMissingNetDiscrepancies extends Command
{
    protected $signature = 'iomdms:reconcile-missing-nets {--database= : Must explicitly equal iomdms_avishka_journey_demo} {--execute : Create OPEN reports; default is a read-only dry run}';

    protected $description = 'Preview legacy finalized missing NETs in the isolated local journey demo; explicit execution preserves historical provenance.';

    public function handle(LegacyMissingNetReconciliation $reconciliation): int
    {
        if ($this->option('database') !== 'iomdms_avishka_journey_demo') {
            $this->error('Explicit --database=iomdms_avishka_journey_demo is required; this command never switches database configuration.');

            return self::FAILURE;
        }
        try {
            $reconciliation->assertDatabase(command: true);
            $preview = $reconciliation->preview();
            $this->line($this->option('execute') ? 'Explicit reconciliation execution' : 'DRY RUN — no records changed');
            $this->table(['NET', 'Worker', 'Receiver', 'Historical confirmation', 'Handover'], array_map(fn (array $row): array => [$row['net'], $row['worker'], $row['receiver'], $row['reported_at'], $row['handover_id']], $preview['candidates']));
            foreach ($preview['review'] as $row) {
                $this->warn($row['net'].': '.$row['reason']);
            }
            if ($this->option('execute')) {
                if ($preview['review'] !== []) {
                    throw new \RuntimeException('Ambiguous records require manual review before reconciliation; nothing was written.');
                }
                $this->info('Created '.$reconciliation->execute().' open missing-item reports.');
            } elseif ($preview['migration_required']) {
                $this->warn('Preview only: provenance migration is not applied; execution is blocked.');
            }

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error instanceof \RuntimeException ? $error->getMessage() : 'Reconciliation failed safely; inspect local logs without exposing credentials.');

            return self::FAILURE;
        }
    }
}
