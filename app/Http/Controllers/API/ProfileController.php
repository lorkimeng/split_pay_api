<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Group;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\Exception as MongoDriverException;
use Throwable;

class ProfileController extends Controller
{
    /**
     * Get user profile and account statistics
     */
    public function show(Request $request)
    {
        try {
            $user = $request->user();

            return response()->json([
                'status'  => true,
                'message' => 'ទាញយកព័ត៌មានគណនីបានជោគជ័យ',
                'data'    => $this->formatUserPayload($user),
            ], 200);
        } catch (Throwable $e) {
            Log::error('Error in ProfileController@show: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការទាញយកព័ត៌មានគណនី។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Update user profile (username, email, contact)
     */
    public function update(Request $request)
    {
        try {
            $user      = $request->user();
            $userIdStr = (string) $user->_id;
            $userObjId = new ObjectId($userIdStr);

            $validated = $request->validate([
                'username' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[a-zA-Z0-9._-]+$/'],
                'email'    => ['required', 'email', 'max:120'],
                'contact'    => ['nullable', 'string', 'max:30'],
            ], [
                'username.required' => 'សូមបញ្ចូលឈ្មោះគណនី (Username)។',
                'username.min'      => 'Username ត្រូវមានយ៉ាងតិច ៣ តួអក្សរ។',
                'username.regex'    => 'Username អាចប្រើបានតែអក្សរឡាតាំង លេខ និងសញ្ញា (._-) ប៉ុណ្ណោះ។',
                'email.required'    => 'សូមបញ្ចូលអាសយដ្ឋានអ៊ីមែល (Email)។',
                'email.email'       => 'ទម្រង់អាសយដ្ឋានអ៊ីមែលមិនត្រឹមត្រូវទេ។',
            ]);

            $cleanUsername = trim($validated['username']);
            $cleanEmail    = strtolower(trim($validated['email']));
            $cleanContact  = isset($validated['contact']) ? trim((string) $validated['contact']) : '';

            // 1. Check for duplicate username (case-insensitive)
            $duplicateUsername = User::where('_id', '!=', $userObjId)
                ->where('username', 'regexp', '/^' . preg_quote($cleanUsername, '/') . '$/i')
                ->first();

            if ($duplicateUsername) {
                throw ValidationException::withMessages([
                    'username' => ['ឈ្មោះគណនី (Username) នេះត្រូវបានប្រើប្រាស់រួចហើយ។ សូមជ្រើសរើសឈ្មោះផ្សេង!'],
                ]);
            }

            // 2. Check for duplicate email (case-insensitive)
            $duplicateEmail = User::where('_id', '!=', $userObjId)
                ->where('email', 'regexp', '/^' . preg_quote($cleanEmail, '/') . '$/i')
                ->first();

            if ($duplicateEmail) {
                throw ValidationException::withMessages([
                    'email' => ['អាសយដ្ឋានអ៊ីមែល (Email) នេះត្រូវបានប្រើប្រាស់រួចហើយ។ សូមប្រើអ៊ីមែលផ្សេង!'],
                ]);
            }

            // save changes
            $user->username = $cleanUsername;
            $user->email    = $cleanEmail;
            $user->contact  = $cleanContact;
            $user->save();

            return response()->json([
                'status'  => true,
                'message' => 'បានរក្សាទុកព័ត៌មានគណនីរួចរាល់!',
                'data'    => $this->formatUserPayload($user),
            ], 200);
        } catch (ValidationException $e) {
            $firstMsg = collect($e->errors())->flatten()->first() ?? 'ទិន្នន័យមិនត្រឹមត្រូវទេ។';

            return response()->json([
                'status'  => false,
                'message' => $firstMsg,
                'errors'  => $e->errors(),
            ], 422);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in ProfileController@update: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in ProfileController@update: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការរក្សាទុកព័ត៌មានគណនី។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Change password
     */
    public function updatePassword(Request $request)
    {
        try {
            $validated = $request->validate([
                'current_password' => ['required', 'string'],
                'new_password'     => ['required', 'string', 'min:6', 'confirmed'],
            ], [
                'current_password.required' => 'សូមបញ្ចូលពាក្យសម្ងាត់បច្ចុប្បន្នជាមុនសិន។',
                'new_password.required'     => 'សូមបញ្ចូលពាក្យសម្ងាត់ថ្មី។',
                'new_password.min'          => 'ពាក្យសម្ងាត់ថ្មីត្រូវមានយ៉ាងតិច ៦ តួអក្សរ។',
                'new_password.confirmed'    => 'ការបញ្ជាក់ពាក្យសម្ងាត់ថ្មីមិនត្រូវគ្នាទេ។',
            ]);

            $user = $request->user();

            // Check current password
            if (!Hash::check($validated['current_password'], $user->password)) {
                throw ValidationException::withMessages([
                    'current_password' => ['ពាក្យសម្ងាត់បច្ចុប្បន្នមិនត្រឹមត្រូវទេ!'],
                ]);
            }

            if (Hash::check($validated['new_password'], $user->password)) {
                throw ValidationException::withMessages([
                    'new_password' => ['ពាក្យសម្ងាត់ថ្មីមិនអាចដូចពាក្យសម្ងាត់ចាស់បានទេ!'],
                ]);
            }

            $user->password = Hash::make($validated['new_password']);
            $user->save();

            return response()->json([
                'status'  => true,
                'message' => 'បានផ្លាស់ប្តូរពាក្យសម្ងាត់ថ្មីដោយជោគជ័យ!',
            ], 200);
        } catch (ValidationException $e) {
            $firstMsg = collect($e->errors())->flatten()->first() ?? 'ទិន្នន័យពាក្យសម្ងាត់មិនត្រឹមត្រូវទេ។';

            return response()->json([
                'status'  => false,
                'message' => $firstMsg,
                'errors'  => $e->errors(),
            ], 422);
        } catch (Throwable $e) {
            Log::error('Error in ProfileController@updatePassword: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការផ្លាស់ប្តូរពាក្យសម្ងាត់។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Format user payload for response
     */
    protected function formatUserPayload(User $user): array
    {
        $userIdStr = (string) $user->_id;
        $userObjId = new ObjectId($userIdStr);

        $groupsCount = Group::where('is_active', true)
            ->where(function ($q) use ($userObjId, $userIdStr) {
                $q->whereIn('created_by', [$userObjId, $userIdStr])
                    ->orWhereIn('members.user_id', [$userObjId, $userIdStr]);
            })
            ->count();

        $expensesCount = Expense::where('is_active', true)
            ->where(function ($q) use ($userObjId, $userIdStr) {
                $q->whereIn('paid_by', [$userObjId, $userIdStr])
                    ->orWhereIn('splits.user_id', [$userObjId, $userIdStr]);
            })
            ->count();

        $joinedAt = $user->created_at
            ? Carbon::parse($user->created_at)->setTimezone('Asia/Phnom_Penh')->format('Y-m-d')
            : Carbon::now('Asia/Phnom_Penh')->format('Y-m-d');

        return [
            'id'               => $userIdStr,
            'full_name'        => $user->full_name ?? $user->name ?? '',
            'username'         => $user->username ?? '',
            'email'            => $user->email ?? '',
            'contact'          => $user->contact ?? '',
            'default_currency' => strtoupper($user->default_currency ?? 'KHR'),
            'avatar_url'       => $user->avatar_url ?? '',
            'joined_at'        => $joinedAt,
            'groups_count'     => $groupsCount,
            'expenses_count'   => $expensesCount,
        ];
    }
}
