<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /**
     * Send OTP to user's phone (WhatsApp/SMS Mock).
     */
    public function sendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $phone = $request->input('phone');
        
        // Generate 6-digit OTP
        $otp = rand(100000, 999999);
        
        // Cache OTP for 5 minutes
        Cache::put('otp_' . $phone, $otp, now()->addMinutes(5));

        // Mock WhatsApp/SMS send behavior. In production, connect to a WhatsApp/SMS Gateway.
        return response()->json([
            'message' => 'OTP sent successfully via WhatsApp/SMS.',
            'phone' => $phone,
            'otp_preview' => config('app.env') === 'local' ? $otp : null // only return OTP in local env
        ]);
    }

    /**
     * Verify OTP and issue Sanctum token.
     */
    public function verifyOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'phone' => 'required|string',
            'otp' => 'required|string',
            'name' => 'nullable|string', // required for first-time registration
            'role' => 'nullable|string|in:admin,leader,member',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $phone = $request->input('phone');
        $otp = $request->input('otp');
        $cachedOtp = Cache::get('otp_' . $phone);

        // Check if OTP matches
        if (!$cachedOtp || $cachedOtp != $otp) {
            return response()->json(['message' => 'Invalid or expired OTP.'], 401);
        }

        // Clear OTP from cache
        Cache::forget('otp_' . $phone);

        // Find or create user
        $user = User::where('phone', $phone)->first();

        if (!$user) {
            $role = $request->input('role', 'member');
            
            // Create user
            $user = User::create([
                'name' => $request->input('name', 'User_' . Str::random(5)),
                'phone' => $phone,
                'role' => $role,
            ]);

            // Initialize Wallet
            Wallet::create([
                'user_id' => $user->id,
                'balance' => 0.00,
                'pending_balance' => 0.00,
            ]);
        }

        // Generate Sanctum plain text token
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Authenticated successfully.',
            'token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'phone' => $user->phone,
                'role' => $user->role,
                'group_id' => $user->group_id,
            ]
        ]);
    }

    /**
     * User logout.
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logged out successfully.'
        ]);
    }
}
