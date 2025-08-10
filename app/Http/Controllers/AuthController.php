<?php

namespace App\Http\Controllers;

use App\Mail\ResetPasswordMail;
use App\Models\RefreshToken;
use App\Repositories\Interfaces\UserRepositoryInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    protected $userRepository;

    public function __construct(UserRepositoryInterface $userRepository)
    {
        $this->userRepository = $userRepository;
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|unique:users',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = $this->userRepository->create($validated);

        return $this->successResponse('User registered successfully', ['user' => $user], 201);
    }

    public function login(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|string|email',
            'password' => 'required|string',
        ]);

        $user = $this->userRepository->findByEmail($validated['email']);

        if (!$user || !Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'Invalid credentials']);
        }

        $token = JWTAuth::attempt($validated);
        if (!$token) {
            return $this->errorResponse('Unauthorized', 401);
        }

        // Generate refresh token dan simpan di DB
        $refreshToken = Str::random(100);
        $expiresAt = now()->addDays(7); // Misal expire 7 hari
        RefreshToken::create([
            'user_id' => $user->id,
            'token' => $refreshToken,
            'expires_at' => $expiresAt,
        ]);

        return $this->successResponse('Login successful', [
            'access_token' => $token,
            'refresh_token' => $refreshToken,
            'token_type' => 'bearer',
            'expires_in' => config('jwt.ttl') * 60,
        ]);
    }

    public function refresh(Request $request)
    {
        $request->validate(['refresh_token' => 'required|string']);

        $refreshToken = RefreshToken::where('token', $request->refresh_token)->first();

        if (!$refreshToken || $refreshToken->expires_at < now()) {
            return $this->errorResponse('Invalid or expired refresh token', 401);
        }

        $token = JWTAuth::fromUser($refreshToken->user);

        // Optional: Generate refresh token baru dan hapus yang lama
        $newRefreshToken = Str::random(100);
        $expiresAt = now()->addDays(7);
        $refreshToken->update(['token' => $newRefreshToken, 'expires_at' => $expiresAt]);

        return $this->successResponse('Token refreshed', [
            'access_token' => $token,
            'refresh_token' => $newRefreshToken,
            'token_type' => 'bearer',
            'expires_in' => config('jwt.ttl') * 60,
        ]);
    }

    public function logout(Request $request)
    {
        JWTAuth::invalidate(JWTAuth::getToken());

        // Optional: Hapus refresh token jika dikirim
        if ($request->refresh_token) {
            RefreshToken::where('token', $request->refresh_token)->delete();
        }

        return $this->successResponse('Logout successful');
    }

    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $user = $this->userRepository->findByEmail($request->email);

        if (!$user) {
            return $this->errorResponse('User not found', 404);
        }

        // Generate reset token (gunakan Laravel's Password Broker)
        $token = Password::createToken($user);

        // Kirim email
        Mail::to($user->email)->send(new ResetPasswordMail($token, $user->email));

        return $this->successResponse('Reset password link sent to email');
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'token' => 'required',
            'email' => 'required|email',
            'password' => 'required|min:8|confirmed',
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function ($user, $password) {
                $user->password = Hash::make($password);
                $user->save();
            }
        );

        return $status === Password::PASSWORD_RESET
            ? $this->successResponse('Password reset successful')
            : $this->errorResponse($status, 400);
    }

    // Helper untuk response JSON standar
    protected function successResponse(string $message, array $data = [], int $status = 200)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
        ], $status);
    }

    protected function errorResponse(string $message, int $status = 400, array $errors = [])
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], $status);
    }
}
