<?php

namespace App\Distribution;

use Illuminate\Support\Facades\DB;
use stdClass;

/** Read-only receipt history; callers must first authorize the requested stocks. */
final class StockReceiptHistory
{
    /** @param list<string> $stocks
     * @return array<string, list<array<string, mixed>>>
     */
    public function forStocks(array $stocks): array
    {
        if ($stocks === []) {
            return [];
        }
        $headers = DB::table('iomdms.stock_handovers as h')
            ->join('iomdms.system_users as sender', 'sender.user_id', '=', 'h.from_user_id')
            ->join('iomdms.system_users as receiver', 'receiver.user_id', '=', 'h.to_user_id')
            ->leftJoin('iomdms.system_users as verifier', 'verifier.user_id', '=', 'h.receiver_confirmed_by')
            ->whereIn('h.stock_id', $stocks)->whereIn('h.protocol_version', [1, 2, 3])
            ->whereIn('h.type', ['company_to_driver', 'driver_to_worker', 'worker_to_driver', 'driver_to_company'])
            ->orderBy('h.offered_at')->orderBy('h.handover_id')
            ->get(['h.handover_id', 'h.stock_id', 'h.route_assignment_id', 'h.type', 'h.status', 'h.offered_at', 'h.receiver_confirmed_at', 'h.receiver_confirmed_by',
                'sender.name as sender_name', 'sender.role as sender_role', 'receiver.name as receiver_name', 'receiver.role as receiver_role', 'verifier.name as verified_by']);
        $lines = DB::table('iomdms.stock_handover_items as line')->join('iomdms.stock_items as item', 'item.item_id', '=', 'line.stock_item_id')
            ->whereIn('line.handover_id', $headers->pluck('handover_id'))->orderBy('item.unique_net_no')
            ->get(['line.handover_id', 'line.outcome', 'line.verified_by', 'line.verified_at', 'item.unique_net_no'])->groupBy('handover_id');
        $result = [];
        foreach ($headers as $header) {
            $items = $lines->get($header->handover_id, collect());
            $finalized = in_array($header->status, ['completed', 'partial', 'failed'], true) && $header->receiver_confirmed_by !== null && $header->receiver_confirmed_at !== null;
            $verified = $items->filter(fn (stdClass $line): bool => $finalized && $line->verified_by === $header->receiver_confirmed_by && $line->verified_at !== null);
            $received = $verified->where('outcome', 'transferred')->pluck('unique_net_no')->values()->all();
            $missing = $verified->where('outcome', 'not_transferred')->pluck('unique_net_no')->values()->all();
            $result[$header->stock_id][] = ['handover_id' => $header->handover_id, 'assignment_id' => $header->route_assignment_id,
                'type' => $header->type, 'status' => $header->status, 'offered_at' => $header->offered_at,
                'confirmed_at' => $finalized ? $header->receiver_confirmed_at : null, 'verified_by' => $finalized ? $header->verified_by : null,
                'sender_name' => $header->sender_name, 'sender_role' => $header->sender_role, 'receiver_name' => $header->receiver_name, 'receiver_role' => $header->receiver_role,
                'offered' => $items->count(), 'received' => count($received), 'not_received' => count($missing),
                'offered_numbers' => $items->pluck('unique_net_no')->values()->all(), 'received_numbers' => $received, 'not_received_numbers' => $missing];
        }

        return $result;
    }
}
