<?php

namespace App\Http\Controllers\API;

use App\Models\User;
use Illuminate\Http\Request;
use App\Http\Controllers\API\BaseAPIController;

class DashboardController extends BaseAPIController
{
    public function signups(Request $request)
    {
        $validated = $request->validate([
            'days' => 'sometimes|integer|min:1|max:30',
        ]);

        $days = (int) ($validated['days'] ?? 7);
        $start = now()->subDays($days - 1)->startOfDay();

        // User's CompanyScope and SoftDeletes apply automatically:
        // tenant admins see their company only, super admin sees everyone.
        $counts = User::query()
            ->where('created_at', '>=', $start)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->groupByRaw('DATE(created_at)')
            ->pluck('total', 'day');

        $data = [];
        for ($i = 0; $i < $days; $i++) {
            $date = $start->copy()->addDays($i);
            $key = $date->toDateString();

            $data[] = [
                'date' => $key,
                'label' => $date->format('D'),
                'count' => (int) ($counts[$key] ?? 0),
            ];
        }

        return $this->handleResponse([
            'status' => true,
            'message' => 'Signups fetched successfully',
            'data' => $data,
            'meta' => [
                'days' => $days,
                'total' => array_sum(array_column($data, 'count')),
            ],
            'code' => 200,
        ]);
    }
}
