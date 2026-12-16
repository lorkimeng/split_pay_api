<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Wallet;
use App\Models\Group;
use App\Models\User;
use App\Models\Settlement;
use Illuminate\Validation\Rule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use MongoDB\BSON\ObjectId;
use Throwable;
use Illuminate\Support\Facades\Log;

class ExpenseController extends Controller
{
    /**
     * Display a listing of expenses
     * Filter by scope: personal, group
     */
    public function index(Request $request)
    {
        try {
            $userId = (string) Auth::id();
            $userObjectIds = $this->buildIdVariants($userId);

            // Get Group IDs where User is a member (or creator)
            $userGroupIds = $this->getUserGroupIdVariants($userObjectIds);

            $query = Expense::where('is_active', true);

            $scope = strtolower(trim((string) $request->input('scope', '')));

            // 1. Filter by group_id (e.g., when opening Expenses tab in GroupDetailView)
            if ($request->filled('group_id')) {
                $requestedGroupId = trim((string) $request->input('group_id'));
                $groupVariants = $this->buildIdVariants($requestedGroupId);

                // Check if User is a member of this Group
                $isMember = !empty(array_intersect(
                    array_map('strval', $groupVariants),
                    array_map('strval', $userGroupIds)
                ));

                if (!$isMember) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'អ្នកមិនមានសិទ្ធិមើលទិន្នន័យចំណាយរបស់ក្រុមនេះទេ!',
                    ], 403);
                }

