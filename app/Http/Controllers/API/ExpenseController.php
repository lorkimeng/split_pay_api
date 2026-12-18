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
            $userId = $this->idToString(Auth::id());
            $userObjectIds = $this->buildIdVariants($userId);

            // Get Group IDs where User is a member (or creator)
            $userGroupIds = $this->getUserGroupIdVariants($userObjectIds);

            $query = Expense::where('is_active', true);

            $scope = strtolower(trim((string) $request->input('scope', '')));

            // 1. Filter by group_id
            if ($request->filled('group_id')) {
                $requestedGroupId = $this->idToString($request->input('group_id'));
                $groupVariants = $this->buildIdVariants($requestedGroupId);

                $groupVariantStrings = array_map(fn($v) => $this->idToString($v), $groupVariants);
                $userGroupIdStrings = array_map(fn($v) => $this->idToString($v), $userGroupIds);

                $isMember = !empty(array_intersect($groupVariantStrings, $userGroupIdStrings));

                if (!$isMember) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'អ្នកមិនមានសិទ្ធិមើលទិន្នន័យចំណាយរបស់ក្រុមនេះទេ!',
                    ], 403);
                }

                $query->whereIn('group_id', $groupVariants);
            } elseif ($scope === 'group') {
                if (empty($userGroupIds)) {
                    return response()->json([
                        'status' => 'success',
                        'data'   => [],
                    ]);
                }

                $query->whereIn('group_id', $userGroupIds);
            } elseif ($scope === 'personal') {
                $query->whereNull('group_id')
                    ->where(function ($q) use ($userObjectIds) {
                        $q->whereIn('paid_by', $userObjectIds)
                            ->orWhereIn('splits.user_id', $userObjectIds);
                    });
            } else {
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

            // 2. Filter by settlement status (optional: ?is_settled=true / false)
            if ($request->has('is_settled') && $request->input('is_settled') !== '') {
                $isSettledFilter = filter_var($request->input('is_settled'), FILTER_VALIDATE_BOOLEAN);
                if ($isSettledFilter) {
                    $query->where('is_settled', true);
                } else {
                    $query->where('is_settled', '!=', true);
                }
            }

            // 3. Search by description
            if ($request->filled('search')) {
                $search = trim((string) $request->input('search'));
                $query->where('description', 'like', "%{$search}%");
            }

            $expenses = $query->orderBy('paid_at', 'desc')
                ->orderBy('created_at', 'desc')
                ->get();

            $formatted = $this->attachExpenseMetadata($expenses);

            $enriched = collect($formatted)->map(function ($item) use ($userId) {
                $row = is_array($item) ? $item : $item->toArray();

                $isWalletPaid = !empty($row['wallet_id']);
                $rawSplits = (array) ($row['splits'] ?? []);
                $paidBy = $this->idToString($row['paid_by'] ?? '');
                $createdBy = $this->idToString($row['created_by'] ?? '') ?: $paidBy;

                $mySplit = null;
                $settledCount = 0;
                $unsettledCount = 0;
                $debtorsCount = 0;
                $debtorsSettledCount = 0;
                $normalizedSplits = [];

                foreach ($rawSplits as $split) {
                    $splitId = $this->idToString($split['id'] ?? $split['_id'] ?? '');
                    $uid = $this->idToString($split['user_id'] ?? '');
                    $amt = round((float) ($split['amount'] ?? 0), 2);
                    $isSplitSettled = $isWalletPaid || (bool) ($split['is_settled'] ?? false);

                    if ($uid !== '' && $uid !== $paidBy) {
                        $debtorsCount++;
                        if ($isSplitSettled) {
                            $debtorsSettledCount++;
                        }
                    }

                    if ($isSplitSettled) {
                        $settledCount++;
                    } else {
                        $unsettledCount++;
                    }

                    $normalized = array_merge($split, [
                        'id'         => $splitId !== '' ? $splitId : null,
                        'user_id'    => $uid,
                        'amount'     => $amt,
                        'is_settled' => $isSplitSettled,
                        'settled_at' => $split['settled_at'] ?? null,
                    ]);

                    if ($uid === $userId) {
                        $mySplit = $normalized;
                    }

                    $normalizedSplits[] = $normalized;
                }

                $isPersonalOnly = empty($row['group_id']) && count($normalizedSplits) <= 1;

                $row['is_personal_only'] = $isPersonalOnly;
                $row['splits'] = $normalizedSplits;
                $row['my_split'] = $mySplit;
                $row['my_is_settled'] = $isWalletPaid
                    || ($paidBy === $userId)
                    || (bool) ($mySplit['is_settled'] ?? false);
                $row['debtors_count'] = $debtorsCount;
                $row['debtors_settled_count'] = $debtorsSettledCount;
                $row['settled_count'] = $settledCount;
                $row['unsettled_count'] = $unsettledCount;
                $row['can_modify'] = ($createdBy !== '' && $createdBy === $userId)
                    && ($isWalletPaid || $isPersonalOnly || !((bool) ($row['is_settled'] ?? false)));

                return $row;
            })->values();

            return response()->json([
                'status' => 'success',
                'data'   => $enriched,
            ]);
        } catch (Throwable $e) {
            Log::error('ExpenseController@index failed: ' . $e->getMessage(), [
                'user_id' => $this->idToString(Auth::id()),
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
            $authUserId = $this->idToString(Auth::id());
            $totalAmount = round((float) $validated['total_amount'], 2);
            $currency = strtoupper(trim((string) ($validated['currency'] ?? 'KHR')));
            $rate = round((float) ($validated['rate'] ?? 0), 6);
            $groupId = $this->idToString($validated['group_id'] ?? '');
            $walletId = $this->idToString($validated['wallet_id'] ?? '');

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

                $memberIds = array_map(
                    fn($id) => $this->idToString($id),
                    $this->extractGroupMemberIds($group)
                );

                if (!in_array($authUserId, $memberIds, true)) {
                    return response()->json([
                        'status'  => 'error',
                        'message' => 'អ្នកមិនមែនជាសមាជិកនៃក្រុមនេះទេ!',
                    ], 403);
                }
            }

            // Set payer (paid_by)
            $paidBy = $this->idToString($validated['paid_by'] ?? '') ?: $authUserId;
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
                // Personal Expense: (EQUAL or CUSTOM)
                $personalParticipantIds = collect($rawSplits)
                    ->pluck('user_id')
                    ->map(fn($id) => $this->idToString($id))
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
                $groupDbId = $this->idToString($group->_id);
                $wallet = Wallet::whereIn('_id', $this->buildIdVariants($walletId))
                    ->whereIn('group_id', $this->buildIdVariants($groupDbId))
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

            // 4. Create Expense record (store all IDs as real BSON ObjectId)
            $isPaidByWallet = ($wallet !== null);
            $forceAllSettled = $isPaidByWallet || (bool) ($validated['is_settled'] ?? false);

            $allSplitsSettled = true;
            $nowIso = now()->toISOString();

            $formattedSplits = array_map(function ($split) use ($paidBy, $forceAllSettled, $nowIso, &$allSplitsSettled) {
                $memberId = $this->idToString($split['user_id'] ?? '');
                $amount = round((float) ($split['amount'] ?? 0), 2);

                $isMemberSettled = $forceAllSettled || ($memberId === $paidBy) || ($amount <= 0);

                if (!$isMemberSettled) {
                    $allSplitsSettled = false;
                }

                return [
                    '_id'        => Expense::toBsonId($split['_id'] ?? null) ?? new \MongoDB\BSON\ObjectId(),
                    'user_id'    => Expense::toBsonId($memberId),
                    'amount'     => $amount,
                    'is_settled' => $isMemberSettled,
                    'settled_at' => $isMemberSettled ? $nowIso : null,
                ];
            }, $splits);

            $expense = Expense::create([
                'group_id'     => $group ? Expense::toBsonId($this->idToString($group->_id)) : null,
                'wallet_id'    => $wallet ? Expense::toBsonId($this->idToString($wallet->_id)) : null,
                'paid_by'      => Expense::toBsonId($paidBy),
                'created_by'   => Expense::toBsonId($authUserId),
                'description'  => trim($validated['description']),
                'currency'     => $currency,
                'rate'         => $rate,
                'total_amount' => $totalAmount,
                'paid_at'      => $validated['paid_at'] ?? now(),
                'is_settled'   => $allSplitsSettled,
                'split_type'   => $splitType,
                'splits'       => $formattedSplits,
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
                        'wallet_id' => $this->idToString($deductedWalletId),
                        'amount'    => $deductedAmount,
                        'error'     => $rollbackEx->getMessage(),
                    ]);
                }
            }

            Log::error('ExpenseController@store failed: ' . $e->getMessage(), [
                'user_id' => $this->idToString(Auth::id()),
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

            $authUserId = $this->idToString(Auth::id());
            $oldGroupId = $this->idToString($expense->group_id);
            $oldWalletId = $this->idToString($expense->wallet_id);
            $oldAmount = round((float) ($expense->total_amount ?? 0), 2);
            $oldSplits = (array) ($expense->splits ?? []);

            $isWalletPaidOld = ($oldWalletId !== '');
            $isPersonalOnly = ($oldGroupId === '') && count($oldSplits) <= 1;

            // 1. Check modification permissions (original payer or Group Creator/Admin)
            if (!$this->canModifyExpense($expense, $authUserId)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'អ្នកមិនមានសិទ្ធិកែប្រែកំណត់ត្រាចំណាយនេះទេ!',
                ], 403);
            }

            // Lock settled expenses unless it's Wallet-paid or Personal-only
            if (!$isWalletPaidOld && !$isPersonalOnly && (bool) $expense->is_settled) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'ប្រតិបត្តិការដែលបានទូទាត់សងរួចហើយ (Settled) មិនអាចកែប្រែ ឬលុបបានទេ!',
                ], 422);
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
                $incomingGroupId = $this->idToString($validated['group_id'] ?? '');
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
                ? $this->idToString($validated['wallet_id'] ?? '')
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

                $memberIds = array_map(
                    fn($uid) => $this->idToString($uid),
                    $this->extractGroupMemberIds($group)
                );
            }

            $oldPaidBy = $this->idToString($expense->paid_by);
            $paidBy = array_key_exists('paid_by', $validated)
                ? ($this->idToString($validated['paid_by'] ?? '') ?: $oldPaidBy)
                : $oldPaidBy;

            if ($group && !in_array($paidBy, $memberIds, true)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'អ្នកបង់ប្រាក់ (paid_by) មិនមែនជាសមាជិកនៃក្រុមនេះទេ!',
                ], 422);
            }

            // 3. Recalculate Splits
            $splitType = strtoupper((string) ($validated['split_type'] ?? ($expense->split_type ?? 'EQUAL')));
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
                $personalParticipantIds = collect($rawSplits)
                    ->pluck('user_id')
                    ->map(fn($uid) => $this->idToString($uid))
                    ->filter(fn($uid) => $uid !== '')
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

            // 5. Save expense changes (preserve existing _id, is_settled, settled_at and store as real BSON ObjectId)
            $existingSplitStates = [];
            foreach ($oldSplits as $oldSplit) {
                $uid = $this->idToString($oldSplit['user_id'] ?? '');
                if ($uid !== '') {
                    $existingSplitStates[$uid] = [
                        '_id'        => $oldSplit['_id'] ?? null,
                        'is_settled' => (bool) ($oldSplit['is_settled'] ?? false),
                        'settled_at' => $oldSplit['settled_at'] ?? null,
                    ];
                }
            }

            $isPaidByWallet = ($newWalletId !== '');
            $forceAllSettled = $isPaidByWallet || (array_key_exists('is_settled', $validated) && (bool) $validated['is_settled']);

            $allSplitsSettled = true;
            $nowIso = now()->toISOString();

            $formattedSplits = array_map(function ($split) use (
                $paidBy,
                $forceAllSettled,
                $existingSplitStates,
                $nowIso,
                &$allSplitsSettled
            ) {
                $memberId = $this->idToString($split['user_id'] ?? '');
                $amount = round((float) ($split['amount'] ?? 0), 2);
                $prev = $existingSplitStates[$memberId] ?? ['_id' => null, 'is_settled' => false, 'settled_at' => null];

                $isMemberSettled = $forceAllSettled
                    || ($memberId === $paidBy)
                    || ($amount <= 0)
                    || $prev['is_settled'];

                if (!$isMemberSettled) {
                    $allSplitsSettled = false;
                }

                $splitId = Expense::toBsonId($prev['_id'] ?? ($split['_id'] ?? null))
                    ?? new \MongoDB\BSON\ObjectId();

                return [
                    '_id'        => $splitId,
                    'user_id'    => Expense::toBsonId($memberId),
                    'amount'     => $amount,
                    'is_settled' => $isMemberSettled,
                    'settled_at' => $isMemberSettled ? ($prev['settled_at'] ?? $nowIso) : null,
                ];
            }, $splits);

            $createdBy = $this->idToString($expense->created_by) ?: ($oldPaidBy ?: $authUserId);

            $expense->fill([
                'wallet_id'    => $newWalletId !== '' ? Expense::toBsonId($newWalletId) : null,
                'paid_by'      => Expense::toBsonId($paidBy),
                'created_by'   => Expense::toBsonId($createdBy),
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
                'is_settled'   => $allSplitsSettled,
                'split_type'   => $splitType,
                'splits'       => $formattedSplits,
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
                'user_id'    => $this->idToString(Auth::id()),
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

            $authUserId = $this->idToString(Auth::id());
            $groupId = $this->idToString($expense->group_id);
            $walletId = $this->idToString($expense->wallet_id);
            $splits = (array) ($expense->splits ?? []);

            $isWalletPaid = ($walletId !== '');
            $isPersonalOnly = ($groupId === '') && count($splits) <= 1;

            // 1. Check delete permission
            if (!$this->canModifyExpense($expense, $authUserId)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'អ្នកមិនមានសិទ្ធិលុបកំណត់ត្រាចំណាយនេះទេ!',
                ], 403);
            }

            // Lock settled expenses unless it's Wallet-paid or Personal-only
            if (!$isWalletPaid && !$isPersonalOnly && (bool) $expense->is_settled) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'ប្រតិបត្តិការដែលបានទូទាត់សងរួចហើយ (Settled) មិនអាចកែប្រែ ឬលុបបានទេ!',
                ], 422);
            }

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
                        'expense_id' => $this->idToString($softDeletedExpenseId),
                        'error'      => $rollbackEx->getMessage(),
                    ]);
                }
            }

            Log::error('ExpenseController@destroy failed: ' . $e->getMessage(), [
                'expense_id' => $id,
                'user_id'    => $this->idToString(Auth::id()),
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
        $originalSplits = null;
        $originalIsSettled = false;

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

            $authUserId = $this->idToString(Auth::id());
            if (!$this->canSettleExpense($expense, $authUserId)) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'អ្នកមិនមានសិទ្ធិទូទាត់ប្រតិបត្តិការចំណាយនេះទេ!',
                ], 403);
            }

            $targetSplitId = $this->idToString($request->input('split_id', ''));
            $targetUserId = $this->idToString($request->input('target_user_id', ''));

            $groupId = $this->idToString($expense->group_id);
            $isGroupExpense = $groupId !== '';
            $expensePaidBy = $this->idToString($expense->paid_by) ?: $authUserId;
            $expenseIdStr = $this->idToString($expense->_id);
            $isCreditor = ($authUserId === $expensePaidBy);

            if (!$isCreditor) {
                $targetUserId = $authUserId;
                $targetSplitId = '';
            }

            $totalAmount = round((float) ($expense->total_amount ?? 0), 2);
            $originalSplits = (array) ($expense->splits ?? []);
            $originalIsSettled = (bool) $expense->is_settled;
            $nowIso = now()->toISOString();

            $debtorSplits = [];
            $updatedSplits = [];
            $allSplitsSettled = true;
            $matchedAny = false;

            foreach ($originalSplits as $split) {
                $sid = $this->idToString($split['_id'] ?? '');
                $uid = $this->idToString($split['user_id'] ?? '');

                $amt = round((float) ($split['amount'] ?? 0), 2);
                $alreadySettled = (bool) ($split['is_settled'] ?? false);

                $shouldSettleThis = false;
                if ($targetSplitId !== '') {
                    $shouldSettleThis = ($sid === $targetSplitId);
                } elseif ($targetUserId !== '') {
                    $shouldSettleThis = ($uid === $targetUserId);
                } else {
                    $shouldSettleThis = $isCreditor;
                }

                $newIsSettled = $alreadySettled;
                $newSettledAt = $split['settled_at'] ?? null;

                if ($shouldSettleThis && !$alreadySettled) {
                    $newIsSettled = true;
                    $newSettledAt = $nowIso;
                    $matchedAny = true;

                    if ($uid !== '' && $uid !== $expensePaidBy && $amt > 0) {
                        $debtorSplits[] = [
                            'user_id' => $uid,
                            'amount'  => $amt,
                        ];
                    }
                }

                if (!$newIsSettled) {
                    $allSplitsSettled = false;
                }

                $updatedSplits[] = [
                    '_id'        => Expense::toBsonId($sid) ?? new \MongoDB\BSON\ObjectId(),
                    'user_id'    => Expense::toBsonId($uid),
                    'amount'     => $amt,
                    'is_settled' => $newIsSettled,
                    'settled_at' => $newSettledAt,
                ];
            }

            if (empty($originalSplits)) {
                $allSplitsSettled = true;
                $matchedAny = true;
            }

            if (!$matchedAny) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'ចំណែកទូទាត់នេះត្រូវបានទូទាត់សងរួចហើយ ឬរកមិនឃើញទិន្នន័យ!',
                ], 422);
            }

            $affected = Expense::where('_id', $expense->_id)
                ->where('is_active', true)
                ->where('is_settled', false)
                ->update([
                    'is_settled' => $allSplitsSettled,
                    'splits'     => $updatedSplits,
                ]);

            if ($affected === 0) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'ប្រតិបត្តិការចំណាយនេះត្រូវបានទូទាត់រួចហើយ!',
                ], 409);
            }

            $markedExpenseId = $expense->_id;

            $createdSettlements = [];

            if (!empty($debtorSplits)) {
                foreach ($debtorSplits as $debtor) {
                    $createdSettlements[] = Settlement::create([
                        'group_id'        => $isGroupExpense ? $groupId : null,
                        'wallet_id'       => null,
                        'expense_id'      => $expenseIdStr,
                        'expense_ids'     => [$expenseIdStr],
                        'payer_id'        => $debtor['user_id'],
                        'receiver_id'     => $expensePaidBy,
                        'settled_at'      => now(),
                        'settlement_type' => $isGroupExpense ? 'GROUP_SETTLEMENT' : 'DEBT_PAYMENT',
                        'amount'          => $debtor['amount'],
                        'currency'        => $expense->currency ?? 'KHR',
                        'status'          => 'COMPLETED',
                        'is_active'       => true,
                    ]);
                }
            } elseif (empty($originalSplits)) {
                $createdSettlements[] = Settlement::create([
                    'group_id'        => $isGroupExpense ? $groupId : null,
                    'wallet_id'       => null,
                    'expense_id'      => $expenseIdStr,
                    'expense_ids'     => [$expenseIdStr],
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
                'message' => $allSplitsSettled
                    ? 'បានទូទាត់សងគ្រប់គ្នារួចរាល់!'
                    : 'បានទូទាត់សងចំណែករបស់អ្នកដោយជោគជ័យ!',
                'data'    => [
                    'expense'     => $formatted[0] ?? $freshExpense,
                    'settlements' => $createdSettlements,
                ],
            ]);
        } catch (Throwable $e) {
            if ($markedExpenseId !== null) {
                try {
                    Expense::where('_id', $markedExpenseId)->update([
                        'is_settled' => $originalIsSettled,
                        'splits'     => $originalSplits,
                    ]);
                } catch (Throwable $rollbackEx) {
                    Log::critical('Failed to rollback expense is_settled on settleExpense', [
                        'expense_id' => $this->idToString($markedExpenseId),
                        'error'      => $rollbackEx->getMessage(),
                    ]);
                }
            }

            Log::error('ExpenseController@settleExpense failed: ' . $e->getMessage(), [
                'expense_id' => $id,
                'user_id'    => $this->idToString(Auth::id()),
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

    private function idToString($value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (is_string($value) || is_numeric($value)) {
            return trim((string) $value);
        }

        if (is_array($value)) {
            if (isset($value['$oid'])) {
                return trim((string) $value['$oid']);
            }
            if (isset($value['oid'])) {
                return trim((string) $value['oid']);
            }
            return '';
        }

        if (is_object($value)) {
            // 1. Standard BSON ObjectId
            if ($value instanceof \MongoDB\BSON\ObjectId) {
                return trim((string) $value);
            }

            // 2. If it has __toString()
            if (method_exists($value, '__toString')) {
                return trim((string) $value);
            }

            // 3. MongoDB\Laravel\Eloquent\Casts\ObjectId or wrapper objects
            if (method_exists($value, 'getValue')) {
                return $this->idToString($value->getValue());
            }

            if (method_exists($value, 'jsonSerialize')) {
                $serialized = $value->jsonSerialize();
                if (is_string($serialized) || is_array($serialized)) {
                    return $this->idToString($serialized);
                }
            }

            if (isset($value->oid)) {
                return trim((string) $value->oid);
            }

            // 4. Fallback for Eloquent Cast object via toArray / cast properties
            $arr = (array) $value;
            foreach (['$oid', 'oid', 'value'] as $key) {
                if (isset($arr[$key])) {
                    return $this->idToString($arr[$key]);
                }
            }

            // Fallback: encode to JSON and extract $oid or string
            $json = json_encode($value);
            if ($json !== false) {
                $decoded = json_decode($json, true);
                if (is_string($decoded)) {
                    return trim($decoded);
                }
                if (is_array($decoded) && isset($decoded['$oid'])) {
                    return trim((string) $decoded['$oid']);
                }
            }

            return '';
        }

        return trim((string) $value);
    }

    private function attachExpenseMetadata($expenses): array
    {
        if ($expenses->isEmpty()) {
            return [];
        }

        $authUserId = $this->idToString(Auth::id());
        $userIds = [];
        $groupIds = [];
        $walletIds = [];

        foreach ($expenses as $exp) {
            $paidBy = $this->idToString($exp->paid_by);
            $groupId = $this->idToString($exp->group_id);
            $walletId = $this->idToString($exp->wallet_id);

            if ($paidBy !== '') {
                $userIds[$paidBy] = true;
            }
            if ($groupId !== '') {
                $groupIds[$groupId] = true;
            }
            if ($walletId !== '') {
                $walletIds[$walletId] = true;
            }

            foreach ((array) ($exp->splits ?? []) as $split) {
                $uid = $this->idToString($split['user_id'] ?? '');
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
            ->keyBy(fn($u) => $this->idToString($u->_id));

        // Batch load Groups
        $groupQueryIds = [];
        foreach (array_keys($groupIds) as $gid) {
            $groupQueryIds = array_merge($groupQueryIds, $this->buildIdVariants($gid));
        }
        $groupsMap = empty($groupQueryIds)
            ? collect()
            : Group::whereIn('_id', $groupQueryIds)
            ->get(['_id', 'name', 'created_by', 'members'])
            ->keyBy(fn($g) => $this->idToString($g->_id));

        // Batch load Wallets
        $walletQueryIds = [];
        foreach (array_keys($walletIds) as $wid) {
            $walletQueryIds = array_merge($walletQueryIds, $this->buildIdVariants($wid));
        }
        $walletsMap = empty($walletQueryIds)
            ? collect()
            : Wallet::whereIn('_id', $walletQueryIds)
            ->get(['_id', 'holder_id', 'is_enabled', 'remaining_balance'])
            ->keyBy(fn($w) => $this->idToString($w->_id));

        return $expenses->map(function ($exp) use ($authUserId, $usersMap, $groupsMap, $walletsMap) {
            $paidById = $this->idToString($exp->paid_by);
            $createdById = $this->idToString($exp->created_by) ?: $paidById;
            $groupId = $this->idToString($exp->group_id);
            $walletId = $this->idToString($exp->wallet_id);
            $totalAmount = round((float) ($exp->total_amount ?? 0), 2);
            $isSettled = (bool) $exp->is_settled;
            $isWalletPaid = $walletId !== '';

            $payer = $usersMap->get($paidById);
            $group = $groupsMap->get($groupId);
            $wallet = $walletsMap->get($walletId);

            $mySplitAmount = 0.0;
            $othersSplitAmount = 0.0;
            $myIsSettled = $isWalletPaid || ($paidById === $authUserId);
            $debtorsCount = 0;
            $debtorsSettledCount = 0;

            $formattedSplits = array_map(function ($split) use (
                $authUserId,
                $paidById,
                $usersMap,
                $isWalletPaid,
                &$mySplitAmount,
                &$othersSplitAmount,
                &$myIsSettled,
                &$debtorsCount,
                &$debtorsSettledCount
            ) {
                $splitId = $this->idToString($split['_id'] ?? '');
                $uid = $this->idToString($split['user_id'] ?? '');
                $amt = round((float) ($split['amount'] ?? 0), 2);
                $splitSettled = $isWalletPaid || (bool) ($split['is_settled'] ?? false);
                $u = $usersMap->get($uid);

                if ($uid === $authUserId) {
                    $mySplitAmount = round($mySplitAmount + $amt, 2);
                    $myIsSettled = $myIsSettled || $splitSettled;
                } else {
                    $othersSplitAmount = round($othersSplitAmount + $amt, 2);
                }

                // Count only debtors (exclude payer)
                if ($uid !== '' && $uid !== $paidById) {
                    $debtorsCount++;
                    if ($splitSettled) {
                        $debtorsSettledCount++;
                    }
                }

                return [
                    'id'         => $splitId !== '' ? $splitId : null,
                    'user_id'    => $uid,
                    'amount'     => $amt,
                    'is_settled' => $splitSettled,
                    'settled_at' => $split['settled_at'] ?? null,
                    'user'       => $u ? [
                        'id'       => $this->idToString($u->_id),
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

            $isPersonalOnly = ($groupId === '') && count($formattedSplits) <= 1;

            // Permission to edit or delete:
            // - Wallet payment ($isWalletPaid === true) -> always editable/deletable
            // - Personal only ($isPersonalOnly === true) -> always editable/deletable
            // - Other payments -> editable/deletable only if not settled
            $isLockedBySettlement = !$isWalletPaid && !$isPersonalOnly && $isSettled;
            $canModify = !$isLockedBySettlement && $this->canModifyExpense($exp, $authUserId);

            return [
                'id'                    => $this->idToString($exp->_id),
                'group_id'              => $groupId !== '' ? $groupId : null,
                'wallet_id'             => $walletId !== '' ? $walletId : null,
                'is_wallet_paid'        => $isWalletPaid,
                'is_personal_only'      => $isPersonalOnly,
                'paid_by'               => $paidById !== '' ? $paidById : null,
                'created_by'            => $createdById !== '' ? $createdById : null,
                'description'           => $exp->description,
                'currency'              => $exp->currency ?? 'KHR',
                'rate'                  => (float) ($exp->rate ?? 0),
                'total_amount'          => $totalAmount,
                'paid_at'               => $exp->paid_at ? $exp->paid_at->toISOString() : null,
                'is_settled'            => $isSettled,
                'my_is_settled'         => $myIsSettled,
                'debtors_count'         => $debtorsCount,
                'debtors_settled_count' => $debtorsSettledCount,
                'split_type'            => $exp->split_type ?? 'EQUAL',
                'splits'                => $formattedSplits,
                'relation_type'         => $relationType,
                'relation_amount'       => $relationAmount,
                'my_split_amount'       => $mySplitAmount,
                'can_modify'            => $canModify,
                'payer'                 => $payer ? [
                    'id'       => $this->idToString($payer->_id),
                    'username' => $payer->username,
                    'email'    => $payer->email,
                    'avatar'   => $payer->avatar ?? null,
                ] : null,
                'group'                 => $group ? [
                    'id'   => $this->idToString($group->_id),
                    'name' => $group->name,
                ] : null,
                'wallet'                => $wallet ? [
                    'id'                => $this->idToString($wallet->_id),
                    'is_enabled'        => (bool) $wallet->is_enabled,
                    'remaining_balance' => round((float) ($wallet->remaining_balance ?? 0), 2),
                ] : null,
                'created_at'            => $exp->created_at ? $exp->created_at->toISOString() : null,
            ];
        })->values()->all();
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
        $creatorId = $expense->created_by ?? '';
        if (is_array($creatorId) && isset($creatorId['$oid'])) {
            $creatorId = $creatorId['$oid'];
        }
        $creatorId = trim((string) $creatorId);

        if ($creatorId === '') {
            $fallbackPaidBy = $expense->paid_by ?? '';
            if (is_array($fallbackPaidBy) && isset($fallbackPaidBy['$oid'])) {
                $fallbackPaidBy = $fallbackPaidBy['$oid'];
            }
            $creatorId = trim((string) $fallbackPaidBy);
        }

        return $creatorId !== '' && $creatorId === $userId;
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

    private function isValidObjectId(string $id): bool
    {
        return (bool) preg_match('/^[a-f\d]{24}$/i', $id);
    }

    private function buildIdVariants($id): array
    {
        $hex = $this->idToString($id);
        if ($hex === '') {
            return [];
        }

        $variants = [$hex];
        if (preg_match('/^[a-f0-9]{24}$/i', $hex)) {
            $variants[] = new \MongoDB\BSON\ObjectId($hex);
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
