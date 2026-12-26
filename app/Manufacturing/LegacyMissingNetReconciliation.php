<?php

namespace App\Manufacturing;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class LegacyMissingNetReconciliation
{
    /** Refuse remote and preserved local connections before opening one. */
    public function assertDatabase(bool $command = false): void
    {
        $db = DB::connection();
        $target = ! $command && app()->environment('testing') ? 'iomdms_test' : 'iomdms_avishka_journey_demo';
        $localProfile = app()->environment('local', 'testing') || (app()->environment('journey-demo.local') && config('app.debug') === true);
        if (! $localProfile || $db->getDriverName() !== 'pgsql' || $db->getConfig('host') !== '127.0.0.1'
            || (string) $db->getConfig('port') !== '5432' || $db->getDatabaseName() !== $target) {
            throw new RuntimeException('Reconciliation is restricted to the explicitly selected isolated local journey-demo database.');
        }
        $identity = $db->selectOne('SELECT current_database() AS db, host(inet_server_addr()) AS host, inet_server_port() AS port');
        if ($identity->db !== $target || $identity->host !== '127.0.0.1' || (int) $identity->port !== 5432) {
            throw new RuntimeException('Actual reconciliation database identity does not match the isolated local target.');
        }
    }

    /** @return array{migration_required: bool, candidates: list<array<string, mixed>>, review: list<array<string, string>>} */
    public function preview(): array
    {
        $this->assertDatabase();

        return DB::transaction(function (): array {
            if (DB::transactionLevel() === 1) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            }

            return $this->scan();
        });
    }

    /** @return array{migration_required: bool, candidates: list<array<string, mixed>>, review: list<array<string, string>>} */
    private function scan(): array
    {
        $upgraded = DB::scalar("SELECT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'iomdms' AND table_name = 'stock_item_discrepancies' AND column_name = 'originating_handover_id')");
        $rows = DB::table('iomdms.stock_handover_items as line')->join('iomdms.stock_handovers as h', 'h.handover_id', '=', 'line.handover_id')
            ->join('iomdms.route_assignments as assignment', 'assignment.assign_id', '=', 'h.route_assignment_id')
            ->join('iomdms.stock_items as i', 'i.item_id', '=', 'line.stock_item_id')->join('iomdms.stocks as s', 's.stock_id', '=', 'i.stock_id')
            ->join('iomdms.system_users as receiver', 'receiver.user_id', '=', 'h.to_user_id')
            ->join('iomdms.system_users as worker', 'worker.user_id', '=', 's.outside_worker_id')
            ->where('line.outcome', 'not_transferred')->where('line.missing', true)->whereIn('h.type', ['company_to_driver', 'driver_to_worker'])
            ->orderBy('h.handover_id')->orderBy('line.stock_item_id')
            ->get(['h.*', 'line.stock_item_id', 'line.verified_by', 'line.verified_at', 'i.unique_net_no', 'i.stock_id as item_stock_id', 'assignment.delivery_staff_id', 'receiver.role as receiver_role', 'receiver.name as receiver_name', 'worker.name as worker_name', 's.outside_worker_id']);
        $issues = DB::table('iomdms.stock_item_discrepancies')->whereIn('stock_item_id', $rows->pluck('stock_item_id'))->where('category', 'missing_item')->get()->groupBy('stock_item_id');
        $audits = DB::table('iomdms.audit_logs')->where('entity_type', 'stock_handover')->whereIn('entity_id', $rows->pluck('handover_id'))
            ->whereIn('action', ['stock_company_to_driver', 'stock_driver_to_worker'])->get()->groupBy('entity_id');
        $candidates = $review = [];
        foreach ($rows as $row) {
            $prior = $issues->get($row->stock_item_id, collect());
            if ($upgraded && $prior->contains(fn ($issue) => $issue->originating_handover_id === $row->handover_id)) {
                continue;
            }
            $evidence = $audits->get($row->handover_id, collect());
            $facts = $evidence->count() === 1 ? json_decode($evidence->first()->new_values, true) : null;
            $valid = (int) $row->protocol_version === 1 && in_array($row->status, ['partial', 'failed'], true)
                && $row->stock_id === $row->item_stock_id
                && $row->receiver_confirmed_by === $row->to_user_id && $row->verified_by === $row->to_user_id
                && $row->receiver_confirmed_at !== null && $row->verified_at !== null
                && CarbonImmutable::parse($row->receiver_confirmed_at)->equalTo(CarbonImmutable::parse($row->verified_at))
                && $evidence->count() === 1 && $evidence->first()->actor_user_id === $row->to_user_id
                && CarbonImmutable::parse($evidence->first()->timestamp)->equalTo(CarbonImmutable::parse($row->receiver_confirmed_at))
                && ($facts['recipient'] ?? null) === $row->to_user_id
                && ($facts['receiver_verified'] ?? false) === true && ($facts['outcomes'][$row->stock_item_id] ?? null) === 'not_transferred'
                && (($row->type === 'company_to_driver' && $row->receiver_role === 'delivery_staff' && $row->to_user_id === $row->delivery_staff_id)
                    || ($row->type === 'driver_to_worker' && $row->receiver_role === 'outside_worker' && $row->to_user_id === $row->outside_worker_id && $row->from_user_id === $row->delivery_staff_id));
            if (! $valid || $prior->contains(fn ($issue) => ! $upgraded || $issue->originating_handover_id === null)) {
                $review[] = ['net' => $row->unique_net_no, 'handover' => $row->handover_id, 'reason' => 'Ambiguous receiver evidence or an existing unlinked missing-item report; manual review required.'];

                continue;
            }
            $candidates[] = ['item_id' => $row->stock_item_id, 'net' => $row->unique_net_no, 'worker' => $row->worker_name,
                'handover_id' => $row->handover_id, 'reported_by' => $row->to_user_id, 'receiver' => $row->receiver_name,
                'reported_at' => $row->receiver_confirmed_at, 'type' => $row->type];
        }

        return ['migration_required' => ! $upgraded, 'candidates' => $candidates, 'review' => $review];
    }

    /** Explicit execution only; the command independently rechecks its stricter demo-only boundary. @return int */
    public function execute(): int
    {
        $this->assertDatabase();

        return DB::transaction(function (): int {
            DB::select('SELECT pg_advisory_xact_lock(?)', [81219001]);
            $preview = $this->scan();
            if ($preview['migration_required']) {
                throw new RuntimeException('The discrepancy provenance migration must be separately approved and applied before execution.');
            }
            foreach ($preview['candidates'] as $row) {
                $header = DB::table('iomdms.stock_handovers')->where('handover_id', $row['handover_id'])->firstOrFail();
                app(NetDiscrepancies::class)->receipt($header, [$row['item_id']],
                    'Legacy reconciliation: '.$row['net'].' was explicitly not received in the original finalized receiver confirmation. Historical receipt evidence is the source; no inspection is implied.',
                    $row['reported_at'], 'legacy_reconciliation');
            }

            return count($preview['candidates']);
        }, 3);
    }
}
