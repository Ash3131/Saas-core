<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use App\Models\User;
use App\Models\Role;
use App\Models\Company;
use App\Models\ActivityLog;
use App\Models\Scopes\CompanyScope;
use Illuminate\Support\Facades\Hash;
use App\Interfaces\UserRepositoryInterface;
use App\Notifications\UserCreatedNotification;

class UserService
{
    protected $userRepo;

    public function __construct(UserRepositoryInterface $userRepo)
    {
        $this->userRepo = $userRepo;
    }

    private function logActivity($action, $model, $old = null, $new = null)
    {
        ActivityLog::create([
            'user_id' => auth()->id(),
            'company_id' => $model->company_id ?? auth()->user()?->company_id,
            'action' => $action,
            'subject_type' => get_class($model),
            'subject_id' => $model->id,
            'old_values' => $old,
            'new_values' => $new,
        ]);
    }

    private function allowedUserUpdateData(array $data): array
    {
        // Only these fields are updatable
        $allowed = ['name', 'email', 'password'];

        return array_intersect_key($data, array_flip($allowed));
    }

    private function isSuperAdmin(): bool
    {
        $user = auth()->user();
        return $user && $user->hasRole('super_admin');
    }

    private function isUnauthorizedTenant($user)
    {

        return !$this->isSuperAdmin() &&
               $user->company_id !== auth()->user()->company_id;
    }

    private function actorCanAssignRoles(): bool
    {
        $actor = auth()->user();

        return $actor && ($actor->hasRole('super_admin') || $actor->hasRole('admin'));
    }

    private function validateRoleChange($targetUser, string $newRole)
    {
        if (!in_array($newRole, ['admin', 'user'], true)) {
            return [
                'status' => false,
                'message' => 'Invalid role',
                'code' => 422
            ];
        }

        if (!$this->actorCanAssignRoles()) {
            return [
                'status' => false,
                'message' => 'You do not have permission to change roles',
                'code' => 403
            ];
        }

        if ($targetUser->id === auth()->id()) {
            return [
                'status' => false,
                'message' => 'You cannot change your own role',
                'code' => 403
            ];
        }

        if ($targetUser->hasRole('super_admin')) {
            return [
                'status' => false,
                'message' => 'Super admin role cannot be changed',
                'code' => 403
            ];
        }

        if (!$this->isSuperAdmin() && $targetUser->company_id !== auth()->user()->company_id) {
            return [
                'status' => false,
                'message' => 'Unauthorized access',
                'code' => 403
            ];
        }

        return null;
    }

    public function getUsers($filters)
    {
        $users = $this->userRepo->getAll($filters);

        return [
            'status' => true,
            'message' => 'Users fetched successfully',
            'data' => $users['data'],
            'meta' => $users['meta'],
            'code' => 200
        ];
    }

    public function getUserById($id)
    {
        $user = $this->userRepo->findById($id);
    
        if (!$user) {
            return [
                'status' => false,
                'message' => 'User not found',
                'code' => 404
            ];
        }
    
        // Tenant check
        if ($this->isUnauthorizedTenant($user)) {
            
            return [
                'status' => false,
                'message' => 'Unauthorized access',
                'code' => 403
            ];
        }
    
        return [
            'status' => true,
            'message' => 'User fetched successfully',
            'data' => $user,
            'code' => 200
        ];
    }

