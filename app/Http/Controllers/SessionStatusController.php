<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SessionStatusController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['identity' => $user ? $user->getAuthIdentifier().':'.$user->getRawOriginal('role') : null]);
    }
}
