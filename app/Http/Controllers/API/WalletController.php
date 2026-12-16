<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use MongoDB\Driver\Exception\Exception as MongoDriverException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Request;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use App\Models\Group;
use App\Models\Wallet;
use Throwable;

class WalletController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try {
            $userIdStr = (string) ($request->user()->_id ?? $request->user()->id ?? '');

            if (!preg_match('/^[a-f\d]{24}$/i', $userIdStr)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'មិនអាចផ្ទៀងផ្ទាត់អត្តសញ្ញាណអ្នកប្រើប្រាស់បានទេ។',
                ], 401);
            }

            $userObjId = new ObjectId($userIdStr);

            // 1. Get all active group IDs where the user is the creator or a member
            $userGroupIds = Group::where('is_active', true)
                ->where(function ($q) use ($userObjId) {
                    $q->where('created_by', $userObjId)
                        ->orWhere('members.user_id', $userObjId);
                })
                ->get(['_id'])
                ->map(fn($group) => new ObjectId((string) $group->_id))
                ->values()
                ->all();

            $perPage = max(1, min(100, (int) ($request->per_page ?? 15)));
            $page    = max(1, (int) ($request->page ?? 1));
            $skip    = ($page - 1) * $perPage;

            if (empty($userGroupIds)) {
                return response()->json([
                    'status'  => true,
                    'message' => 'ទាញយកបញ្ជីកាបូបលុយ (Wallets) បានជោគជ័យ',
                    'data'    => [
                        'current_page' => $page,
                        'per_page'     => $perPage,
                        'total'        => 0,
                        'last_page'    => 0,
                        'data'         => [],
                    ],
                ], 200);
            }

            $matchStage = [
                'is_active' => true,
                'group_id'  => ['$in' => $userGroupIds],
            ];

            // 2. Filter by group_id if provided
            if ($request->filled('group_id')) {
                $reqGroupId = (string) $request->input('group_id');
                if (!preg_match('/^[a-f\d]{24}$/i', $reqGroupId)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'ទម្រង់ group_id មិនត្រឹមត្រូវទេ។',
                    ], 400);
                }

                $hasAccess = in_array($reqGroupId, array_map('strval', $userGroupIds), true);
                if (!$hasAccess) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'អ្នកមិនមានសិទ្ធិចូលមើលកាបូបលុយរបស់ក្រុមនេះទេ។',
                    ], 403);
                }

                $matchStage['group_id'] = new ObjectId($reqGroupId);
            }

            // 3. Use $facet to reduce lookup overhead
            $rawResult = Wallet::raw(function ($collection) use ($matchStage, $skip, $perPage) {
                return $collection->aggregate([
                    ['$match' => $matchStage],
                    ['$sort'  => ['created_at' => -1]],
                    [
                        '$facet' => [
                            'metadata' => [['$count' => 'total']],
                            'data'     => [
                                ['$skip'  => $skip],
                                ['$limit' => $perPage],
                                ...$this->getWallet(),
                            ],
                        ],
                    ],
                ]);
            });

            $resultArray = json_decode(json_encode(iterator_to_array($rawResult)), true);
            $total       = $resultArray[0]['metadata'][0]['total'] ?? 0;
            $items       = $resultArray[0]['data'] ?? [];

            return response()->json([
                'status'  => true,
                'message' => 'ទាញយកបញ្ជីកាបូបលុយ (Wallets) បានជោគជ័យ',
                'data'    => [
                    'current_page' => $page,
                    'per_page'     => $perPage,
                    'total'        => $total,
                    'last_page'    => $total > 0 ? (int) ceil($total / $perPage) : 0,
                    'data'         => $items,
                ],
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in WalletController@index: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in WalletController@index: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការទាញយកបញ្ជី Wallets។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        try {
            $validator = Validator::make(
                $request->all(),
                [
                    'group_id'           => ['required', 'string', 'regex:/^[a-f\d]{24}$/i'],
                    'holder_id'          => ['required', 'string', 'regex:/^[a-f\d]{24}$/i'],
                    'is_enabled'         => 'nullable|boolean',
                    'deposits'           => 'nullable|array',
                    'deposits.*.user_id' => ['required_with:deposits', 'string', 'regex:/^[a-f\d]{24}$/i'],
                    'deposits.*.amount'  => 'required_with:deposits|numeric|min:0.01',
                ],
                [
                    'group_id.required'                => 'សូមបញ្ជាក់ group_id ។',
                    'group_id.regex'                   => 'ទម្រង់ group_id មិនត្រឹមត្រូវតាមស្តង់ដារ ObjectId ទេ។',
                    'holder_id.required'               => 'សូមបញ្ជាក់ holder_id (អ្នកកាន់លុយរួម)។',
                    'holder_id.regex'                  => 'ទម្រង់ holder_id មិនត្រឹមត្រូវតាមស្តង់ដារ ObjectId ទេ។',
                    'deposits.array'                   => 'deposits ត្រូវតែជាទម្រង់ Array។',
                    'deposits.*.user_id.required_with' => 'សូមបញ្ជាក់ user_id សម្រាប់ការដាក់ប្រាក់នីមួយៗ។',
                    'deposits.*.user_id.regex'         => 'ទម្រង់ user_id ក្នុង deposits មិនត្រឹមត្រូវទេ។',
                    'deposits.*.amount.required_with'  => 'សូមបញ្ចូលចំនួនទឹកប្រាក់ (amount)។',
                    'deposits.*.amount.numeric'        => 'ចំនួនទឹកប្រាក់ត្រូវតែជាលេខ។',
                    'deposits.*.amount.min'            => 'ចំនួនទឹកប្រាក់ត្រូវតែធំជាង 0 ។',
                ]
            );

            if ($validator->fails()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ទិន្នន័យដែលបានបញ្ចូលមិនត្រឹមត្រូវទេ',
                    'errors'  => $validator->errors(),
                ], 422);
            }

            $groupObjectId  = new ObjectId((string) $request->group_id);
            $holderObjectId = new ObjectId((string) $request->holder_id);
            $userIdString   = (string) ($request->user()->_id ?? $request->user()->id ?? '');
            $userObjectId   = new ObjectId($userIdString);

            // 1. check group
            $group = Group::where('_id', $groupObjectId)->where('is_active', true)->first();
            if (!$group) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញក្រុមនេះទេ ឬក្រុមត្រូវបានលុបរួចហើយ។',
                ], 404);
            }

            // 2. Check permission only admin or creator
            if (!$group->isAdmin($userObjectId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'មានតែម្ចាស់ក្រុម ឬ ADMIN ប៉ុណ្ណោះដែលអាចបង្កើត Wallet បាន។',
                ], 403);
            }

            // 3. Prevention of creating multiple active wallets in the same group
            $existingWallet = Wallet::where('group_id', $groupObjectId)
                ->where('is_active', true)
                ->first();
            if ($existingWallet) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ក្រុមនេះមានកាបូបលុយរួម (Wallet) រួចហើយ។',
                ], 409);
            }

            // 4. Check if holder is a member of the group
            if (!$group->hasMember($holderObjectId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'អ្នកកាន់លុយ (holder_id) ត្រូវតែជាសមាជិកនៅក្នុងក្រុមនេះ។',
                ], 422);
            }

            // 5. Format initial deposits
            $formattedDeposits = [];
            $totalDeposited    = 0.0;
            $nowUtc            = new UTCDateTime();

            if ($request->filled('deposits')) {
                foreach ($request->deposits as $item) {
                    $depUserObjId = new ObjectId((string) $item['user_id']);
                    if (!$group->hasMember($depUserObjId)) {
                        return response()->json([
                            'status'  => false,
                            'message' => "អ្នកប្រើប្រាស់ ID {$item['user_id']} មិនមែនជាសមាជិកក្នុងក្រុមនេះទេ។",
                        ], 422);
                    }

                    $amount = round((float) $item['amount'], 2);
                    $formattedDeposits[] = [
                        '_id'     => new ObjectId(),
                        'user_id' => $depUserObjId,
                        'amount'  => $amount,
                    ];
                    $totalDeposited += $amount;
                }
            }

            $totalDeposited = round($totalDeposited, 2);

            $wallet = new Wallet();
            $wallet->group_id          = $groupObjectId;
            $wallet->holder_id         = $holderObjectId;
            $wallet->created_by        = $userObjectId;
            $wallet->is_enabled        = $request->has('is_enabled') ? (bool) $request->is_enabled : true;
            $wallet->is_active         = true;
            $wallet->total_deposited   = $totalDeposited;
            $wallet->remaining_balance = $totalDeposited;
            $wallet->deposits          = $formattedDeposits;
            $wallet->save();

            $populatedWallet = $this->findFormattedWallet((string) $wallet->_id);

            return response()->json([
                'status'  => true,
                'message' => 'បង្កើតកាបូបលុយរួម (Wallet) បានជោគជ័យ!',
                'data'    => $populatedWallet ?? $wallet,
            ], 201);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in WalletController@store: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'បរាជ័យក្នុងការរក្សាទុកទិន្នន័យចូលមូលដ្ឋានទិន្នន័យ។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in WalletController@store: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការបង្កើត Wallet។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $id)
    {
        try {
            if (!preg_match('/^[a-f\d]{24}$/i', $id)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ទម្រង់លេខសម្គាល់ Wallet (ID) មិនត្រឹមត្រូវទេ។',
                ], 400);
            }

            $wallet = $this->findFormattedWallet($id);

            if (!$wallet || empty($wallet['group']['id'])) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញ Wallet នេះទេ។',
                ], 404);
            }

            $userIdStr = (string) ($request->user()->_id ?? $request->user()->id ?? '');
            $userObjId = new ObjectId($userIdStr);

            $group = Group::where('_id', new ObjectId((string) $wallet['group']['id']))
                ->where('is_active', true)
                ->first();

            if (!$group) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញក្រុមរបស់ Wallet នេះទេ។',
                ], 404);
            }

            // 1. Check if user is a member of the group
            if (!$group->hasMember($userObjId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'អ្នកមិនមានសិទ្ធិចូលមើល Wallet នេះទេ។',
                ], 403);
            }

            // 2. Calculate total amount deposited by members
            $contributionsMap = [];
            foreach ((array) ($wallet['deposits'] ?? []) as $dep) {
                $depUid = (string) ($dep['user']['id'] ?? '');
                if ($depUid === '') {
                    continue;
                }
                if (!isset($contributionsMap[$depUid])) {
                    $contributionsMap[$depUid] = [
                        'user'         => $dep['user'],
                        'total_amount' => 0.0,
                        'count'        => 0,
                    ];
                }
                $contributionsMap[$depUid]['total_amount'] = round(
                    $contributionsMap[$depUid]['total_amount'] + (float) ($dep['amount'] ?? 0),
                    2
                );
                $contributionsMap[$depUid]['count']++;
            }

            // 3. Attach permission flags for frontend
            $isGroupCreator = (string) $group->created_by === $userIdStr;
            $isHolder       = (string) ($wallet['holder']['id'] ?? '') === $userIdStr;

            $wallet['permissions'] = [
                'is_creator' => $isGroupCreator,
                'is_admin'   => $group->isAdmin($userObjId),
                'is_holder'  => $isHolder,
                'can_toggle' => $isGroupCreator,
                'can_manage' => $group->isAdmin($userObjId) || $isHolder,
            ];
            $wallet['member_contributions'] = array_values($contributionsMap);

            return response()->json([
                'status'  => true,
                'message' => 'ទាញយកព័ត៌មាន Wallet បានជោគជ័យ',
                'data'    => $wallet,
            ], 200);
        } catch (Throwable $e) {
            Log::error('Error in WalletController@show: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការទាញយកព័ត៌មាន Wallet។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        try {
            if (!preg_match('/^[a-f\d]{24}$/i', $id)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ទម្រង់ wallet_id មិនត្រឹមត្រូវទេ។',
                ], 400);
            }

            $validator = Validator::make(
                $request->all(),
                [
                    'holder_id'          => ['nullable', 'string', 'regex:/^[a-f\d]{24}$/i'],
                    'is_enabled'         => 'nullable|boolean',
                    'deposits'           => 'nullable|array',
                    'deposits.*.user_id' => ['required_with:deposits', 'string', 'regex:/^[a-f\d]{24}$/i'],
                    'deposits.*.amount'  => 'required_with:deposits|numeric|min:0.01',
                ],
                [
                    'holder_id.regex'                  => 'ទម្រង់ holder_id មិនត្រឹមត្រូវតាមស្តង់ដារ ObjectId ទេ។',
                    'deposits.array'                   => 'deposits ត្រូវតែជាទម្រង់ Array។',
                    'deposits.*.user_id.required_with' => 'សូមបញ្ជាក់ user_id សម្រាប់ការដាក់ប្រាក់នីមួយៗ។',
                    'deposits.*.user_id.regex'         => 'ទម្រង់ user_id ក្នុង deposits មិនត្រឹមត្រូវទេ។',
                    'deposits.*.amount.required_with'  => 'សូមបញ្ចូលចំនួនទឹកប្រាក់ (amount)។',
                    'deposits.*.amount.numeric'        => 'ចំនួនទឹកប្រាក់ត្រូវតែជាលេខ។',
                    'deposits.*.amount.min'            => 'ចំនួនទឹកប្រាក់ត្រូវតែធំជាង 0 ។',
                ]
            );

            if ($validator->fails()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ទិន្នន័យដែលបានបញ្ចូលមិនត្រឹមត្រូវទេ',
                    'errors'  => $validator->errors(),
                ], 422);
            }

            $walletObjectId = new ObjectId($id);
            $wallet = Wallet::where('_id', $walletObjectId)
                ->where('is_active', true)
                ->first();

            if (!$wallet) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញកាបូបលុយរួមនេះទេ។',
                ], 404);
            }

            $group = Group::where('_id', new ObjectId((string) $wallet->group_id))
                ->where('is_active', true)
                ->first();

            if (!$group) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញក្រុមរបស់កាបូបលុយនេះទេ។',
                ], 404);
            }

            $userIdStr = (string) ($request->user()->_id ?? $request->user()->id ?? '');
            $userObjId = new ObjectId($userIdStr);

            // 1. Check permission (Only Creator or Group ADMIN or Holder)
            $isGroupCreator  = (string) $group->created_by === $userIdStr;
            $isWalletCreator = (string) ($wallet->created_by ?? '') === $userIdStr;
            $isCreator       = $isGroupCreator || $isWalletCreator;
            $isGroupAdmin    = $group->isAdmin($userObjId);

            if (!$isGroupAdmin && !$wallet->isHolder($userObjId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'អ្នកមិនមានសិទ្ធិកែប្រែកាបូបលុយរួមនេះទេ។',
                ], 403);
            }

            $nowUtc  = new UTCDateTime();
            $setData = [
                'updated_at' => $nowUtc,
            ];

            // 2. Update holder (Only Creator or Group ADMIN)
            if ($request->filled('holder_id')) {
                if (!$isGroupAdmin) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'មានតែម្ចាស់ក្រុម ឬ ADMIN ប៉ុណ្ណោះដែលអាចផ្លាស់ប្តូរអ្នកកាន់លុយបាន។',
                    ], 403);
                }

                $newHolderObjId = new ObjectId((string) $request->holder_id);
                if (!$group->hasMember($newHolderObjId)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'អ្នកកាន់លុយថ្មីត្រូវតែជាសមាជិកនៅក្នុងក្រុមនេះ។',
                    ], 422);
                }

                $setData['holder_id'] = $newHolderObjId;
            }

            // 3. Enable/Disable wallet (Only Creator)
            $nextEnabledState = (bool) $wallet->is_enabled;
            if ($request->has('is_enabled')) {
                if (!$isCreator) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'មានតែអ្នកបង្កើតប៉ុណ្ណោះដែលអាចបិទ ឬបើកកាបូបលុយរួមបាន។',
                    ], 403);
                }

                $nextEnabledState      = (bool) $request->boolean('is_enabled');
                $setData['is_enabled'] = $nextEnabledState;
            }

            // 4. Add funds to wallet (deposits)
            $newDeposits = [];
            $addedTotal  = 0.0;

            if ($request->filled('deposits') && is_array($request->deposits)) {
                if (!$nextEnabledState) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'កាបូបលុយរួមត្រូវបានបិទ (Disabled) មិនអាចបញ្ចូលប្រាក់បន្ថែមបានទេ។',
                    ], 422);
                }

                foreach ($request->deposits as $dep) {
                    $depUserId = (string) ($dep['user_id'] ?? '');
                    $depObjId  = new ObjectId($depUserId);

                    if (!$group->hasMember($depObjId)) {
                        return response()->json([
                            'status'  => false,
                            'message' => "អ្នកប្រើប្រាស់ ID {$depUserId} មិនមែនជាសមាជិកក្នុងក្រុមនេះទេ។",
                        ], 422);
                    }

                    $amount = round((float) $dep['amount'], 2);
                    $newDeposits[] = [
                        '_id'          => new ObjectId(),
                        'user_id'      => $depObjId,
                        'amount'       => $amount,
                        'note'         => isset($dep['note']) && trim((string) $dep['note']) !== ''
                            ? trim((string) $dep['note'])
                            : null,
                        'deposited_at' => $nowUtc,
                    ];
                    $addedTotal += $amount;
                }
            }

            $addedTotal = round($addedTotal, 2);
            $updateOps  = ['$set' => $setData];

            if (!empty($newDeposits)) {
                $updateOps['$push'] = [
                    'deposits' => ['$each' => $newDeposits],
                ];
                $updateOps['$inc'] = [
                    'total_deposited'   => $addedTotal,
                    'remaining_balance' => $addedTotal,
                ];
            }

            Wallet::raw(function ($collection) use ($walletObjectId, $updateOps) {
                return $collection->updateOne(['_id' => $walletObjectId], $updateOps);
            });

            $updatedWallet = $this->findFormattedWallet($id);

            return response()->json([
                'status'  => true,
                'message' => 'បានធ្វើបច្ចុប្បន្នភាពកាបូបលុយរួចរាល់!',
                'data'    => $updatedWallet,
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in WalletController@update: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in WalletController@update: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការកែប្រែកាបូបលុយ។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Add Deposit (Top-up Deposit)
     * POST /api/wallets/{id}/deposits
     */
    public function addDeposit(Request $request, string $id)
    {
        try {
            if (!preg_match('/^[a-f\d]{24}$/i', $id)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ទម្រង់ wallet_id មិនត្រឹមត្រូវទេ។',
                ], 400);
            }

            $validator = Validator::make(
                $request->all(),
                [
                    'user_id' => ['required', 'string', 'regex:/^[a-f\d]{24}$/i'],
                    'amount'  => 'required|numeric|min:0.01',
                    'note'    => 'nullable|string|max:255',
                ],
                [
                    'user_id.required' => 'សូមជ្រើសរើសសមាជិកដែលដាក់ប្រាក់។',
                    'user_id.regex'    => 'ទម្រង់ user_id មិនត្រឹមត្រូវតាមស្តង់ដារ ObjectId ទេ។',
                    'amount.required'  => 'សូមបញ្ចូលចំនួនទឹកប្រាក់។',
                    'amount.numeric'   => 'ចំនួនទឹកប្រាក់ត្រូវតែជាលេខ។',
                    'amount.min'       => 'ចំនួនទឹកប្រាក់ត្រូវតែធំជាង 0 ។',
                    'note.max'         => 'កំណត់ចំណាំមិនអាចលើសពី 255 តួអក្សរទេ។',
                ]
            );

            if ($validator->fails()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ទិន្នន័យដែលបានបញ្ចូលមិនត្រឹមត្រូវទេ',
                    'errors'  => $validator->errors(),
                ], 422);
            }

            $walletObjId = new ObjectId($id);
            $wallet = Wallet::where('_id', $walletObjId)
                ->where('is_active', true)
                ->first();

            if (!$wallet) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញកាបូបលុយរួមនេះទេ។',
                ], 404);
            }

            if (!$wallet->is_enabled) {
                return response()->json([
                    'status'  => false,
                    'message' => 'កាបូបលុយរួមត្រូវបានបិទ (Disabled) មិនអាចបញ្ចូលប្រាក់បន្ថែមបានទេ។',
                ], 422);
            }

            $group = Group::where('_id', new ObjectId((string) $wallet->group_id))
                ->where('is_active', true)
                ->first();

            if (!$group) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញក្រុមរបស់កាបូបលុយនេះទេ។',
                ], 404);
            }

            $authUserIdStr = (string) ($request->user()->_id ?? $request->user()->id ?? '');
            $authUserObjId = new ObjectId($authUserIdStr);
            $targetUserId  = (string) $request->input('user_id');
            $targetObjId   = new ObjectId($targetUserId);

            // Check if the current user is a member of the group
            if (!$group->hasMember($authUserObjId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'អ្នកមិនមានសិទ្ធិធ្វើប្រតិបត្តិការលើកាបូបលុយនេះទេ។',
                ], 403);
            }

            // Only Admin/Creator or Holder can add deposit for others
            $canManageAll = $group->isAdmin($authUserObjId) || $wallet->isHolder($authUserObjId);
            if (!$canManageAll && $authUserIdStr !== $targetUserId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'អ្នកអាចបញ្ចូលប្រាក់បានតែសម្រាប់គណនីផ្ទាល់ខ្លួនប៉ុណ្ណោះ។',
                ], 403);
            }

            // Check if the target user is a member of the group
            if (!$group->hasMember($targetObjId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'អ្នកប្រើប្រាស់ដែលបានជ្រើសរើសមិនមែនជាសមាជិកក្នុងក្រុមនេះទេ។',
                ], 422);
            }

            $amount = round((float) $request->input('amount'), 2);
            $note   = $request->filled('note') ? trim((string) $request->input('note')) : null;
            $nowUtc = new UTCDateTime();

            $newDeposit = [
                '_id'          => new ObjectId(),
                'user_id'      => $targetObjId,
                'amount'       => $amount,
                'note'         => $note !== '' ? $note : null,
                'deposited_at' => $nowUtc,
            ];

            Wallet::raw(function ($collection) use ($walletObjId, $newDeposit, $amount, $nowUtc) {
                return $collection->updateOne(
                    ['_id' => $walletObjId, 'is_active' => true],
                    [
                        '$push' => ['deposits' => $newDeposit],
                        '$inc'  => [
                            'total_deposited'   => $amount,
                            'remaining_balance' => $amount,
                        ],
                        '$set'  => ['updated_at' => $nowUtc],
                    ]
                );
            });

            $updatedWallet = $this->findFormattedWallet($id);

            return response()->json([
                'status'  => true,
                'message' => 'បានបន្ថែមប្រាក់ចូលកាបូបលុយរួមដោយជោគជ័យ!',
                'data'    => $updatedWallet,
            ], 201);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in WalletController@addDeposit: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'បរាជ័យក្នុងការបន្ថែមប្រាក់ចូលមូលដ្ឋានទិន្នន័យ។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in WalletController@addDeposit: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការបន្ថែមប្រាក់។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Update Deposit (Top-up Deposit) in Wallet
     * PUT /api/wallets/{id}/deposits/{depositId}
     */
    public function updateDeposit(Request $request, string $id, string $depositId)
    {
        try {
            if (!preg_match('/^[a-f\d]{24}$/i', $id) || !preg_match('/^[a-f\d]{24}$/i', $depositId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ទម្រង់ wallet_id ឬ deposit_id មិនត្រឹមត្រូវទេ។',
                ], 400);
            }

            $validator = Validator::make(
                $request->all(),
                [
                    'user_id' => ['nullable', 'string', 'regex:/^[a-f\d]{24}$/i'],
                    'amount'  => 'required|numeric|min:0.01',
                    'note'    => 'nullable|string|max:255',
                ],
                [
                    'user_id.regex'   => 'ទម្រង់ user_id មិនត្រឹមត្រូវតាមស្តង់ដារ ObjectId ទេ។',
                    'amount.required' => 'សូមបញ្ចូលចំនួនទឹកប្រាក់។',
                    'amount.numeric'  => 'ចំនួនទឹកប្រាក់ត្រូវតែជាលេខ។',
                    'amount.min'      => 'ចំនួនទឹកប្រាក់ត្រូវតែធំជាង 0 ។',
                    'note.max'        => 'កំណត់ចំណាំមិនអាចលើសពី 255 តួអក្សរទេ។',
                ]
            );

            if ($validator->fails()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ទិន្នន័យដែលបានបញ្ចូលមិនត្រឹមត្រូវទេ',
                    'errors'  => $validator->errors(),
                ], 422);
            }

            $walletObjId  = new ObjectId($id);
            $depositObjId = new ObjectId($depositId);

            $wallet = Wallet::where('_id', $walletObjId)
                ->where('is_active', true)
                ->first();

            if (!$wallet) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញកាបូបលុយរួមនេះទេ។',
                ], 404);
            }

            if (!$wallet->is_enabled) {
                return response()->json([
                    'status'  => false,
                    'message' => 'កាបូបលុយរួមត្រូវបានបិទ (Disabled) មិនអាចកែប្រែប្រតិបត្តិការបានទេ។',
                ], 422);
            }

            $group = Group::where('_id', new ObjectId((string) $wallet->group_id))
                ->where('is_active', true)
                ->first();

            if (!$group) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញក្រុមរបស់កាបូបលុយនេះទេ។',
                ], 404);
            }

            $authUserIdStr = (string) ($request->user()->_id ?? $request->user()->id ?? '');
            $authUserObjId = new ObjectId($authUserIdStr);

            // Find the existing deposit in the array
            $existingDeposit = null;
            foreach ((array) ($wallet->deposits ?? []) as $dep) {
                $currentId = $dep['_id'] ?? $dep['id'] ?? null;
                $currentIdStr = is_array($currentId) && isset($currentId['$oid'])
                    ? (string) $currentId['$oid']
                    : (string) $currentId;

                if ($currentIdStr !== '' && $currentIdStr === (string) $depositId) {
                    $existingDeposit = $dep;
                    break;
                }
            }

            if (!$existingDeposit) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញប្រតិបត្តិការដាក់ប្រាក់នេះទេ។',
                ], 404);
            }

            // Check permissions: Only Creator, Group ADMIN or Holder can edit the deposit
            $canManage = $group->isAdmin($authUserObjId) || $wallet->isHolder($authUserObjId);
            if (!$canManage) {
                return response()->json([
                    'status'  => false,
                    'message' => 'មានតែម្ចាស់ក្រុម, ADMIN ឬអ្នកកាន់លុយប៉ុណ្ណោះដែលអាចកែប្រែប្រតិបត្តិការនេះបាន។',
                ], 403);
            }

            // Check if the user_id is being changed (if provided)
            $nextUserObjId = new ObjectId((string) $existingDeposit['user_id']);
            if ($request->filled('user_id')) {
                $candidateObjId = new ObjectId((string) $request->input('user_id'));
                if (!$group->hasMember($candidateObjId)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'អ្នកប្រើប្រាស់ដែលបានជ្រើសរើសមិនមែនជាសមាជិកក្នុងក្រុមនេះទេ។',
                    ], 422);
                }
                $nextUserObjId = $candidateObjId;
            }

            $oldAmount  = round((float) ($existingDeposit['amount'] ?? 0), 2);
            $newAmount  = round((float) $request->input('amount'), 2);
            $amountDiff = round($newAmount - $oldAmount, 2);

            // Prevent remaining balance from going below 0 when reducing deposit amount
            $currentRemaining = round((float) ($wallet->remaining_balance ?? 0), 2);
            if (($currentRemaining + $amountDiff) < 0) {
                return response()->json([
                    'status'  => false,
                    'message' => 'មិនអាចកាត់បន្ថយចំនួនប្រាក់ទាបជាងចំនួនដែលបានចំណាយរួចហើយទេ (សមតុល្យនៅសល់មិនគ្រប់គ្រាន់)។',
                ], 422);
            }

            $note   = $request->has('note') ? trim((string) $request->input('note')) : ($existingDeposit['note'] ?? null);
            $nowUtc = new UTCDateTime();

            $updateOps = [
                '$set' => [
                    'deposits.$.user_id'    => $nextUserObjId,
                    'deposits.$.amount'     => $newAmount,
                    'deposits.$.note'       => ($note !== '' && $note !== null) ? $note : null,
                    'deposits.$.updated_at' => $nowUtc,
                    'updated_at'            => $nowUtc,
                ],
            ];

            if ($amountDiff !== 0.0) {
                $updateOps['$inc'] = [
                    'total_deposited'   => $amountDiff,
                    'remaining_balance' => $amountDiff,
                ];
            }

            Wallet::raw(function ($collection) use ($walletObjId, $depositObjId, $updateOps) {
                return $collection->updateOne(
                    [
                        '_id'          => $walletObjId,
                        'is_active'    => true,
                        'deposits._id' => $depositObjId,
                    ],
                    $updateOps
                );
            });

            $updatedWallet = $this->findFormattedWallet($id);

            return response()->json([
                'status'  => true,
                'message' => 'បានកែប្រែប្រតិបត្តិការដាក់ប្រាក់ដោយជោគជ័យ!',
                'data'    => $updatedWallet,
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in WalletController@updateDeposit: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'បរាជ័យក្នុងការកែប្រែទិន្នន័យក្នុងមូលដ្ឋានទិន្នន័យ។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in WalletController@updateDeposit: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការកែប្រែប្រតិបត្តិការដាក់ប្រាក់។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Delete a specific deposit from Wallet
     * DELETE /api/wallets/{id}/deposits/{depositId}
     */
    public function destroyDeposit(Request $request, string $id, string $depositId)
    {
        try {
            if (!preg_match('/^[a-f\d]{24}$/i', $id) || !preg_match('/^[a-f\d]{24}$/i', $depositId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ទម្រង់ wallet_id ឬ deposit_id មិនត្រឹមត្រូវទេ។',
                ], 400);
            }

            $walletObjId  = new ObjectId($id);
            $depositObjId = new ObjectId($depositId);

            $wallet = Wallet::where('_id', $walletObjId)
                ->where('is_active', true)
                ->first();

            if (!$wallet) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញកាបូបលុយរួមនេះទេ។',
                ], 404);
            }

            if (!$wallet->is_enabled) {
                return response()->json([
                    'status'  => false,
                    'message' => 'កាបូបលុយរួមត្រូវបានបិទ (Disabled) មិនអាចលុបប្រតិបត្តិការបានទេ។',
                ], 422);
            }

            $group = Group::where('_id', new ObjectId((string) $wallet->group_id))
                ->where('is_active', true)
                ->first();

            if (!$group) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញក្រុមរបស់កាបូបលុយនេះទេ។',
                ], 404);
            }

            $authUserIdStr = (string) ($request->user()->_id ?? $request->user()->id ?? '');
            $authUserObjId = new ObjectId($authUserIdStr);

            // 1. Check permissions: Only Creator, Group ADMIN or Holder can delete
            $canManage = $group->isAdmin($authUserObjId) || $wallet->isHolder($authUserObjId);
            if (!$canManage) {
                return response()->json([
                    'status'  => false,
                    'message' => 'មានតែម្ចាស់ក្រុម, ADMIN ឬអ្នកកាន់លុយប៉ុណ្ណោះដែលអាចលុបប្រតិបត្តិការដាក់ប្រាក់នេះបាន។',
                ], 403);
            }

            // 2. Find the deposit to delete in the array
            $targetDeposit = null;
            foreach ((array) ($wallet->deposits ?? []) as $dep) {
                $currentId = $dep['_id'] ?? $dep['id'] ?? null;
                $currentIdStr = is_array($currentId) && isset($currentId['$oid'])
                    ? (string) $currentId['$oid']
                    : (string) $currentId;

                if ($currentIdStr !== '' && $currentIdStr === (string) $depositId) {
                    $targetDeposit = $dep;
                    break;
                }
            }

            if (!$targetDeposit) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញប្រតិបត្តិការដាក់ប្រាក់នេះទេ។',
                ], 404);
            }

            $depositAmount    = round((float) ($targetDeposit['amount'] ?? 0), 2);
            $currentRemaining = round((float) ($wallet->remaining_balance ?? 0), 2);

            // 3. Prevent balance from going negative when deleting deposit
            if ($currentRemaining < $depositAmount) {
                return response()->json([
                    'status'  => false,
                    'message' => 'មិនអាចលុបប្រតិបត្តិការដាក់ប្រាក់នេះបានទេ ដោយសារទឹកប្រាក់មួយចំនួនត្រូវបានចំណាយរួចហើយ (សមតុល្យនៅសល់មិនគ្រប់គ្រាន់)។',
                ], 422);
            }

            $nowUtc = new UTCDateTime();

            Wallet::raw(function ($collection) use ($walletObjId, $depositObjId, $depositAmount, $nowUtc) {
                return $collection->updateOne(
                    [
                        '_id'       => $walletObjId,
                        'is_active' => true,
                    ],
                    [
                        '$pull' => [
                            'deposits' => ['_id' => $depositObjId],
                        ],
                        '$inc' => [
                            'total_deposited'   => -$depositAmount,
                            'remaining_balance' => -$depositAmount,
                        ],
                        '$set' => [
                            'updated_at' => $nowUtc,
                        ],
                    ]
                );
            });

            $updatedWallet = $this->findFormattedWallet($id);

            return response()->json([
                'status'  => true,
                'message' => 'បានលុបប្រតិបត្តិការដាក់ប្រាក់ដោយជោគជ័យ!',
                'data'    => $updatedWallet,
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in WalletController@destroyDeposit: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'បរាជ័យក្នុងការលុបទិន្នន័យចេញពីមូលដ្ឋានទិន្នន័យ។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in WalletController@destroyDeposit: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការលុបប្រតិបត្តិការដាក់ប្រាក់។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        //
    }

    /**
     * Helper get formatted wallet with related data
     */
    private function findFormattedWallet(string $walletId): ?array
    {
        if (!preg_match('/^[a-f\d]{24}$/i', $walletId)) {
            return null;
        }

        $walletObjId = new ObjectId($walletId);
        $rawResult   = Wallet::raw(function ($collection) use ($walletObjId) {
            return $collection->aggregate([
                ['$match' => ['_id' => $walletObjId, 'is_active' => true]],
                ...$this->getWallet(),
            ]);
        });

        $items = json_decode(json_encode(iterator_to_array($rawResult)), true);
        return $items[0] ?? null;
    }

    /**
     * Aggregation stages for fetching wallet details (Group, Holder and Deposits)
     */
    private function getWallet(): array
    {
        return [
            [
                '$lookup' => [
                    'from'     => 'groups',
                    'let'      => ['groupId' => '$group_id'],
                    'pipeline' => [
                        ['$match' => ['$expr' => ['$eq' => ['$_id', '$$groupId']]]],
                        ['$project' => ['_id' => 1, 'name' => 1]],
                    ],
                    'as' => 'group_doc',
                ],
            ],
            [
                '$unwind' => [
                    'path'                       => '$group_doc',
                    'preserveNullAndEmptyArrays' => true,
                ],
            ],
            [
                '$lookup' => [
                    'from'     => 'users',
                    'let'      => ['holderId' => '$holder_id'],
                    'pipeline' => [
                        ['$match' => ['$expr' => ['$eq' => ['$_id', '$$holderId']]]],
                        ['$project' => ['_id' => 1, 'username' => 1, 'email' => 1]],
                    ],
                    'as' => 'holder_doc',
                ],
            ],
            [
                '$unwind' => [
                    'path'                       => '$holder_doc',
                    'preserveNullAndEmptyArrays' => true,
                ],
            ],
            [
                '$lookup' => [
                    'from'         => 'users',
                    'localField'   => 'deposits.user_id',
                    'foreignField' => '_id',
                    'pipeline'     => [
                        ['$project' => ['_id' => 1, 'username' => 1, 'email' => 1]],
                    ],
                    'as'           => 'deposit_users',
                ],
            ],
            [
                '$project' => [
                    '_id'               => 0,
                    'id'                => ['$toString' => '$_id'],
                    'is_enabled'        => 1,
                    'total_deposited'   => 1,
                    'remaining_balance' => 1,
                    'created_at'        => 1,
                    'updated_at'        => 1,
                    'group'             => [
                        '$cond' => [
                            'if'   => ['$ifNull' => ['$group_doc', false]],
                            'then' => [
                                'id'   => ['$toString' => '$group_doc._id'],
                                'name' => '$group_doc.name',
                            ],
                            'else' => null,
                        ],
                    ],
                    'holder' => [
                        '$cond' => [
                            'if'   => ['$ifNull' => ['$holder_doc', false]],
                            'then' => [
                                'id'       => ['$toString' => '$holder_doc._id'],
                                'username' => '$holder_doc.username',
                                'email'    => ['$ifNull' => ['$holder_doc.email', '']],
                            ],
                            'else' => null,
                        ],
                    ],
                    'deposits' => [
                        '$map' => [
                            'input' => ['$ifNull' => ['$deposits', []]],
                            'as'    => 'dep',
                            'in'    => [
                                'id' => [
                                    '$cond' => [
                                        'if'   => ['$ifNull' => ['$$dep._id', false]],
                                        'then' => ['$toString' => '$$dep._id'],
                                        'else' => null,
                                    ],
                                ],
                                'amount'       => '$$dep.amount',
                                'note'         => ['$ifNull' => ['$$dep.note', null]],
                                'deposited_at' => ['$ifNull' => ['$$dep.deposited_at', null]],
                                'user'         => [
                                    '$let' => [
                                        'vars' => [
                                            'matchedUser' => [
                                                '$arrayElemAt' => [
                                                    [
                                                        '$filter' => [
                                                            'input' => '$deposit_users',
                                                            'as'    => 'u',
                                                            'cond'  => [
                                                                '$eq' => [
                                                                    ['$toString' => '$$u._id'],
                                                                    ['$toString' => '$$dep.user_id'],
                                                                ],
                                                            ],
                                                        ],
                                                    ],
                                                    0,
                                                ],
                                            ],
                                        ],
                                        'in' => [
                                            'id'       => ['$toString' => '$$dep.user_id'],
                                            'username' => ['$ifNull' => ['$$matchedUser.username', 'Unknown']],
                                            'email'    => ['$ifNull' => ['$$matchedUser.email', '']],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
