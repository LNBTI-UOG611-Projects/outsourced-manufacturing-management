<?php

namespace App\Http\Controllers\Supervisor;

use App\Accounts\SupervisorStaffAccess;
use App\Http\Controllers\Controller;
use App\Manufacturing\WorkerQualifications;
use App\Models\User;
use App\UserRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

class QualificationsCapacityController extends Controller
{
    public function __construct(private readonly SupervisorStaffAccess $access, private readonly WorkerQualifications $qualifications) {}

    public function show(Request $request, User $worker): JsonResponse
    {
        $worker = $this->access->target($request, $worker);
        abort_unless($worker->supportedRole() === UserRole::Worker, 404);

        return response()->json($this->qualifications->details($worker, true))->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, User $worker): RedirectResponse
    {
        $this->qualifications->add($request, $worker);

        return $this->success('Qualification added.');
    }

    public function update(Request $request, User $worker): RedirectResponse
    {
        $this->qualifications->save($request, $worker);

        return $this->success('Qualification updated.');
    }

    private function success(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back();
    }
}
