<?php

namespace App\Services;

use App\Interfaces\UserRepositoryInterface;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Password;

class PasswordResetService
{
    protected $userRepo;

    public function __construct(UserRepositoryInterface $userRepo)
    {
        $this->userRepo = $userRepo;
    }

    public function sendLink(string $email): array
    {
        Password::sendResetLink(['email' => $email]);

        // Same answer whether or not the email exists, so nobody can
        // use this endpoint to find out who has an account.
        return [
            'status' => true,
            'message' => 'If that email is registered, a reset link has been sent.',
            'data' => null,
            'code' => 200,
        ];
    }

    public function reset(array $data): array
    {
        $status = Password::reset(
            [
                'email' => $data['email'],
                'password' => $data['password'],
                'password_confirmation' => $data['password_confirmation'],
                'token' => $data['token'],
            ],
            function ($user, $password) {
                $this->userRepo->updatePassword($user, $password);

                event(new PasswordReset($user));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            return [
                'status' => false,
                'message' => 'This reset link is invalid or has expired.',
                'data' => null,
                'code' => 422,
            ];
        }

        return [
            'status' => true,
            'message' => 'Password reset successful. You can log in now.',
            'data' => null,
            'code' => 200,
        ];
    }
}
