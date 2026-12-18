<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Settlement;
use App\Models\Wallet;
use App\Models\Expense;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\Exception as MongoDriverException;
use Illuminate\Validation\ValidationException;
use Throwable;

class SettlementController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try {
            $userIdString = (string) $request->user()->_id;
            $userObjectId = new ObjectId($userIdString);

            $rawGroupIds = Group::where('is_active', true)
                ->where(function ($q) use ($userObjectId, $userIdString) {
                    $q->whereIn('created_by', [$userObjectId, $userIdString])
                        ->orWhereIn('members.user_id', [$userObjectId, $userIdString]);
                })
                ->pluck('_id')
                ->all();

            $userGroupIdCandidates = [];
            foreach ($rawGroupIds as $gid) {
                $str = (string) $gid;
                $userGroupIdCandidates[] = $str;
                if (preg_match('/^[a-f\d]{24}$/i', $str)) {
                    $userGroupIdCandidates[] = new ObjectId($str);
                }
            }

            $baseScopeFilter = ['is_active' => true];

            if ($request->filled('group_id')) {
                if (!preg_match('/^[a-f\d]{24}$/i', $request->group_id)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'ទម្រង់ group_id មិនត្រឹមត្រូវទេ។',
                    ], 400);
                }
                $gidStr = (string) $request->group_id;
                $baseScopeFilter['group_id'] = ['$in' => [$gidStr, new ObjectId($gidStr)]];
            } elseif ($request->filled('scope')) {
                $scope = strtolower(trim((string) $request->scope));
                if ($scope === 'group') {
                    $baseScopeFilter['group_id'] = ['$nin' => [null, '']];
                } elseif ($scope === 'personal') {
                    $baseScopeFilter['group_id'] = ['$in' => [null, '']];
                }
            }

            $perPage = max(1, min(100, (int) ($request->per_page ?? 15)));
            $page    = max(1, (int) ($request->page ?? 1));
            $skip    = ($page - 1) * $perPage;

            $debtSummaryData = $page === 1
                ? $this->calculateUserDebtsAggregate($userIdString, $userObjectId, $baseScopeFilter)
                : null;

            $orConditions = [
                ['payer_id'    => ['$in' => [$userObjectId, $userIdString]]],
                ['receiver_id' => ['$in' => [$userObjectId, $userIdString]]],
            ];
            if (!empty($userGroupIdCandidates)) {
                $orConditions[] = ['group_id' => ['$in' => $userGroupIdCandidates]];
            }

            $matchStage = array_merge($baseScopeFilter, [
                '$or' => $orConditions,
            ]);

            if ($request->filled('wallet_id')) {
                if (!preg_match('/^[a-f\d]{24}$/i', $request->wallet_id)) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'ទម្រង់ wallet_id មិនត្រឹមត្រូវទេ។',
                    ], 400);
                }
                $widStr = (string) $request->wallet_id;
                $matchStage['wallet_id'] = ['$in' => [$widStr, new ObjectId($widStr)]];
            }

            if ($request->filled('status')) {
                $matchStage['status'] = strtoupper(trim($request->status));
            }

            if ($request->filled('settlement_type')) {
                $matchStage['settlement_type'] = strtoupper(trim($request->settlement_type));
            }

            $rawResult = Settlement::raw(function ($collection) use ($matchStage, $skip, $perPage) {
                return $collection->aggregate([
                    ['$match' => $matchStage],
                    ['$sort'  => ['created_at' => -1]],
                    [
                        '$facet' => [
                            'metadata' => [['$count' => 'total']],
                            'data'     => [
                                ['$skip'  => $skip],
                                ['$limit' => $perPage],
                                ...$this->getSettlementLookupStages(),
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
                'message' => 'ទាញយកទិន្នន័យការទូទាត់ (Settlements) បានជោគជ័យ',
                'data'    => [
                    'summary'      => $debtSummaryData['summary'] ?? null,
                    'i_owe'        => $debtSummaryData['i_owe'] ?? [],
                    'owed_to_me'   => $debtSummaryData['owed_to_me'] ?? [],
                    'current_page' => $page,
                    'per_page'     => $perPage,
                    'total'        => $total,
                    'last_page'    => $total > 0 ? (int) ceil($total / $perPage) : 1,
                    'data'         => $items,
                ],
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in SettlementController@index: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in SettlementController@index: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការទាញយកបញ្ជី Settlements។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $walletIncremented = false;
        $targetWalletObjId = null;
        $incrementAmount = 0.0;

        try {
            $authUserId = $this->idToString($request->user()->_id);

            $rawExpId = $request->input('expense_id');
            if (is_array($rawExpId)) {
                $rawExpId = $rawExpId['$oid'] ?? $rawExpId['_id'] ?? null;
            }
            $cleanedExpId = $this->idToString($rawExpId);

            $request->merge([
                'expense_id' => $cleanedExpId !== '' ? $cleanedExpId : null,
            ]);

            $validated = $request->validate([
                'group_id'        => ['nullable', 'string', 'regex:/^[a-f\d]{24}$/i'],
                'wallet_id'       => ['nullable', 'string', 'regex:/^[a-f\d]{24}$/i'],
                'payer_id'        => ['required', 'string', 'regex:/^[a-f\d]{24}$/i'],
                'receiver_id'     => ['required', 'string', 'regex:/^[a-f\d]{24}$/i', 'different:payer_id'],
                'expense_id'      => ['nullable', 'string', 'regex:/^[a-f\d]{24}$/i'],
                'settlement_type' => ['nullable', 'string', 'in:DEBT_PAYMENT,GROUP_SETTLEMENT'],
                'currency'        => ['nullable', 'string', 'in:KHR,USD'],
                'amount'          => ['required', 'numeric', 'min:0.01'],
                'settled_at'      => ['nullable', 'date'],
            ], [
                'receiver_id.different' => 'អ្នកសង និងអ្នកទទួលប្រាក់មិនអាចជាមនុស្សតែម្នាក់បានទេ។',
                'amount.min'            => 'ចំនួនទឹកប្រាក់ទូទាត់ត្រូវតែធំជាង 0។',
            ]);

            $payerIdStr    = trim((string) $validated['payer_id']);
            $receiverIdStr = trim((string) $validated['receiver_id']);
            $payerObjId    = new ObjectId($payerIdStr);
            $receiverObjId = new ObjectId($receiverIdStr);

            if ($authUserId !== $payerIdStr && $authUserId !== $receiverIdStr) {
                return response()->json([
                    'status'  => false,
                    'message' => 'អ្នកមិនមានសិទ្ធិកត់ត្រាការទូទាត់ជំនួសភាគីផ្សេងទេ។',
                ], 403);
            }

            $groupIdStr     = !empty($validated['group_id']) ? trim((string) $validated['group_id']) : null;
            $groupObjId     = $groupIdStr ? new ObjectId($groupIdStr) : null;
            $walletIdStr    = ($groupIdStr && !empty($validated['wallet_id'])) ? trim((string) $validated['wallet_id']) : null;
            $walletObjId    = $walletIdStr ? new ObjectId($walletIdStr) : null;
            $settlementType = strtoupper($validated['settlement_type'] ?? ($walletIdStr ? 'GROUP_SETTLEMENT' : 'DEBT_PAYMENT'));
            $currency       = strtoupper($validated['currency'] ?? 'KHR');
            $amount         = round((float) $validated['amount'], 2);

            $settledAt = !empty($validated['settled_at'])
                ? Carbon::parse($validated['settled_at'])
                : Carbon::now();

            if ($groupObjId) {
                $group = Group::where('_id', $groupObjId)
                    ->where('is_active', true)
                    ->first();

                if (!$group) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'រកមិនឃើញទិន្នន័យក្រុមនេះទេ។',
                    ], 404);
                }
            }

            // Prevent duplicate click within 5 seconds
            $duplicateQuery = Settlement::where('is_active', true)
                ->where('status', 'COMPLETED')
                ->where('payer_id', $payerObjId)
                ->where('receiver_id', $receiverObjId)
                ->where('amount', $amount)
                ->where('created_at', '>=', Carbon::now()->subSeconds(5));

            if ($groupObjId) {
                $duplicateQuery->where('group_id', $groupObjId);
            } else {
                $duplicateQuery->whereNull('group_id');
            }

            if ($duplicateQuery->exists()) {
                return response()->json([
                    'status'  => false,
                    'message' => 'ប្រតិបត្តិការទូទាត់នេះទើបតែត្រូវបានកត់ត្រារួចរាល់ហើយ។',
                ], 409);
            }

            $updatedWallet = null;

            // If GROUP_SETTLEMENT with wallet -> increment wallet balance
            if ($walletObjId) {
                $wallet = Wallet::where('_id', $walletObjId)->first();
                if (!$wallet) {
                    return response()->json([
                        'status'  => false,
                        'message' => 'រកមិនឃើញកាបូបរួមរបស់ក្រុមនេះទេ។',
                    ], 404);
                }

                Wallet::where('_id', $wallet->_id)->increment('remaining_balance', $amount);
                $walletIncremented = true;
                $targetWalletObjId = $wallet->_id;
                $incrementAmount   = $amount;
                $updatedWallet     = Wallet::find($wallet->_id);
            }

            // 1. Check if expense_id is provided
            $expenseObjectId = null;
            if (!empty($validated['expense_id']) && preg_match('/^[a-f\d]{24}$/i', $validated['expense_id'])) {
                $expenseObjectId = new ObjectId($validated['expense_id']);
            }

            // 2. Fallback: find unsettled expense between payer and receiver (support ObjectId & string)
            if ($expenseObjectId === null) {
                $unsettledQuery = Expense::where('is_active', true)
                    ->where('is_settled', false)
                    ->whereNull('wallet_id')
                    ->whereIn('paid_by', [$receiverObjId, $receiverIdStr])
                    ->whereIn('splits.user_id', [$payerObjId, $payerIdStr]);

                if ($groupObjId) {
                    $unsettledQuery->whereIn('group_id', [$groupObjId, $groupIdStr]);
                } else {
                    $unsettledQuery->where(function ($q) {
                        $q->whereNull('group_id')->orWhere('group_id', '');
                    });
                }

                $matchedExpense = $unsettledQuery->orderBy('paid_at', 'asc')->first(['_id']);
                if ($matchedExpense) {
                    $hexId = $this->idToString($matchedExpense->_id);
                    if (preg_match('/^[a-f\d]{24}$/i', $hexId)) {
                        $expenseObjectId = new ObjectId($hexId);
                    }
                }
            }

            // Save to settlements collection with status = COMPLETED
            $settlement = Settlement::create([
                'group_id'        => $groupObjId,
                'wallet_id'       => $walletObjId,
                'expense_id'      => $expenseObjectId,
                'payer_id'        => $payerObjId,
                'receiver_id'     => $receiverObjId,
                'settled_at'      => $settledAt,
                'settlement_type' => $settlementType,
                'currency'        => $currency,
                'amount'          => $amount,
                'status'          => 'COMPLETED',
                'is_active'       => true,
            ]);

            $this->markRelatedExpenseAsSettled($expenseObjectId, $payerIdStr);

            $enriched = $this->findEnrichedSettlement($this->idToString($settlement->_id));

            return response()->json([
                'status'  => true,
                'message' => 'បានកត់ត្រាការទូទាត់សងរួចរាល់ដោយជោគជ័យ!',
                'data'    => [
                    'settlement' => $enriched ?? $settlement,
                    'wallet'     => $updatedWallet,
                ],
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'ទិន្នន័យដែលបានបញ្ជូនមិនត្រឹមត្រូវទេ។',
                'errors'  => $e->errors(),
            ], 422);
        } catch (MongoDriverException $e) {
            $this->rollbackWalletIncrement($walletIncremented, $targetWalletObjId, $incrementAmount);
            Log::error('MongoDB Error in SettlementController@store: ' . $e->getMessage(), [
                'user_id' => $this->idToString($request->user()?->_id),
                'payload' => $request->all(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            $this->rollbackWalletIncrement($walletIncremented, $targetWalletObjId, $incrementAmount);
            Log::error('Error in SettlementController@store: ' . $e->getMessage(), [
                'user_id' => $this->idToString($request->user()?->_id),
                'payload' => $request->all(),
                'trace'   => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការរក្សាទុកការទូទាត់សង។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        //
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
            if ($value instanceof ObjectId) {
                return trim((string) $value);
            }
            if (method_exists($value, '__toString')) {
                return trim((string) $value);
            }
            if (method_exists($value, 'getValue')) {
                return $this->idToString($value->getValue());
            }
            if (isset($value->oid)) {
                return trim((string) $value->oid);
            }
            if (method_exists($value, 'jsonSerialize')) {
                return $this->idToString($value->jsonSerialize());
            }
            $json = json_encode($value);
            if ($json !== false) {
                $decoded = json_decode($json, true);
                if (is_string($decoded) || is_array($decoded)) {
                    return $this->idToString($decoded);
                }
            }
        }

        return '';
    }

    protected function findEnrichedSettlement(string $id): ?array
    {
        $raw = Settlement::raw(function ($collection) use ($id) {
            return $collection->aggregate([
                ['$match' => ['_id' => new ObjectId($id)]],
                ...$this->getSettlementLookupStages(),
            ]);
        });

        $arr = json_decode(json_encode(iterator_to_array($raw)), true);
        return $arr[0] ?? null;
    }

    protected function rollbackWalletIncrement(bool $incremented, $walletObjId, float $amount): void
    {
        if (!$incremented || !$walletObjId || $amount <= 0) {
            return;
        }

        try {
            Wallet::where('_id', $walletObjId)->decrement('remaining_balance', $amount);
        } catch (Throwable $rollbackEx) {
            Log::critical('Failed to rollback wallet increment in SettlementController: ' . $rollbackEx->getMessage());
        }
    }

    /**
     * Helper: Aggregation Stages
     */
    private function getSettlementLookupStages(): array
    {
        return [
            [
                '$lookup' => [
                    'from'         => 'groups',
                    'localField'   => 'group_id',
                    'foreignField' => '_id',
                    'as'           => 'group_doc',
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
                    'from'         => 'wallets',
                    'localField'   => 'wallet_id',
                    'foreignField' => '_id',
                    'as'           => 'wallet_doc',
                ],
            ],
            [
                '$unwind' => [
                    'path'                       => '$wallet_doc',
                    'preserveNullAndEmptyArrays' => true,
                ],
            ],
            [
                '$lookup' => [
                    'from'         => 'users',
                    'localField'   => 'payer_id',
                    'foreignField' => '_id',
                    'as'           => 'payer_doc',
                ],
            ],
            [
                '$unwind' => [
                    'path'                       => '$payer_doc',
                    'preserveNullAndEmptyArrays' => true,
                ],
            ],
            [
                '$lookup' => [
                    'from'         => 'users',
                    'localField'   => 'receiver_id',
                    'foreignField' => '_id',
                    'as'           => 'receiver_doc',
                ],
            ],
            [
                '$unwind' => [
                    'path'                       => '$receiver_doc',
                    'preserveNullAndEmptyArrays' => true,
                ],
            ],
            [
                '$project' => [
                    '_id'             => 0,
                    'id'              => ['$toString' => '$_id'],
                    'settlement_type' => 1,
                    'amount'          => 1,
                    'status'          => 1,
                    'is_active'       => 1,
                    'settled_at' => [
                        '$cond' => [
                            'if'   => [
                                '$and' => [
                                    ['$ne' => ['$settled_at', null]],
                                    ['$eq' => [['$type' => '$settled_at'], 'date']],
                                ],
                            ],
                            'then' => [
                                '$dateToString' => [
                                    'format' => '%Y-%m-%d %H:%M:%S',
                                    'date'   => '$settled_at',
                                ],
                            ],
                            'else' => null,
                        ],
                    ],
                    'group' => [
                        '$cond' => [
                            'if'   => ['$ifNull' => ['$group_doc', false]],
                            'then' => [
                                'id'   => ['$toString' => '$group_doc._id'],
                                'name' => '$group_doc.name',
                            ],
                            'else' => null,
                        ],
                    ],
                    'wallet' => [
                        '$cond' => [
                            'if'   => ['$ifNull' => ['$wallet_doc', false]],
                            'then' => [
                                'id'                => ['$toString' => '$wallet_doc._id'],
                                'remaining_balance' => '$wallet_doc.remaining_balance',
                            ],
                            'else' => null,
                        ],
                    ],
                    'payer' => [
                        '$cond' => [
                            'if'   => ['$ifNull' => ['$payer_doc', false]],
                            'then' => [
                                '_id'      => ['$toString' => '$payer_doc._id'],
                                'username' => '$payer_doc.username',
                            ],
                            'else' => null,
                        ],
                    ],
                    'receiver' => [
                        '$cond' => [
                            'if'   => ['$ifNull' => ['$receiver_doc', false]],
                            'then' => [
                                '_id'      => ['$toString' => '$receiver_doc._id'],
                                'username' => '$receiver_doc.username',
                            ],
                            'else' => null,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Calculate user debts aggregate
     */
    protected function calculateUserDebtsAggregate(string $userId, ObjectId $userObjectId, array $baseFilter): array
    {
        $userCandidates = [$userId, $userObjectId];

        // 1. Get completed settlements to avoid double-counting
        // To prevent cases where an expense has 2 debtors, and one has already paid (is_settled = false for the other)
        $completedSettlements = Settlement::where('is_active', true)
            ->where('status', 'COMPLETED')
            ->whereNotNull('expense_id')
            ->get(['expense_id', 'payer_id']);

        $settledPairs = [];
        foreach ($completedSettlements as $stl) {
            $eid = is_array($stl->expense_id) ? ($stl->expense_id['$oid'] ?? '') : (string) ($stl->expense_id ?? '');
            $pid = is_array($stl->payer_id) ? ($stl->payer_id['$oid'] ?? '') : (string) ($stl->payer_id ?? '');
            if ($eid !== '' && $pid !== '') {
                $settledPairs[$eid . '_' . $pid] = true;
            }
        }

        // 2. Get expenses that are not settled
        $pipeline = [
            [
                '$match' => array_merge($baseFilter, [
                    'wallet_id'  => null,
                    'is_settled' => ['$ne' => true],
                    '$or'        => [
                        ['paid_by' => ['$in' => $userCandidates]],
                        ['splits.user_id' => ['$in' => $userCandidates]],
                    ],
                ]),
            ],
            ['$unwind' => '$splits'],
            [
                '$project' => [
                    'expense_id'    => ['$toString' => '$_id'],
                    'payer_str'     => ['$toString' => '$paid_by'],
                    'split_uid_str' => ['$toString' => '$splits.user_id'],
                    'group_str'     => [
                        '$cond' => [
                            'if'   => ['$ifNull' => ['$group_id', false]],
                            'then' => ['$toString' => '$group_id'],
                            'else' => '',
                        ],
                    ],
                    'currency'      => ['$toUpper' => ['$ifNull' => ['$currency', 'KHR']]],
                    'split_amount'  => ['$toDouble' => ['$ifNull' => ['$splits.amount', 0]]],
                ],
            ],
            [
                '$project' => [
                    'expense_id'    => '$expense_id',
                    'debtor_id'     => '$split_uid_str',
                    'other_user_id' => [
                        '$cond' => [
                            'if'   => ['$eq' => ['$payer_str', $userId]],
                            'then' => '$split_uid_str',
                            'else' => '$payer_str',
                        ],
                    ],
                    'group_id'      => '$group_str',
                    'currency'      => '$currency',
                    'net'           => [
                        '$cond' => [
                            'if'   => [
                                '$and' => [
                                    ['$eq' => ['$payer_str', $userId]],
                                    ['$ne' => ['$split_uid_str', $userId]],
                                ],
                            ],
                            'then' => '$split_amount',
                            'else' => [
                                '$cond' => [
                                    'if'   => [
                                        '$and' => [
                                            ['$ne' => ['$payer_str', $userId]],
                                            ['$eq' => ['$split_uid_str', $userId]],
                                        ],
                                    ],
                                    'then' => ['$multiply' => ['$split_amount', -1]],
                                    'else' => 0,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            [
                '$match' => [
                    'net'           => ['$ne' => 0],
                    'other_user_id' => ['$ne' => ''],
                ],
            ],
            [
                '$addFields' => [
                    'user_oid'  => [
                        '$cond' => [
                            'if'   => ['$eq' => [['$strLenCP' => '$other_user_id'], 24]],
                            'then' => ['$toObjectId' => '$other_user_id'],
                            'else' => null,
                        ],
                    ],
                    'group_oid' => [
                        '$cond' => [
                            'if'   => ['$eq' => [['$strLenCP' => '$group_id'], 24]],
                            'then' => ['$toObjectId' => '$group_id'],
                            'else' => null,
                        ],
                    ],
                ],
            ],
            [
                '$lookup' => [
                    'from'         => 'users',
                    'localField'   => 'user_oid',
                    'foreignField' => '_id',
                    'pipeline'     => [
                        ['$project' => ['_id' => 1, 'username' => 1, 'name' => 1, 'email' => 1]],
                    ],
                    'as'           => 'user_docs',
                ],
            ],
            [
                '$lookup' => [
                    'from'         => 'groups',
                    'localField'   => 'group_oid',
                    'foreignField' => '_id',
                    'pipeline'     => [
                        ['$project' => ['_id' => 1, 'name' => 1]],
                    ],
                    'as'           => 'group_docs',
                ],
            ],
            [
                '$project' => [
                    'expense_id' => 1,
                    'debtor_id'  => 1,
                    'user_id'    => '$other_user_id',
                    'group_id'   => [
                        '$cond' => [
                            'if'   => ['$eq' => ['$group_id', '']],
                            'then' => null,
                            'else' => '$group_id',
                        ],
                    ],
                    'currency'   => 1,
                    'net'        => ['$round' => ['$net', 2]],
                    'user'       => ['$arrayElemAt' => ['$user_docs', 0]],
                    'group'      => ['$arrayElemAt' => ['$group_docs', 0]],
                ],
            ],
        ];

        $rawDebts = Expense::raw(function ($collection) use ($pipeline) {
            return $collection->aggregate($pipeline);
        });

        $rows = json_decode(json_encode(iterator_to_array($rawDebts)), true);

        $iOwe = [];
        $owedToMe = [];
        $summary = [
            'i_owe'      => ['KHR' => 0.0, 'USD' => 0.0],
            'owed_to_me' => ['KHR' => 0.0, 'USD' => 0.0],
        ];

        foreach ($rows as $row) {
            $expId = (string) ($row['expense_id'] ?? '');
            $debtorId = (string) ($row['debtor_id'] ?? '');

            // Skip if this debtor has already settled for this expense
            if ($expId !== '' && $debtorId !== '' && isset($settledPairs[$expId . '_' . $debtorId])) {
                continue;
            }

            $net = (float) ($row['net'] ?? 0);
            if (abs($net) < 0.01) {
                continue;
            }

            $currency = strtoupper($row['currency'] ?? 'KHR');
            $absAmount = abs($net);
            $otherUserId = (string) $row['user_id'];
            $validExpenseId = preg_match('/^[a-f\d]{24}$/i', $expId) ? $expId : null;

            $item = [
                'user_id'    => $otherUserId,
                'user'       => $row['user'] ?? null,
                'group_id'   => $row['group_id'] ?? null,
                'group'      => $row['group'] ?? null,
                'currency'   => $currency,
                'amount'     => $absAmount,
                'expense_id' => $validExpenseId,
            ];

            if ($net < 0) {
                $item['direction']   = 'I_OWE';
                $item['payer_id']    = $userId;
                $item['receiver_id'] = $otherUserId;
                $iOwe[] = $item;

                if (isset($summary['i_owe'][$currency])) {
                    $summary['i_owe'][$currency] += $absAmount;
                }
            } else {
                $item['direction']   = 'OWED_TO_ME';
                $item['payer_id']    = $otherUserId;
                $item['receiver_id'] = $userId;
                $owedToMe[] = $item;

                if (isset($summary['owed_to_me'][$currency])) {
                    $summary['owed_to_me'][$currency] += $absAmount;
                }
            }
        }

        return [
            'summary'    => $summary,
            'i_owe'      => $iOwe,
            'owed_to_me' => $owedToMe,
        ];
    }

    /**
     * Mark related expenses as settled and lock them from further modification
     */
    private function markRelatedExpenseAsSettled(?ObjectId $expenseObjectId, string $payerIdStr = ''): void
    {
        if (!$expenseObjectId) {
            return;
        }

        $expense = Expense::whereIn('_id', [$expenseObjectId, (string) $expenseObjectId])
            ->where('is_active', true)
            ->first();

        if (!$expense) {
            return;
        }

        $paidBy = $this->idToString($expense->paid_by);
        $splits = (array) ($expense->splits ?? []);

        if (empty($splits)) {
            Expense::where('_id', $expense->_id)->update(['is_settled' => true]);
            return;
        }

        // Get all payer_ids who already have a COMPLETED settlement for this expense
        $settledPayerIds = Settlement::where('is_active', true)
            ->where('status', 'COMPLETED')
            ->whereIn('expense_id', [$expenseObjectId, (string) $expenseObjectId])
            ->get(['payer_id'])
            ->map(fn($st) => $this->idToString($st->payer_id))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($payerIdStr !== '' && !in_array($payerIdStr, $settledPayerIds, true)) {
            $settledPayerIds[] = $payerIdStr;
        }

        $nowIso = now()->toISOString();
        $allDebtorsSettled = true;
        $updatedSplits = [];

        foreach ($splits as $split) {
            $sid = $this->idToString($split['_id'] ?? '');
            $uid = $this->idToString($split['user_id'] ?? '');
            $amount = round((float) ($split['amount'] ?? 0), 2);
            $isSettled = (bool) ($split['is_settled'] ?? false);
            $settledAt = $split['settled_at'] ?? null;

            $isPayerSelf = ($uid !== '' && $uid === $paidBy);
            $isInSettledList = ($uid !== '' && in_array($uid, $settledPayerIds, true));

            if ($isPayerSelf || $amount <= 0 || $isInSettledList) {
                $isSettled = true;
                $settledAt = $settledAt ?? $nowIso;
            } else {
                $allDebtorsSettled = false;
            }

            $updatedSplits[] = [
                '_id'        => Expense::toBsonId($sid) ?? new ObjectId(),
                'user_id'    => Expense::toBsonId($uid),
                'amount'     => $amount,
                'is_settled' => $isSettled,
                'settled_at' => $settledAt,
            ];
        }

        Expense::where('_id', $expense->_id)->update([
            'is_settled' => $allDebtorsSettled,
            'splits'     => $updatedSplits,
        ]);
    }
}
