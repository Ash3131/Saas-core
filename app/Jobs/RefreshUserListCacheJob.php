<?php

namespace App\Jobs;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class RefreshUserListCacheJob implements ShouldQueue
{
    use Queueable;

    protected $filters;
    protected $companyId;
    protected $key;
    protected $lockKey;

    public function __construct($filters, $companyId, $key, $lockKey)
    {
        $this->filters = $filters;
        $this->companyId = $companyId;
        $this->key = $key;
        $this->lockKey = $lockKey;
    }

    public function handle()
    {
            $query = User::with('roles');

            if ($this->companyId) {
                $query->where('company_id', $this->companyId);
            }

            if (!empty($this->filters['search'])) {
                $search = $this->filters['search'];

                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%");
                });
            }

            if (!empty($this->filters['role'])) {
                $role = $this->filters['role'];

                $query->whereHas('roles', function ($q) use ($role) {
                    $q->where('name', $role);
                });
            }

            $allowedSorts = ['id', 'name', 'email', 'created_at'];

            $sortBy = in_array($this->filters['sort_by'] ?? null, $allowedSorts) ? $this->filters['sort_by'] : null;
            $sortOrder = ($this->filters['sort_order'] ?? 'asc') === 'desc' ? 'desc' : 'asc';
                    
            if ($sortBy) {
                $query->orderBy($sortBy, $sortOrder)->orderByDesc('id');
            } else {
                $query->latest()->orderByDesc('id');
            }

            $perPage = $this->filters['per_page'] ?? 10;

            $data = $query->paginate($perPage, ['*'], 'page', $this->filters['page'] ?? 1);

            $result = [
                'data' => collect($data->items())
                    ->map(function ($u) {
                        $row = $u->toArray();
                        $row['roles'] = $u->roles->pluck('name')->values()->all();

                        return $row;
                    })
                    ->toArray(),

                'meta' => [
                    'current_page' => $data->currentPage(),
                    'last_page' => $data->lastPage(),
                    'per_page' => $data->perPage(),
                    'total' => $data->total(),
                ]
            ];

            Cache::put(
                $this->key,
                $result,
                now()->addMinutes(10)
            );
    }
}