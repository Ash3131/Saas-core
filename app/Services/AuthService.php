<?php

namespace App\Services;

use App\Models\Role;
use App\Models\Company;
use Illuminate\Support\Facades\Hash;
use App\Interfaces\UserRepositoryInterface;

class AuthService
{
    protected $userRepo;

    public function __construct(UserRepositoryInterface $userRepo)
    {
        $this->userRepo = $userRepo;
    }

    // User payload shared by login, register and profile:
    // includes role names and the flat list of permission names the dashboard needs.
    private function userWithAccess($user)
    {
        $user->load('roles.permissions');

        $roles = $user->roles->pluck('name')->values()->all();
        $permissions = $user->roles
            ->flatMap(fn ($role) => $role->permissions->pluck('name'))
            ->unique()
            ->values()
            ->all();

        $data = $user->toArray();
        unset($data['roles']);

        $data['roles'] = $roles;
        $data['permissions'] = $permissions;

        return $data;
    }

    public function register($data)
    {
        $companyName = $data['company_name'] ?? ($data['name'] . "'s Company");
        $company = Company::create([
            'name' => $companyName
        ]);
        unset($data['company_name']);

        $data['password'] = Hash::make($data['password']);
        $data['company_id'] = $company->id;

        $user = $this->userRepo->create($data);

        // Assign default role
        $role = Role::where('name', 'user')->first();

        if ($role) {
            $user->roles()->syncWithoutDetaching([$role->id]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return [
            'status' => true,
            'message' => 'Registration successful',
            'data' => [
                'user' => $this->userWithAccess($user),
                'company' => $company,
                'token' => $token
            ],
            'code' => 201
        ];
    }

    public function login($data)
    {
        $user = $this->userRepo->findByEmail($data['email']);

        if (!$user || !Hash::check($data['password'], $user->password)) {
            return [
                'status' => false,
                'message' => 'Invalid credentials',
                'code' => 401
            ];
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return [
            'status' => true,
            'message' => 'Login successful',
            'data' => [
                'user' => $this->userWithAccess($user),
                'token' => $token
            ],
            'code' => 200
        ];
    }

    public function profile($user)
    {
        if (!$user) {
            return [
                'status' => false,
                'message' => 'User not found',
                'code' => 404
            ];
        }

        return [
            'status' => true,
            'message' => 'Profile fetched successfully',
            'data' => $this->userWithAccess($user),
            'code' => 200
        ];
    }

    public function logout($user)
    {
        if (!$user) {
            return [
                'status' => false,
                'message' => 'User not found',
                'code' => 404
            ];
        }
    
        // Only end this device's session; other devices stay logged in
        $user->currentAccessToken()?->delete();
    
        return [
            'status' => true,
            'message' => 'Logged out successfully',
            'data' => null,
            'code' => 200
        ];
    }
}