<?php

namespace App\Http\Controllers\API;

use App\Models\Company;
use Illuminate\Http\Request;
use App\Http\Controllers\API\BaseAPIController;

class CompanyController extends BaseAPIController
{
    public function index(Request $request)
    {
        if (!$request->user()->hasRole('super_admin')) {
            return $this->handleResponse([
                'status' => false,
                'message' => 'Unauthorized access',
                'code' => 403
            ]);
        }

        return $this->handleResponse([
            'status' => true,
            'message' => 'Companies fetched successfully',
            'data' => Company::orderBy('name')->get(['id', 'name']),
            'code' => 200
        ]);
    }
}
