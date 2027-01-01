<?php

namespace App\Http\Controllers\API;

use App\Services\PasswordResetService;
use Illuminate\Http\Request;

class PasswordResetController extends BaseAPIController
{
    protected $passwordResetService;

    public function __construct(PasswordResetService $passwordResetService)
    {
        $this->passwordResetService = $passwordResetService;
    }

    public function sendLink(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        return $this->handleResponse(
            $this->passwordResetService->sendLink($validated['email'])
        );
    }

    public function reset(Request $request)
    {
        $validated = $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|min:6|confirmed',
        ]);

        $validated['password_confirmation'] = $request->input('password_confirmation');

        return $this->handleResponse(
            $this->passwordResetService->reset($validated)
        );
    }
}
