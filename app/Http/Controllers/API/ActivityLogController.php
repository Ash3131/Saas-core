<?php

namespace App\Http\Controllers\API;

use App\Models\ActivityLog;
use Illuminate\Http\Request;
use App\Http\Controllers\API\BaseAPIController;

class ActivityLogController extends BaseAPIController
{
    public function index(Request $request)
    {
        $validated = $request->validate([
            'per_page' => 'sometimes|integer|min:1|max:50',
        ]);

        $perPage = (int) ($validated['per_page'] ?? 8);
        $user = $request->user();

        $query = ActivityLog::with('actor')->latest('id');

        if (!$user->hasRole('super_admin')) {
            $query->where('company_id', $user->company_id);
        }

        $logs = $query->paginate($perPage);

        $data = collect($logs->items())->map(function ($log) {
            $old = $log->old_values ?? [];
            $new = $log->new_values ?? [];

            return [
                'id' => $log->id,
                'action' => $log->action,
                'subject' => class_basename($log->subject_type) . ' #' . $log->subject_id,
                'label' => $new['name'] ?? $old['name'] ?? null,
                'actor' => $log->actor?->name,
                'created_at' => $log->created_at,
            ];
        });

        return $this->handleResponse([
            'status' => true,
            'message' => 'Activity logs fetched successfully',
            'data' => $data,
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
            'code' => 200,
        ]);
    }
}
