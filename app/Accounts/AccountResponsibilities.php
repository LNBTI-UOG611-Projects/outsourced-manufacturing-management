<?php

namespace App\Accounts;

use App\Manufacturing\WorkerItemCustody;
use App\Models\User;
use App\UserRole;
use App\Zones\AssignmentPeriod;
use Illuminate\Support\Facades\DB;

final class AccountResponsibilities
{
    /** @return list<string> */
    public function warnings(User $account): array
    {
        $warnings = $this->assignmentWarnings($account);
        if ($account->supportedRole() === UserRole::Driver) {
            $warnings[] = 'Unresolved stock custody cannot be determined here; authorized operational staff must review handovers and discrepancies.';
        } elseif ($account->supportedRole() === UserRole::Worker) {
            $warnings[] = 'Individual stock item custody requires authorized manufacturing review.';
        }

        return $warnings;
    }

    /** @return list<string> */
    private function assignmentWarnings(User $account, bool $currentOrFuture = false): array
    {
        $warnings = [];
        $id = $account->getKey();
        if ($account->supportedRole() === UserRole::Driver) {
            $count = DB::table('iomdms.route_assignments')->where('delivery_staff_id', $id)->whereIn('status', ['scheduled', 'in_progress'])->count();
            if ($count > 0) {
                $warnings[] = "$count scheduled or in-progress route assignment(s) require Supervisor review.";
            }
        }
        if ($account->supportedRole() === UserRole::Supervisor || $account->supportedRole() === UserRole::Manager) {
            $column = $account->supportedRole() === UserRole::Supervisor ? 'supervisor_id' : 'manager_id';
            $assignments = DB::table('iomdms.supervisor_zone_assignments')->where($column, $id)->whereIn('status', ['active', 'scheduled']);
            if ($currentOrFuture) {
                $assignments->where(fn ($dates) => $dates->whereNull('effective_to')->orWhereDate('effective_to', '>=', AssignmentPeriod::today()));
            }
            $count = $assignments->count();
            if ($count > 0) {
                $warnings[] = "$count scheduled or active zone assignment(s) require review.";
            }
        }
        if ($account->supportedRole() === UserRole::Worker) {
            $count = DB::table('iomdms.stocks')->where('outside_worker_id', $id)->whereIn('status', ['planned', 'in_progress'])->count();
            if ($count > 0) {
                $warnings[] = "$count planned or in-progress stock commitment(s) require Supervisor review.";
            }
        }

        return $warnings;
    }

    /** @return list<string> */
    public function blockingWarnings(User $account): array
    {
        $warnings = $this->assignmentWarnings($account, true);
        if (! in_array($account->supportedRole(), [UserRole::Worker, UserRole::Driver], true)) {
            return $warnings;
        }
        $items = DB::table('iomdms.stock_items as item')->join('iomdms.stocks as stock', 'stock.stock_id', '=', 'item.stock_id');
        if ($account->supportedRole() === UserRole::Worker) {
            $items->where('stock.outside_worker_id', $account->getKey());
        } else {
            $items->whereExists(fn ($query) => $query->selectRaw('1')->from('iomdms.stock_handover_items as line')
                ->join('iomdms.stock_handovers as handover', 'handover.handover_id', '=', 'line.handover_id')
                ->whereColumn('line.stock_item_id', 'item.item_id')
                ->where(fn ($actors) => $actors->where('handover.from_user_id', $account->getKey())->orWhere('handover.to_user_id', $account->getKey())));
        }
        $items = $items->get(['item.item_id', 'item.stock_id', 'stock.outside_worker_id', 'item.completed_at']);
        $evidence = app(WorkerItemCustody::class)->evidence($items);
        foreach ($evidence as $facts) {
            if (($facts['holder'] === $account->getKey() && in_array($facts['holderKind'], ['worker', 'driver'], true)) || $facts['state'] === 'needs_review') {
                $warnings[] = 'Outstanding or unresolved item custody requires authorized operational review.';
                break;
            }
        }

        return $warnings;
    }
}
