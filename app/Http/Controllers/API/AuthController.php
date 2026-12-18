<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    /**
     * Register as new user
     */
    public function register(Request $request)
    {
        $validator = Validator::make(
            $request->all(),
            [
                'username' => 'required|string|max:255|unique:mongodb.users,username',
                'email'    => 'required|string|email|max:255|unique:mongodb.users,email',
                'contact'  => 'required|string|min:6|max:20|unique:mongodb.users,contact',
                'password' => 'required|string|min:6|confirmed',
            ],
            [
                'username.required'  => 'សូមបញ្ចូលឈ្មោះអ្នកប្រើប្រាស់ (Username)។',
                'username.max'       => 'ឈ្មោះអ្នកប្រើប្រាស់មិនអាចលើសពី ២៥៥ តួអក្សរបានទេ។',
                'username.unique'    => 'ឈ្មោះអ្នកប្រើប្រាស់នេះត្រូវបានគេប្រើប្រាស់រួចហើយ។',
                'email.required'     => 'សូមបញ្ចូលអាសយដ្ឋានអ៊ីមែល។',
                'email.email'        => 'ទម្រង់អ៊ីមែលមិនត្រឹមត្រូវទេ។',
                'email.max'          => 'អ៊ីមែលមិនអាចលើសពី ២៥៥ តួអក្សរបានទេ។',
                'email.unique'       => 'អ៊ីមែលនេះត្រូវបានចុះឈ្មោះរួចហើយ។',
                'contact.required'   => 'សូមបញ្ចូលលេខទូរស័ព្ទទំនាក់ទំនង។',
                'contact.min'        => 'លេខទូរស័ព្ទត្រូវមានយ៉ាងតិច ៦ តួអក្សរ។',
                'contact.max'        => 'លេខទូរស័ព្ទមិនអាចលើសពី ២០ តួអក្សរបានទេ។',
                'contact.unique'     => 'លេខទូរស័ព្ទនេះត្រូវបានចុះឈ្មោះរួចហើយ។',
                'password.required'  => 'សូមបញ្ចូលពាក្យសម្ងាត់។',
                'password.min'       => 'ពាក្យសម្ងាត់ត្រូវមានយ៉ាងតិច ៦ តួអក្សរ។',
                'password.confirmed' => 'ការបញ្ជាក់ពាក្យសម្ងាត់មិនត្រូវគ្នាទេ។',
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'ទិន្នន័យដែលបានបញ្ចូលមិនត្រឹមត្រូវទេ',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::create([
            'username' => $request->username,
            'email' => $request->email,
            'avatar_url' => $request->avatar_url ?? null,
            'contact' => $request->contact ?? null,
            'password' => Hash::make($request->password)
        ]);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'status' => true,
            'message' => 'Register New Account Successfully',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'data' => $user,
        ], 201);
    }

    /**
     * Login to application
     */
    public function login(Request $request)
    {
        $validator = Validator::make(
            $request->all(),
            [
                'username' => 'required|string',
                'password' => 'required|string',
            ],
            [
                'username.required' => 'សូមបញ្ចូលឈ្មោះអ្នកប្រើប្រាស់ (Username)។',
                'username.string' => 'ឈ្មោះអ្នកប្រើប្រាស់ត្រូវតែជាអក្សរ។',
                'password.required' => 'សូមបញ្ចូលពាក្យសម្ងាត់។',
                'password.string' => 'ពាក្យសម្ងាត់ត្រូវតែជាអក្សរ។',
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'ទិន្នន័យដែលបានបញ្ចូលមិនត្រឹមត្រូវទេ',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::where('username', $request->username)->first();

        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json([
                'status' => false,
                'message' => 'ឈ្មោះគណនី ឬពាក្យសម្ងាត់មិនត្រឹមត្រូវទេ!',
            ], 401);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'status' => true,
            'message' => 'Login successfully',
            'access_token' => $token,
            'token_type' => 'Bearer',
            'data' => $user,
        ], 200);
    }

    /**
     * Get profile information
     */
    public function profile(Request $request)
    {
        return response()->json([
            'status' => true,
            'data' => $request->user(),
        ], 200);
    }

    /**
     * Logout
     */
    public function logout(Request $request)
    {
        // Delete current token from database
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'status' => true,
            'message' => 'Logged out successfully',
        ], 200);
    }
}