    public function updateUser($id, $data)
    {
        $roleName = $data['role'] ?? null;
        unset($data['role']);

        $hasCompany = array_key_exists('company_id', $data);
        $companyId = $data['company_id'] ?? null;
        unset($data['company_id']);

        $data = $this->allowedUserUpdateData($data);
    
        // Get user WITHOUT scope for validation
        $user = User::withoutGlobalScope(CompanyScope::class)->find($id);
    
        if (!$user) {
            return [
                'status' => false,
                'message' => 'User not found',
                'code' => 404
            ];
        }
    
        if ($this->isUnauthorizedTenant($user)) {
            return [
                'status' => false,
                'message' => 'Unauthorized access',
                'code' => 403
            ];
        }

        if ($hasCompany) {
            if (!$this->isSuperAdmin()) {
                return [
                    'status' => false,
                    'message' => 'You do not have permission to change companies',
                    'code' => 403
                ];
            }

            if ($companyId === null) {
                return [
                    'status' => false,
                    'message' => 'Company is required',
                    'code' => 422
                ];
            }

            if ((int) $companyId !== (int) $user->company_id) {
                if ($user->hasRole('super_admin')) {
                    return [
                        'status' => false,
                        'message' => 'Super admin company cannot be changed',
                        'code' => 403
                    ];
                }

                if (!Company::whereKey($companyId)->exists()) {
                    return [
                        'status' => false,
                        'message' => 'Company not found',
                        'code' => 422
                    ];
                }

                $data['company_id'] = (int) $companyId;
            }
        }

        $currentRole = $user->roles()->pluck('name')->first();
        $roleChanged = $roleName !== null && $roleName !== $currentRole;
        $newRole = null;

        if ($roleChanged) {
            $roleError = $this->validateRoleChange($user, $roleName);

            if ($roleError) {
                return $roleError;
            }

            $newRole = Role::where('name', $roleName)->first();

            if (!$newRole) {
                return [
                    'status' => false,
                    'message' => 'Role not found',
                    'code' => 422
                ];
            }
        }
    
        $hidden = ['password', 'remember_token', 'updated_at', 'created_at'];
    
        $oldData = collect($user->toArray())->except($hidden)->toArray();
    
        // Hash password if present
        if (!empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        }
    
        $updatedUser = $this->userRepo->update($id, $data);

        if ($roleChanged) {
            $updatedUser->roles()->sync([$newRole->id]);
        }
    
        // Get fresh data AFTER update
        $newData = collect($updatedUser->fresh()->toArray())->except($hidden)->toArray();
    
        $changedNew = array_diff_assoc($newData, $oldData);
        $changedOld = array_intersect_key($oldData, $changedNew);

        if ($roleChanged) {
            $changedOld['role'] = $currentRole;
            $changedNew['role'] = $roleName;
        }
    
        if (empty($changedNew)) {
            return [
                'status' => true,
                'message' => 'User updated successfully',
                'data' => $updatedUser,
                'code' => 200
            ];
        }

        // Keep the name in the log so Activity Logs can label role-only updates.
        if (!isset($changedOld['name']) && !isset($changedNew['name'])) {
            $changedOld['name'] = $oldData['name'] ?? $user->name;
            $changedNew['name'] = $newData['name'] ?? $user->name;
        }
    
        $this->logActivity(
            'updated',
            $updatedUser,
            $changedOld,
            $changedNew
        );
    
        return [
            'status' => true,
            'message' => 'User updated successfully',
            'data' => $updatedUser,
            'code' => 200
        ];
    }

    public function createUser($data)
    {
        $roleName = $data['role'] ?? 'user';
        unset($data['role']);

        $companyId = $data['company_id'] ?? null;
        unset($data['company_id']);

        if (!in_array($roleName, ['admin', 'user'], true)) {
            return [
                'status' => false,
                'message' => 'Invalid role',
                'code' => 422
            ];
        }

        if ($roleName === 'admin' && !$this->actorCanAssignRoles()) {
            return [
                'status' => false,
                'message' => 'You do not have permission to assign roles',
                'code' => 403
            ];
        }

        if ($this->isSuperAdmin()) {
            if (!$companyId) {
                return [
                    'status' => false,
                    'message' => 'Company is required',
                    'code' => 422
                ];
            }

            if (!Company::whereKey($companyId)->exists()) {
                return [
                    'status' => false,
                    'message' => 'Company not found',
                    'code' => 422
                ];
            }

            $data['company_id'] = (int) $companyId;
        } else {
            $data['company_id'] = auth()->user()->company_id;
        }

        $role = Role::where('name', $roleName)->first();

        if (!$role) {
            return [
                'status' => false,
                'message' => 'Role not found',
                'code' => 422
            ];
        }

        $data['password'] = Hash::make($data['password']);
    
        $user = $this->userRepo->create($data);
        $user->roles()->sync([$role->id]);

        $admin = auth()->user();

        if ($admin) {
            $admin->notify(new UserCreatedNotification($user));
        }

        $newValues = $user->toArray();
        $newValues['role'] = $roleName;

        $this->logActivity(
            'created',
            $user,
            null,
            $newValues
        );
    
        return [
            'status' => true,
            'message' => 'User created successfully',
            'data' => $user,
            'code' => 201
        ];
    }

    public function deleteUser($id)
    {
        $user = User::withoutGlobalScope(CompanyScope::class)->find($id);

        if (!$user) {
            return [
                'status' => false,
                'message' => 'User not found',
                'code' => 404
            ];
        }

        if ($this->isUnauthorizedTenant($user)) {
            return [
                'status' => false,
                'message' => 'Unauthorized access',
                'code' => 403
            ];
        }

        $oldData = collect($user->toArray())
            ->except(['password', 'remember_token', 'updated_at', 'created_at'])
            ->toArray();

        $deleted = $this->userRepo->delete($id);

        if (!$deleted) {
            return [
                'status' => false,
                'message' => 'Delete failed',
                'code' => 500
            ];
        }

        $this->logActivity('deleted', $user, $oldData, null);

        return [
            'status' => true,
            'message' => 'User deleted successfully',
            'data' => null,
            'code' => 200
        ];
    }
}