                $query->whereIn('group_id', $groupVariants);
            } elseif ($scope === 'group') {
                // Get expenses from Groups where User is a member
                if (empty($userGroupIds)) {
                    return response()->json([
                        'status' => 'success',
                        'data'   => [],
                    ]);
                }

                $query->whereIn('group_id', $userGroupIds);
            } elseif ($scope === 'personal') {
                // Get personal expenses (no group_id)
                $query->whereNull('group_id')
                    ->where(function ($q) use ($userObjectIds) {
                        $q->whereIn('paid_by', $userObjectIds)
                            ->orWhereIn('splits.user_id', $userObjectIds);
                    });
            } else {
                // All Scope: personal expenses + group expenses where User is a member
                $query->where(function ($q) use ($userObjectIds, $userGroupIds) {
                    $q->where(function ($personal) use ($userObjectIds) {
                        $personal->whereNull('group_id')
                            ->where(function ($p) use ($userObjectIds) {
                                $p->whereIn('paid_by', $userObjectIds)
                                    ->orWhereIn('splits.user_id', $userObjectIds);
                            });
                    });

                    if (!empty($userGroupIds)) {
                        $q->orWhereIn('group_id', $userGroupIds);
                    }
                });
            }

            // 4. Search by description
            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $query->where('description', 'like', "%{$search}%");
            }

            $expenses = $query->orderBy('paid_at', 'desc')
                ->orderBy('created_at', 'desc')
                ->get();

            $formatted = $this->attachExpenseMetadata($expenses);

            return response()->json([
                'status' => 'success',
                'data'   => $formatted,
            ]);
        } catch (Throwable $e) {
            Log::error('ExpenseController@index failed: ' . $e->getMessage(), [
                'user_id' => Auth::id(),
                'query'   => $request->all(),
                'trace'   => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'មានបញ្ហាក្នុងការទាញយកទិន្នន័យចំណាយ!',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Create a new expense and deduct wallet balance (if wallet_id is provided)
     */
    public function store(Request $request)
    {
        $deductedWalletId = null;
        $deductedAmount = 0.0;

        try {
            $validator = Validator::make($request->all(), [
                'group_id'          => ['nullable', 'string'],
                'wallet_id'         => ['nullable', 'string'],
                'paid_by'           => ['nullable', 'string'],
                'description'       => ['required', 'string', 'max:255'],
                'currency'          => ['nullable', 'string', 'max:10'],
                'rate'              => ['nullable', 'numeric', 'min:0'],
                'total_amount'      => ['required', 'numeric', 'gt:0'],
                'paid_at'           => ['nullable', 'date'],
                'is_settled'        => ['nullable', 'boolean'],
                'split_type'        => ['nullable', Rule::in(['EQUAL', 'CUSTOM'])],
                'splits'            => ['nullable', 'array'],
                'splits.*.user_id'  => ['required_with:splits', 'string'],
                'splits.*.amount'   => ['nullable', 'numeric', 'min:0'],
            ], [
                'description.required'  => 'សូមបញ្ចូលការពិពណ៌នាអំពីការចំណាយ!',
                'total_amount.required' => 'សូមបញ្ចូលចំនួនទឹកប្រាក់ចំណាយ!',
                'total_amount.gt'       => 'ចំនួនទឹកប្រាក់ចំណាយត្រូវតែធំជាង 0!',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status'  => 'error',
                    'message' => $validator->errors()->first(),
                    'errors'  => $validator->errors(),
                ], 422);
            }

            $validated = $validator->validated();
            $authUserId = (string) Auth::id();
            $totalAmount = round((float) $validated['total_amount'], 2);
            $currency = strtoupper(trim((string) ($validated['currency'] ?? 'KHR')));
            $rate = round((float) ($validated['rate'] ?? 0), 6);
            $groupId = trim((string) ($validated['group_id'] ?? ''));
            $walletId = trim((string) ($validated['wallet_id'] ?? ''));

            // Not allow wallet_id without group_id
            if ($walletId !== '' && $groupId === '') {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'កាបូបលុយរួម (Wallet) អាចប្រើបានតែសម្រាប់ការចំណាយក្នុងក្រុម (Group Expense) ប៉ុណ្ណោះ!',
                ], 422);
            }

            $group = null;
            $memberIds = [$authUserId];

            // 1. Check Group and member permissions
            if ($groupId !== '') {
                $group = Group::where('is_active', true)
                    ->whereIn('_id', $this->buildIdVariants($groupId))
                    ->first();

                if (!$group) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'រកមិនឃើញក្រុមនេះទេ!',
                    ], 404);
                }

                $memberIds = $this->extractGroupMemberIds($group);

                if (!in_array($authUserId, $memberIds, true)) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'អ្នកមិនមែនជាសមាជិកនៃក្រុមនេះទេ!',
                    ], 403);
                }
            }

            // Set payer (paid_by)
            $paidBy = trim((string) ($validated['paid_by'] ?? '')) ?: $authUserId;
            if ($group && !in_array($paidBy, $memberIds, true)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'អ្នកបង់ប្រាក់ (paid_by) មិនមែនជាសមាជិកនៃក្រុមនេះទេ!',
                ], 422);
            }

            // 2. Prepare expense splits
            $splitType = strtoupper((string) ($validated['split_type'] ?? 'EQUAL'));
            $rawSplits = $validated['splits'] ?? [];

            if ($group) {
                $preparedSplits = $this->prepareGroupSplits(
                    $splitType,
                    $rawSplits,
                    $memberIds,
                    $totalAmount
                );

                if (isset($preparedSplits['error'])) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => $preparedSplits['error'],
                    ], 422);
                }
                $splits = $preparedSplits['splits'];
            } else {
                // Personal Expense:  (EQUAL ឬ CUSTOM)
                $personalParticipantIds = collect($rawSplits)
                    ->pluck('user_id')
                    ->map(fn($id) => trim((string) $id))
                    ->filter(fn($id) => $id !== '')
                    ->push($paidBy)
                    ->push($authUserId)
                    ->unique()
                    ->values()
                    ->all();

                $preparedSplits = $this->prepareGroupSplits(
                    $splitType,
                    $rawSplits,
                    $personalParticipantIds,
                    $totalAmount
                );

                if (isset($preparedSplits['error'])) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => $preparedSplits['error'],
                    ], 422);
                }
                $splits = $preparedSplits['splits'];
            }

            // 3. Check and deduct from Group Wallet atomically (if using Wallet)
            $wallet = null;
            if ($walletId !== '') {
                $wallet = Wallet::whereIn('_id', $this->buildIdVariants($walletId))
                    ->whereIn('group_id', $this->buildIdVariants((string) $group->_id))
                    ->first();

                if (!$wallet) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'រកមិនឃើញកាបូបលុយរួម (Wallet) នៅក្នុងក្រុមនេះទេ!',
                    ], 404);
                }

                if (!$wallet->is_enabled) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'កាបូបលុយរួមនេះត្រូវបានបិទដំណើរការ មិនអាចប្រើប្រាស់ថវិកាបានទេ!',
                    ], 422);
                }

                // Atomic Check-and-Decrement: remaining_balance >= $totalAmount
                $updatedRows = Wallet::where('_id', $wallet->_id)
                    ->where('is_enabled', true)
                    ->where('remaining_balance', '>=', $totalAmount)
                    ->update([
                        '$inc' => [
                            'remaining_balance' => -$totalAmount,
                        ],
                    ]);

                if ($updatedRows === 0) {
                    $freshWallet = Wallet::find($wallet->_id);
                    $currentBalance = round((float) ($freshWallet->remaining_balance ?? 0), 2);

                    return response()->json([
                        'status'  => 'error',
                        'message' => "សមតុល្យក្នុងកាបូបលុយរួមមិនគ្រប់គ្រាន់ទេ (នៅសល់ {$currentBalance})!",
                    ], 422);
                }

                // Store for rollback if expense creation fails
                $deductedWalletId = $wallet->_id;
                $deductedAmount = $totalAmount;
            }

            // 4. Create Expense record
            $isSettled = $wallet
                ? true
                : (bool) ($validated['is_settled'] ?? false);

            $expense = Expense::create([
                'group_id'     => $group ? (string) $group->_id : null,
                'wallet_id'    => $wallet ? (string) $wallet->_id : null,
                'paid_by'      => $paidBy,
                'description'  => trim($validated['description']),
                'currency'     => $currency,
                'rate'         => $rate,
                'total_amount' => $totalAmount,
                'paid_at'      => $validated['paid_at'] ?? now(),
                'is_settled'   => $isSettled,
                'split_type'   => $splitType,
                'splits'       => $splits,
                'is_active'    => true,
            ]);

            $formatted = $this->attachExpenseMetadata(collect([$expense]));

            return response()->json([
                'status'  => 'success',
                'message' => $wallet
                    ? 'បានបង្កើតកំណត់ត្រាចំណាយ និងកាត់សមតុល្យពីកាបូបលុយរួមដោយជោគជ័យ!'
                    : 'បានបង្កើតកំណត់ត្រាចំណាយដោយជោគជ័យ!',
                'data'    => $formatted[0] ?? $expense,
            ], 201);
        } catch (Throwable $e) {
            // Rollback remaining balance to Wallet if deducted but expense creation failed
            if ($deductedWalletId !== null && $deductedAmount > 0) {
                try {
                    Wallet::where('_id', $deductedWalletId)->update([
                        '$inc' => [
                            'remaining_balance' => $deductedAmount,
                        ],
                    ]);
                } catch (Throwable $rollbackEx) {
                    Log::critical('Failed to rollback wallet deduction on ExpenseController@store', [
                        'wallet_id' => (string) $deductedWalletId,
                        'amount'    => $deductedAmount,
                        'error'     => $rollbackEx->getMessage(),
                    ]);
                }
            }

            Log::error('ExpenseController@store failed: ' . $e->getMessage(), [
                'user_id' => Auth::id(),
                'payload' => $request->all(),
                'trace'   => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'មានបញ្ហាក្នុងការបង្កើតកំណត់ត្រាចំណាយ!',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Update an existing expense and adjust wallet balance accordingly
     */
    public function update(Request $request, string $id)
    {
        // Track wallet adjustments for rollback in case expense save fails
        $walletAdjustments = [];

        try {
            $expense = Expense::where('is_active', true)
                ->whereIn('_id', $this->buildIdVariants($id))
                ->first();

            if (!$expense) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'រកមិនឃើញកំណត់ត្រាចំណាយនេះទេ!',
                ], 404);
            }

            if ((bool) $expense->is_settled) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'ប្រតិបត្តិការដែលបានទូទាត់សងរួចហើយ (Settled) មិនអាចកែប្រែ ឬលុបបានទេ!',
                ], 422);
            }

            $authUserId = (string) Auth::id();
            $oldGroupId = trim((string) ($expense->group_id ?? ''));
            $oldWalletId = trim((string) ($expense->wallet_id ?? ''));
            $oldAmount = round((float) ($expense->total_amount ?? 0), 2);

            // 1. Check modification permissions (original payer or Group Creator/Admin)
            if (!$this->canModifyExpense($expense, $authUserId)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'អ្នកមិនមានសិទ្ធិកែប្រែកំណត់ត្រាចំណាយនេះទេ!',
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'group_id'          => ['sometimes', 'nullable', 'string'],
                'wallet_id'         => ['sometimes', 'nullable', 'string'],
                'paid_by'           => ['sometimes', 'nullable', 'string'],
                'description'       => ['sometimes', 'required', 'string', 'max:255'],
                'currency'          => ['sometimes', 'nullable', 'string', 'max:10'],
                'rate'              => ['sometimes', 'nullable', 'numeric', 'min:0'],
                'total_amount'      => ['sometimes', 'required', 'numeric', 'gt:0'],
                'paid_at'           => ['sometimes', 'nullable', 'date'],
                'is_settled'        => ['sometimes', 'nullable', 'boolean'],
                'split_type'        => ['sometimes', 'nullable', Rule::in(['EQUAL', 'CUSTOM'])],
                'splits'            => ['sometimes', 'nullable', 'array'],
                'splits.*.user_id'  => ['required_with:splits', 'string'],
                'splits.*.amount'   => ['nullable', 'numeric', 'min:0'],
            ], [
                'description.required'  => 'សូមបញ្ចូលការពិពណ៌នាអំពីការចំណាយ!',
                'total_amount.required' => 'សូមបញ្ចូលចំនួនទឹកប្រាក់ចំណាយ!',
                'total_amount.gt'       => 'ចំនួនទឹកប្រាក់ចំណាយត្រូវតែធំជាង 0!',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status'  => 'error',
                    'message' => $validator->errors()->first(),
                    'errors'  => $validator->errors(),
                ], 422);
            }

            $validated = $validator->validated();

            if (array_key_exists('group_id', $validated)) {
                $incomingGroupId = trim((string) ($validated['group_id'] ?? ''));
                if ($incomingGroupId !== $oldGroupId) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'មិនអាចផ្លាស់ប្តូរក្រុម (Group) នៃកំណត់ត្រាចំណាយដែលមានស្រាប់បានទេ!',
                    ], 422);
                }
            }

            $newAmount = array_key_exists('total_amount', $validated)
                ? round((float) $validated['total_amount'], 2)
                : $oldAmount;

            $newWalletId = array_key_exists('wallet_id', $validated)
                ? trim((string) ($validated['wallet_id'] ?? ''))
                : $oldWalletId;

            if ($newWalletId !== '' && $oldGroupId === '') {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'កាបូបលុយរួម (Wallet) អាចប្រើបានតែសម្រាប់ការចំណាយក្នុងក្រុមប៉ុណ្ណោះ!',
                ], 422);
            }

            // 2. Check Group & Member IDs
            $group = null;
            $memberIds = [$authUserId];
            $totalAmount = $newAmount;

            if ($oldGroupId !== '') {
                $group = Group::where('is_active', true)
                    ->whereIn('_id', $this->buildIdVariants($oldGroupId))
                    ->first();

                if (!$group) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'រកមិនឃើញក្រុមនៃចំណាយនេះទេ!',
                    ], 404);
                }

                $memberIds = $this->extractGroupMemberIds($group);
            }

            $paidBy = array_key_exists('paid_by', $validated)
                ? (trim((string) ($validated['paid_by'] ?? '')) ?: (string) $expense->paid_by)
                : (string) $expense->paid_by;

            if ($group && !in_array($paidBy, $memberIds, true)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'អ្នកបង់ប្រាក់ (paid_by) មិនមែនជាសមាជិកនៃក្រុមនេះទេ!',
                ], 422);
            }

            // 3. Recalculate Splits (if split_type, splits or total_amount changed)
            $splitType = strtoupper((string) ($validated['split_type'] ?? 'EQUAL'));
            $rawSplits = $validated['splits'] ?? [];

            if ($group) {
                $preparedSplits = $this->prepareGroupSplits(
                    $splitType,
                    $rawSplits,
                    $memberIds,
                    $totalAmount
                );

                if (isset($preparedSplits['error'])) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => $preparedSplits['error'],
                    ], 422);
                }
                $splits = $preparedSplits['splits'];
            } else {
                // Personal Expense: (EQUAL ឬ CUSTOM)
                $personalParticipantIds = collect($rawSplits)
                    ->pluck('user_id')
                    ->map(fn($id) => trim((string) $id))
                    ->filter(fn($id) => $id !== '')
                    ->push($paidBy)
                    ->push($authUserId)
                    ->unique()
                    ->values()
                    ->all();

                $preparedSplits = $this->prepareGroupSplits(
                    $splitType,
                    $rawSplits,
                    $personalParticipantIds,
                    $totalAmount
                );

                if (isset($preparedSplits['error'])) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => $preparedSplits['error'],
                    ], 422);
                }
                $splits = $preparedSplits['splits'];
            }

            // 4. Recalculate and update wallet balance atomically
            $activeWallet = null;

            if ($oldWalletId !== '' && $newWalletId === $oldWalletId) {
                // Case 1: Same wallet, only amount changed
                $diff = round($newAmount - $oldAmount, 2);

                if ($diff !== 0.0) {
                    $activeWallet = Wallet::whereIn('_id', $this->buildIdVariants($oldWalletId))->first();
                    if (!$activeWallet) {
                        return response()->json([
                            'status'  => 'error',
                            'message' => 'រកមិនឃើញកាបូបលុយរួមដែលភ្ជាប់ជាមួយចំណាយនេះទេ!',
                        ], 404);
                    }

                    if ($diff > 0) {
                        if (!$activeWallet->is_enabled) {
                            return response()->json([
                                'status'  => 'error',
                                'message' => 'កាបូបលុយរួមត្រូវបានបិទ មិនអាចបង្កើនចំនួនទឹកប្រាក់ចំណាយលើកាបូបនេះបានទេ!',
                            ], 422);
                        }

                        $updated = Wallet::where('_id', $activeWallet->_id)
                            ->where('is_enabled', true)
                            ->where('remaining_balance', '>=', $diff)
                            ->update([
                                '$inc' => ['remaining_balance' => -$diff],
                            ]);

                        if ($updated === 0) {
                            $fresh = Wallet::find($activeWallet->_id);
                            $bal = round((float) ($fresh->remaining_balance ?? 0), 2);
                            return response()->json([
                                'status'  => 'error',
                                'message' => "សមតុល្យក្នុងកាបូបលុយរួមមិនគ្រប់គ្រាន់សម្រាប់បន្ថែមចំណាយទេ (នៅសល់ {$bal})!",
                            ], 422);
                        }

                        $walletAdjustments[] = ['wallet_id' => $activeWallet->_id, 'delta' => -$diff];
                    } else {
                        $refund = abs($diff);
                        Wallet::where('_id', $activeWallet->_id)->update([
                            '$inc' => ['remaining_balance' => $refund],
                        ]);

                        $walletAdjustments[] = ['wallet_id' => $activeWallet->_id, 'delta' => $refund];
                    }
                }
            } else {
                // Case 2 or 4: New wallet is used (from none -> has wallet or change from one wallet to another)
                if ($newWalletId !== '') {
                    $activeWallet = Wallet::whereIn('_id', $this->buildIdVariants($newWalletId))
                        ->whereIn('group_id', $this->buildIdVariants($oldGroupId))
                        ->first();

                    if (!$activeWallet) {
                        return response()->json([
                            'status'  => 'error',
                            'message' => 'រកមិនឃើញកាបូបលុយរួមថ្មីនៅក្នុងក្រុមនេះទេ!',
                        ], 404);
                    }

                    if (!$activeWallet->is_enabled) {
                        return response()->json([
                            'status'  => 'error',
                            'message' => 'កាបូបលុយរួមនេះត្រូវបានបិទដំណើរការ មិនអាចប្រើប្រាស់ថវិកាបានទេ!',
                        ], 422);
                    }

                    $updated = Wallet::where('_id', $activeWallet->_id)
                        ->where('is_enabled', true)
                        ->where('remaining_balance', '>=', $newAmount)
                        ->update([
                            '$inc' => ['remaining_balance' => -$newAmount],
                        ]);

                    if ($updated === 0) {
                        $fresh = Wallet::find($activeWallet->_id);
                        $bal = round((float) ($fresh->remaining_balance ?? 0), 2);
                        return response()->json([
                            'status'  => 'error',
                            'message' => "សមតុល្យក្នុងកាបូបលុយរួមមិនគ្រប់គ្រាន់ទេ (នៅសល់ {$bal})!",
                        ], 422);
                    }

                    $walletAdjustments[] = ['wallet_id' => $activeWallet->_id, 'delta' => -$newAmount];
                }

                // Case 3 or 4: Refund old amount back to old wallet
                if ($oldWalletId !== '' && $oldAmount > 0) {
                    $oldWallet = Wallet::whereIn('_id', $this->buildIdVariants($oldWalletId))->first();
                    if ($oldWallet) {
                        Wallet::where('_id', $oldWallet->_id)->update([
                            '$inc' => ['remaining_balance' => $oldAmount],
                        ]);

                        $walletAdjustments[] = ['wallet_id' => $oldWallet->_id, 'delta' => $oldAmount];
                    }
                }
            }

            // 5. Save expense changes
            $isSettled = $newWalletId !== ''
                ? true
                : (array_key_exists('is_settled', $validated)
                    ? (bool) $validated['is_settled']
                    : ($oldWalletId !== '' ? false : (bool) $expense->is_settled));

            $expense->fill([
                'wallet_id'    => $newWalletId !== '' ? $newWalletId : null,
                'paid_by'      => $paidBy,
                'description'  => array_key_exists('description', $validated)
                    ? trim($validated['description'])
                    : $expense->description,
                'currency'     => array_key_exists('currency', $validated)
                    ? strtoupper(trim((string) ($validated['currency'] ?? 'KHR')))
                    : $expense->currency,
                'rate'         => array_key_exists('rate', $validated)
                    ? round((float) $validated['rate'], 6)
                    : $expense->rate,
                'total_amount' => $newAmount,
                'paid_at'      => array_key_exists('paid_at', $validated)
                    ? ($validated['paid_at'] ?? $expense->paid_at)
                    : $expense->paid_at,
                'is_settled'   => $isSettled,
                'split_type'   => $splitType,
                'splits'       => $splits,
            ]);

            $expense->save();

            $formatted = $this->attachExpenseMetadata(collect([$expense->fresh()]));

            return response()->json([
                'status'  => 'success',
                'message' => 'បានកែប្រែកំណត់ត្រាចំណាយ និងធ្វើបច្ចុប្បន្នភាពសមតុល្យដោយជោគជ័យ!',
                'data'    => $formatted[0] ?? $expense,
            ]);
        } catch (Throwable $e) {
            // Rollback all wallet balance adjustments if Expense->save() fails
            $this->rollbackWalletAdjustments($walletAdjustments);

            Log::error('ExpenseController@update failed: ' . $e->getMessage(), [
                'expense_id' => $id,
                'user_id'    => Auth::id(),
                'payload'    => $request->all(),
                'trace'      => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'មានបញ្ហាក្នុងការកែប្រែកំណត់ត្រាចំណាយ!',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Delete expense and refund wallet balance
     */
    public function destroy(string $id)
    {
        $softDeletedExpenseId = null;

        try {
            $expense = Expense::where('is_active', true)
                ->whereIn('_id', $this->buildIdVariants($id))
                ->first();

            if (!$expense) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'រកមិនឃើញកំណត់ត្រាចំណាយនេះ ឬត្រូវបានលុបរួចហើយ!',
                ], 404);
            }

            if ((bool) $expense->is_settled) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'ប្រតិបត្តិការដែលបានទូទាត់សងរួចហើយ (Settled) មិនអាចកែប្រែ ឬលុបបានទេ!',
                ], 422);
            }

            $authUserId = (string) Auth::id();

            // 1. Check delete permission
            if (!$this->canModifyExpense($expense, $authUserId)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'អ្នកមិនមានសិទ្ធិលុបកំណត់ត្រាចំណាយនេះទេ!',
                ], 403);
            }

            $walletId = trim((string) ($expense->wallet_id ?? ''));
            $refundAmount = round((float) ($expense->total_amount ?? 0), 2);

            // 2. Atomic Soft Delete first to prevent double refund
            $affected = Expense::where('_id', $expense->_id)
                ->where('is_active', true)
                ->update([
                    'is_active' => false,
                ]);

            if ($affected === 0) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'កំណត់ត្រាចំណាយនេះត្រូវបានលុបរួចហើយ!',
                ], 409);
            }

            $softDeletedExpenseId = $expense->_id;

            // 3. Refund amount back to GroupWallet (if expense was deducted from Wallet)
            $refundedToWallet = false;
            if ($walletId !== '' && $refundAmount > 0) {
                $wallet = Wallet::whereIn('_id', $this->buildIdVariants($walletId))->first();

                if ($wallet) {
                    Wallet::where('_id', $wallet->_id)->update([
                        '$inc' => [
                            'remaining_balance' => $refundAmount,
                        ],
                    ]);
                    $refundedToWallet = true;
                }
            }

            return response()->json([
                'status'  => 'success',
                'message' => $refundedToWallet
                    ? 'បានលុបកំណត់ត្រាចំណាយ និងសងទឹកប្រាក់ត្រឡប់ចូលកាបូបលុយរួមវិញដោយជោគជ័យ!'
                    : 'បានលុបកំណត់ត្រាចំណាយដោយជោគជ័យ!',
            ]);
        } catch (Throwable $e) {
            // Rollback is_active status to true if wallet refund fails
            if ($softDeletedExpenseId !== null) {
                try {
                    Expense::where('_id', $softDeletedExpenseId)->update([
                        'is_active' => true,
                    ]);
                } catch (Throwable $rollbackEx) {
                    Log::critical('Failed to rollback soft-deleted expense on ExpenseController@destroy', [
                        'expense_id' => (string) $softDeletedExpenseId,
                        'error'      => $rollbackEx->getMessage(),
                    ]);
                }
            }

            Log::error('ExpenseController@destroy failed: ' . $e->getMessage(), [
                'expense_id' => $id,
                'user_id'    => Auth::id(),
                'trace'      => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'មានបញ្ហាក្នុងការលុបកំណត់ត្រាចំណាយ!',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Toggle settle status for expenses that don't use GroupWallet
     */
    public function settleExpense(Request $request, string $id)
    {
        $markedExpenseId = null;

        try {
            $expense = Expense::where('is_active', true)
                ->whereIn('_id', $this->buildIdVariants($id))
                ->first();

            if (!$expense) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'រកមិនឃើញកំណត់ត្រាចំណាយនេះទេ!',
                ], 404);
            }

            if (!empty($expense->wallet_id)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'ចំណាយដែលកាត់ចេញពីកាបូបលុយរួម ត្រូវបានទូទាត់រួចរាល់ហើយ!',
                ], 422);
            }

            if ((bool) $expense->is_settled) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'ប្រតិបត្តិការចំណាយនេះត្រូវបានទូទាត់សងរួចហើយ!',
                ], 422);
            }

            $authUserId = (string) Auth::id();
            if (!$this->canSettleExpense($expense, $authUserId)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'អ្នកមិនមានសិទ្ធិទូទាត់ប្រតិបត្តិការចំណាយនេះទេ!',
                ], 403);
            }

            // 1. Update expense to settled
            $affected = Expense::where('_id', $expense->_id)
                ->where('is_active', true)
                ->where('is_settled', false)
                ->update([
                    'is_settled' => true,
                ]);

            if ($affected === 0) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'ប្រតិបត្តិការចំណាយនេះត្រូវបានទូទាត់រួចហើយ!',
                ], 409);
            }

            $markedExpenseId = $expense->_id;

            // 2. Prepare settlement data
            $groupId = trim((string) ($expense->group_id ?? ''));
            $isGroupExpense = $groupId !== '';
            $expensePaidBy = (string) ($expense->paid_by ?? $authUserId);
            $totalAmount = round((float) ($expense->total_amount ?? 0), 2);
            $splits = (array) ($expense->splits ?? []);

            // គណនាចំណែករបស់អ្នកជំពាក់ផ្សេងទៀត (មិនរាប់បញ្ចូលអ្នកចេញប្រាក់ដើម)
            $debtorSplits = [];
            $totalOwedAmount = 0.0;

            foreach ($splits as $split) {
                $uid = (string) ($split['user_id'] ?? '');
                $amt = round((float) ($split['amount'] ?? 0), 2);
                if ($uid !== '' && $uid !== $expensePaidBy && $amt > 0) {
                    $debtorSplits[] = ['user_id' => $uid, 'amount' => $amt];
                    $totalOwedAmount = round($totalOwedAmount + $amt, 2);
                }
            }

            $createdSettlements = [];

            if (!empty($debtorSplits)) {
                // Create settlement records for each debtor to pay to the original payer
                foreach ($debtorSplits as $debtor) {
                    $createdSettlements[] = Settlement::create([
                        'group_id'        => $isGroupExpense ? $groupId : null,
                        'wallet_id'       => null,
                        'expense_id'      => (string) $expense->_id,
                        'expense_ids'     => [(string) $expense->_id],
                        'payer_id'        => $debtor['user_id'], // អ្នកជំពាក់ជាអ្នកសងប្រាក់
                        'receiver_id'     => $expensePaidBy,     // អ្នកចេញប្រាក់មុនជាអ្នកទទួល
                        'settled_at'      => now(),
                        'settlement_type' => $isGroupExpense ? 'GROUP_SETTLEMENT' : 'DEBT_PAYMENT',
                        'amount'          => $debtor['amount'],
                        'currency'        => $expense->currency ?? 'KHR',
                        'status'          => 'COMPLETED',
                        'is_active'       => true,
                    ]);
                }
            } else {
                // Case: solo expense (1 person only)
                $createdSettlements[] = Settlement::create([
                    'group_id'        => $isGroupExpense ? $groupId : null,
                    'wallet_id'       => null,
                    'expense_id'      => (string) $expense->_id,
                    'expense_ids'     => [(string) $expense->_id],
                    'payer_id'        => $expensePaidBy,
                    'receiver_id'     => $expensePaidBy,
                    'settled_at'      => now(),
                    'settlement_type' => $isGroupExpense ? 'GROUP_SETTLEMENT' : 'DEBT_PAYMENT',
                    'amount'          => $totalAmount,
                    'currency'        => $expense->currency ?? 'KHR',
                    'status'          => 'COMPLETED',
                    'is_active'       => true,
                ]);
            }

            $freshExpense = Expense::find($expense->_id);
            $formatted = $this->attachExpenseMetadata(collect([$freshExpense]));

            return response()->json([
                'status'  => 'success',
                'message' => 'បានទូទាត់សង និងរក្សាទុកប្រតិបត្តិការ Settlement ដោយជោគជ័យ!',
                'data'    => [
                    'expense'     => $formatted[0] ?? $freshExpense,
                    'settlements' => $createdSettlements,
                ],
            ]);
        } catch (Throwable $e) {
            // Rollback is_settled back to false if settlement creation fails
            if ($markedExpenseId !== null) {
                try {
                    Expense::where('_id', $markedExpenseId)->update([
                        'is_settled' => false,
                    ]);
                } catch (Throwable $rollbackEx) {
                    Log::critical('Failed to rollback expense is_settled on settleExpense', [
                        'expense_id' => (string) $markedExpenseId,
                        'error'      => $rollbackEx->getMessage(),
                    ]);
                }
            }

            Log::error('ExpenseController@settleExpense failed: ' . $e->getMessage(), [
                'expense_id' => $id,
                'user_id'    => Auth::id(),
                'trace'      => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'មានបញ្ហាក្នុងការទូទាត់សងប្រតិបត្តិការចំណាយ!',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /* -----------------------------------------------------------------
     |  Private Helpers សម្រាប់ Group Members & Split Calculation
     | ----------------------------------------------------------------- */

    private function extractGroupMemberIds(Group $group): array
    {
        $ids = [];

        if (!empty($group->created_by)) {
            $ids[(string) $group->created_by] = true;
        }

        foreach ((array) ($group->members ?? []) as $member) {
            $raw = $member['user_id'] ?? $member['id'] ?? $member['_id'] ?? '';
            if (is_array($raw) && isset($raw['$oid'])) {
                $raw = $raw['$oid'];
            }
            $str = trim((string) $raw);
            if ($str !== '') {
                $ids[$str] = true;
            }
        }

        return array_keys($ids);
    }

    private function prepareGroupSplits(
        string $splitType,
        array $rawSplits,
        array $validMemberIds,
        float $totalAmount
    ): array {
        // If no splits provided, use all group members for EQUAL split
        if (empty($rawSplits)) {
            if ($splitType === 'CUSTOM') {
                return ['error' => 'សូមបញ្ជាក់ចំនួនទឹកប្រាក់សម្រាប់សមាជិកម្នាក់ៗ (CUSTOM split)!'];
            }

            $participants = $validMemberIds;
        } else {
            $participants = [];
            foreach ($rawSplits as $item) {
                $uid = trim((string) ($item['user_id'] ?? ''));
                if ($uid === '' || !in_array($uid, $validMemberIds, true)) {
                    return ['error' => 'មានសមាជិកក្នុងការបែងចែកចំណាយដែលមិនស្ថិតក្នុងក្រុមនេះ!'];
                }
                $participants[] = $uid;
            }
            $participants = array_values(array_unique($participants));
        }

        if ($splitType === 'EQUAL') {
            $count = count($participants);
            if ($count === 0) {
                return ['error' => 'ត្រូវមានយ៉ាងហោចណាស់សមាជិក ១ នាក់ក្នុងការបែងចែកចំណាយ!'];
            }

            $baseShare = floor(($totalAmount / $count) * 100) / 100;
            $remainder = round($totalAmount - ($baseShare * $count), 2);

            $splits = [];
            foreach ($participants as $index => $uid) {
                $amount = $baseShare;
                if ($index === $count - 1) {
                    $amount = round($amount + $remainder, 2);
                }
                $splits[] = [
                    'user_id' => $uid,
                    'amount'  => $amount,
                ];
            }

            return ['splits' => $splits];
        }

        // CUSTOM Split: Validate that splits sum equals totalAmount (allow 0.01 tolerance for rounding)
        $splits = [];
        $sum = 0.0;

        foreach ($rawSplits as $item) {
            $uid = trim((string) ($item['user_id'] ?? ''));
            $amt = round((float) ($item['amount'] ?? 0), 2);
            $sum = round($sum + $amt, 2);

            $splits[] = [
                'user_id' => $uid,
                'amount'  => $amt,
            ];
        }

        if (abs($sum - $totalAmount) > 0.01) {
            return [
                'error' => "ផលបូកនៃការបែងចែក ({$sum}) មិនស្មើនឹងចំនួនទឹកប្រាក់សរុប ({$totalAmount}) ទេ!",
            ];
        }

        return ['splits' => $splits];
    }

    private function canModifyExpense(Expense $expense, string $userId): bool
    {
        if ((string) ($expense->paid_by ?? '') === $userId) {
            return true;
        }

        foreach ((array) ($expense->splits ?? []) as $split) {
            $rawSplitUid = $split['user_id'] ?? '';
            if (is_array($rawSplitUid) && isset($rawSplitUid['$oid'])) {
                $rawSplitUid = $rawSplitUid['$oid'];
            }
            if ((string) $rawSplitUid === $userId) {
                return true;
            }
        }

        $groupId = trim((string) ($expense->group_id ?? ''));
        if ($groupId === '') {
            return false;
        }

        $group = Group::whereIn('_id', $this->buildIdVariants($groupId))->first();
        if (!$group) {
            return false;
        }

        if ((string) ($group->created_by ?? '') === $userId) {
            return true;
        }

        foreach ((array) ($group->members ?? []) as $member) {
            $rawUid = $member['user_id'] ?? $member['id'] ?? '';
            if (is_array($rawUid) && isset($rawUid['$oid'])) {
                $rawUid = $rawUid['$oid'];
            }
            if ((string) $rawUid === $userId && strtoupper((string) ($member['role'] ?? '')) === 'ADMIN') {
                return true;
            }
        }

        $walletId = trim((string) ($expense->wallet_id ?? ''));
        if ($walletId !== '') {
            $wallet = Wallet::whereIn('_id', $this->buildIdVariants($walletId))->first();
            if ($wallet && (string) ($wallet->holder_id ?? '') === $userId) {
                return true;
            }
        }

        return false;
    }

    private function rollbackWalletAdjustments(array $adjustments): void
    {
        foreach (array_reverse($adjustments) as $adj) {
            try {
                Wallet::where('_id', $adj['wallet_id'])->update([
                    '$inc' => [
                        'remaining_balance' => -$adj['delta'],
                    ],
                ]);
            } catch (Throwable $rollbackEx) {
                Log::critical('Failed to rollback wallet adjustment on ExpenseController@update', [
                    'adjustment' => $adj,
                    'error'      => $rollbackEx->getMessage(),
                ]);
            }
        }
    }

    private function canSettleExpense(Expense $expense, string $userId): bool
    {
        if ($this->canModifyExpense($expense, $userId)) {
            return true;
        }

        foreach ((array) ($expense->splits ?? []) as $split) {
            if ((string) ($split['user_id'] ?? '') === $userId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Attach user metadata (username and email) to paid_by and splits in one query (prevents N+1)
     */
    private function attachExpenseMetadata($expenses): array
    {
        if ($expenses->isEmpty()) {
            return [];
        }

        $authUserId = (string) Auth::id();
        $userIds = [];
        $groupIds = [];
        $walletIds = [];

        foreach ($expenses as $exp) {
            if (!empty($exp->paid_by)) {
                $userIds[(string) $exp->paid_by] = true;
            }
            if (!empty($exp->group_id)) {
                $groupIds[(string) $exp->group_id] = true;
            }
            if (!empty($exp->wallet_id)) {
                $walletIds[(string) $exp->wallet_id] = true;
            }
            foreach ((array) ($exp->splits ?? []) as $split) {
                $uid = (string) ($split['user_id'] ?? '');
                if ($uid !== '') {
                    $userIds[$uid] = true;
                }
            }
        }

        // Batch load Users
        $userQueryIds = [];
        foreach (array_keys($userIds) as $uid) {
            $userQueryIds = array_merge($userQueryIds, $this->buildIdVariants($uid));
        }
        $usersMap = empty($userQueryIds)
            ? collect()
            : User::whereIn('_id', $userQueryIds)
            ->get(['_id', 'username', 'email', 'avatar'])
            ->keyBy(fn($u) => (string) $u->_id);

        // Batch load Groups
        $groupQueryIds = [];
        foreach (array_keys($groupIds) as $gid) {
            $groupQueryIds = array_merge($groupQueryIds, $this->buildIdVariants($gid));
        }
        $groupsMap = empty($groupQueryIds)
            ? collect()
            : Group::whereIn('_id', $groupQueryIds)
            ->get(['_id', 'name', 'created_by', 'members'])
            ->keyBy(fn($g) => (string) $g->_id);

        // Batch load Wallets
        $walletQueryIds = [];
        foreach (array_keys($walletIds) as $wid) {
            $walletQueryIds = array_merge($walletQueryIds, $this->buildIdVariants($wid));
        }
        $walletsMap = empty($walletQueryIds)
            ? collect()
            : Wallet::whereIn('_id', $walletQueryIds)
            ->get(['_id', 'holder_id', 'is_enabled', 'remaining_balance'])
            ->keyBy(fn($w) => (string) $w->_id);

        return $expenses->map(function ($exp) use ($authUserId, $usersMap, $groupsMap, $walletsMap) {
            $paidById = (string) ($exp->paid_by ?? '');
            $groupId = (string) ($exp->group_id ?? '');
            $walletId = (string) ($exp->wallet_id ?? '');
            $totalAmount = round((float) ($exp->total_amount ?? 0), 2);
            $isSettled = (bool) $exp->is_settled;
            $isWalletPaid = $walletId !== '';

            $payer = $usersMap->get($paidById);
            $group = $groupsMap->get($groupId);
            $wallet = $walletsMap->get($walletId);

            $mySplitAmount = 0.0;
            $othersSplitAmount = 0.0;

            $formattedSplits = array_map(function ($split) use ($authUserId, $usersMap, &$mySplitAmount, &$othersSplitAmount) {
                $uid = (string) ($split['user_id'] ?? '');
                $amt = round((float) ($split['amount'] ?? 0), 2);
                $u = $usersMap->get($uid);

                if ($uid === $authUserId) {
                    $mySplitAmount = round($mySplitAmount + $amt, 2);
                } else {
                    $othersSplitAmount = round($othersSplitAmount + $amt, 2);
                }

                return [
                    'user_id' => $uid,
                    'amount'  => $amt,
                    'user'    => $u ? [
                        'id'       => (string) $u->_id,
                        'username' => $u->username,
                        'email'    => $u->email,
                        'avatar'   => $u->avatar ?? null,
                    ] : null,
                ];
            }, (array) ($exp->splits ?? []));

            $relationType = 'PERSONAL';
            $relationAmount = $totalAmount;

            if ($isWalletPaid) {
                $relationType = 'WALLET_PAID';
                $relationAmount = $totalAmount;
            } elseif ($paidById === $authUserId && $othersSplitAmount > 0) {
                $relationType = 'OWED_TO_YOU';
                $relationAmount = $othersSplitAmount;
            } elseif ($paidById !== $authUserId && $mySplitAmount > 0) {
                $relationType = 'YOU_OWE';
                $relationAmount = $mySplitAmount;
            } elseif ($groupId !== '') {
                $relationType = 'GROUP_OTHER';
                $relationAmount = $totalAmount;
            } else {
                $relationType = 'PERSONAL';
                $relationAmount = $totalAmount;
            }

            // permission to edit or delete:
            // - wallet payment ($isWalletPaid === true) -> can edit and delete permanently
            // - other payments -> can edit and delete only if not settled
            $isLockedBySettlement = !$isWalletPaid && $isSettled;
            $canModify = !$isLockedBySettlement && $this->canModifyExpense($exp, $authUserId);

            return [
                'id'               => (string) $exp->_id,
                'group_id'         => $groupId !== '' ? $groupId : null,
                'wallet_id'        => $walletId !== '' ? $walletId : null,
                'is_wallet_paid'   => $isWalletPaid,
                'paid_by'          => $paidById !== '' ? $paidById : null,
                'description'      => $exp->description,
                'currency'         => $exp->currency ?? 'KHR',
                'rate'             => (float) ($exp->rate ?? 0),
                'total_amount'     => $totalAmount,
                'paid_at'          => $exp->paid_at ? $exp->paid_at->toISOString() : null,
                'is_settled'       => $isSettled,
                'split_type'       => $exp->split_type ?? 'EQUAL',
                'splits'           => $formattedSplits,
                'relation_type'    => $relationType,
                'relation_amount'  => $relationAmount,
                'my_split_amount'  => $mySplitAmount,
                'can_modify'       => $canModify,
                'payer'            => $payer ? [
                    'id'       => (string) $payer->_id,
                    'username' => $payer->username,
                    'email'    => $payer->email,
                    'avatar'   => $payer->avatar ?? null,
                ] : null,
                'group'            => $group ? [
                    'id'   => (string) $group->_id,
                    'name' => $group->name,
                ] : null,
                'wallet'           => $wallet ? [
                    'id'                => (string) $wallet->_id,
                    'is_enabled'        => (bool) $wallet->is_enabled,
                    'remaining_balance' => round((float) ($wallet->remaining_balance ?? 0), 2),
                ] : null,
                'created_at'       => $exp->created_at ? $exp->created_at->toISOString() : null,
            ];
        })->values()->all();
    }

    private function isValidObjectId(string $id): bool
    {
        return (bool) preg_match('/^[a-f\d]{24}$/i', $id);
    }

    private function buildIdVariants(string $id): array
    {
        $clean = trim($id);
        if ($clean === '') {
            return [];
        }

        $variants = [$clean];
        if ($this->isValidObjectId($clean)) {
            $variants[] = new ObjectId($clean);
        }

        return $variants;
    }

    private function getUserGroupIdVariants(array $userIdVariants): array
    {
        if (empty($userIdVariants)) {
            return [];
        }

        $groups = Group::where('is_active', true)
            ->where(function ($q) use ($userIdVariants) {
                $q->whereIn('created_by', $userIdVariants)
                    ->orWhereIn('members.user_id', $userIdVariants);
            })
            ->get(['_id']);

        $variants = [];
        foreach ($groups as $group) {
            $strId = (string) $group->_id;
            $variants[] = $strId;
            if ($this->isValidObjectId($strId)) {
                $variants[] = new ObjectId($strId);
            }
        }

        return $variants;
    }
}
