<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Group;
use App\Models\Settlement;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Exception\Exception as MongoDriverException;
use Throwable;

class DashboardController extends Controller
{
    /**
     * Get dashboard data for current month
     */
    public function index(Request $request)
    {
        try {
            $user      = $request->user();
            $userIdStr = (string) $user->_id;
            $userObjId = new ObjectId($userIdStr);

            // Set date range for current month
            $now        = Carbon::now('Asia/Phnom_Penh');
            $monthStart = $now->copy()->startOfMonth()->startOfDay();
            $monthEnd   = $now->copy()->endOfMonth()->endOfDay();

            $startUtc = new UTCDateTime($monthStart->copy()->utc()->getTimestampMs());
            $endUtc   = new UTCDateTime($monthEnd->copy()->utc()->getTimestampMs());

            $khMonths = [
                1 => 'មករា', 2 => 'កុម្ភៈ', 3 => 'មីនា', 4 => 'មេសា',
                5 => 'ឧសភា', 6 => 'មិថុនា', 7 => 'កក្កដា', 8 => 'សីហា',
                9 => 'កញ្ញា', 10 => 'តុលា', 11 => 'វិច្ឆិកា', 12 => 'ធ្នូ',
            ];
            $currentMonthLabel = 'ខែ' . $khMonths[(int) $now->format('n')] . ' ឆ្នាំ ' . $this->toKhmerDigits($now->format('Y'));

            // 1. Calculate total groups (created vs joined)
            $allUserGroups = Group::where('is_active', true)
                ->where(function ($q) use ($userObjId, $userIdStr) {
                    $q->whereIn('created_by', [$userObjId, $userIdStr])
                      ->orWhereIn('members.user_id', [$userObjId, $userIdStr]);
                })
                ->orderBy('updated_at', 'desc')
                ->orderBy('created_at', 'desc')
                ->get();

            $totalGroups   = $allUserGroups->count();
            $createdGroups = 0;
            foreach ($allUserGroups as $grp) {
                $creatorId = is_array($grp->created_by)
                    ? ($grp->created_by['$oid'] ?? '')
                    : (string) ($grp->created_by ?? '');
                if ($creatorId === $userIdStr) {
                    $createdGroups++;
                }
            }
            $joinedGroups = max(0, $totalGroups - $createdGroups);

            // 2. Calculate total consumed this month (KHR)
            $totalConsumed = $this->calculateMonthlyConsumed($userObjId, $userIdStr, $startUtc, $endUtc);

            // 3. Calculate owed to me and I owe this month
            [$totalOwedToMe, $totalIOwe] = $this->calculateMonthlyDebtSummary($userObjId, $userIdStr, $startUtc, $endUtc);

            // 4. Fetch recent expenses (last 5)
            $recentExpenses = $this->fetchRecentExpenses($userObjId, $userIdStr);

            // 5. Fetch top groups (last 5) and calculate balance in each group
            $topGroups = $this->buildTopGroupsSummary($allUserGroups->take(5), $userObjId, $userIdStr);

            return response()->json([
                'status'  => true,
                'message' => 'ទាញយកទិន្នន័យ Dashboard បានជោគជ័យ',
                'data'    => [
                    'current_month_label' => $currentMonthLabel,
                    'stats'               => [
                        'total_groups'     => $totalGroups,
                        'created_groups'   => $createdGroups,
                        'joined_groups'    => $joinedGroups,
                        'total_consumed'   => round($totalConsumed, 2),
                        'total_owed_to_me' => round($totalOwedToMe, 2),
                        'total_i_owe'      => round($totalIOwe, 2),
                    ],
                    'recent_expenses' => $recentExpenses,
                    'top_groups'      => $topGroups,
                ],
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in DashboardController@index: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in DashboardController@index: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការទាញយកទិន្នន័យ Dashboard។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Calculate total consumed this month (KHR)
     */
    protected function calculateMonthlyConsumed(ObjectId $userObjId, string $userIdStr, UTCDateTime $startUtc, UTCDateTime $endUtc): float
    {
        $cursor = Expense::raw(function ($collection) use ($userObjId, $userIdStr, $startUtc, $endUtc) {
            return $collection->aggregate([
                [
                    '$match' => [
                        'is_active'      => true,
                        'splits.user_id' => ['$in' => [$userObjId, $userIdStr]],
                        'paid_at'        => [
                            '$gte' => $startUtc,
                            '$lte' => $endUtc,
                        ],
                    ],
                ],
                ['$unwind' => '$splits'],
                [
                    '$match' => [
                        'splits.user_id' => ['$in' => [$userObjId, $userIdStr]],
                    ],
                ],
                [
                    '$addFields' => [
                        'exp_currency' => ['$toUpper' => ['$ifNull' => ['$currency', 'KHR']]],
                        'fx_rate'      => [
                            '$cond' => [
                                'if'   => ['$gt' => [['$toDouble' => ['$ifNull' => ['$rate', 0]]], 0]],
                                'then' => ['$toDouble' => '$rate'],
                                'else' => 4100.0,
                            ],
                        ],
                        'raw_share' => ['$toDouble' => ['$ifNull' => ['$splits.amount', 0]]],
                    ],
                ],
                [
                    '$group' => [
                        '_id'   => null,
                        'total' => [
                            '$sum' => [
                                '$cond' => [
                                    'if'   => ['$eq' => ['$exp_currency', 'KHR']],
                                    'then' => '$raw_share',
                                    'else' => ['$multiply' => ['$raw_share', '$fx_rate']],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
        });

        $res = json_decode(json_encode(iterator_to_array($cursor)), true);
        return (float) ($res[0]['total'] ?? 0);
    }

    /**
     * Calculate owed-to-me and i-owe summaries for current month
     */
    protected function calculateMonthlyDebtSummary(ObjectId $userObjId, string $userIdStr, UTCDateTime $startUtc, UTCDateTime $endUtc): array
    {
        $cursor = Expense::raw(function ($collection) use ($userObjId, $userIdStr, $startUtc, $endUtc) {
            return $collection->aggregate([
                // 1. Get expenses in current month that are not split from wallet
                [
                    '$match' => [
                        'is_active' => true,
                        'wallet_id' => null,
                        'paid_at'   => [
                            '$gte' => $startUtc,
                            '$lte' => $endUtc,
                        ],
                        '$or' => [
                            ['paid_by' => ['$in' => [$userObjId, $userIdStr]]],
                            ['splits.user_id' => ['$in' => [$userObjId, $userIdStr]]],
                        ],
                    ],
                ],
                ['$unwind' => '$splits'],
                [
                    '$addFields' => [
                        'payer_str'     => ['$toString' => '$paid_by'],
                        'split_uid_str' => ['$toString' => '$splits.user_id'],
                        'exp_currency'  => ['$toUpper' => ['$ifNull' => ['$currency', 'KHR']]],
                        'fx_rate'       => [
                            '$cond' => [
                                'if'   => ['$gt' => [['$toDouble' => ['$ifNull' => ['$rate', 0]]], 0]],
                                'then' => ['$toDouble' => '$rate'],
                                'else' => 4100.0,
                            ],
                        ],
                        'raw_amt' => ['$toDouble' => ['$ifNull' => ['$splits.amount', 0]]],
                    ],
                ],
                [
                    '$addFields' => [
                        'amt_khr' => [
                            '$cond' => [
                                'if'   => ['$eq' => ['$exp_currency', 'KHR']],
                                'then' => '$raw_amt',
                                'else' => ['$multiply' => ['$raw_amt', '$fx_rate']],
                            ],
                        ],
                    ],
                ],
                [
                    '$project' => [
                        'other_user_id' => [
                            '$cond' => [
                                'if'   => ['$eq' => ['$payer_str', $userIdStr]],
                                'then' => '$split_uid_str',
                                'else' => [
                                    '$cond' => [
                                        'if'   => ['$eq' => ['$split_uid_str', $userIdStr]],
                                        'then' => '$payer_str',
                                        'else' => null,
                                    ],
                                ],
                            ],
                        ],
                        'net' => [
                            '$cond' => [
                                'if'   => ['$eq' => ['$payer_str', $userIdStr]],
                                'then' => '$amt_khr',
                                'else' => [
                                    '$cond' => [
                                        'if'   => ['$eq' => ['$split_uid_str', $userIdStr]],
                                        'then' => ['$multiply' => ['$amt_khr', -1]],
                                        'else' => 0,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    '$match' => [
                        'other_user_id' => ['$ne' => null, '$ne' => $userIdStr],
                        'net'           => ['$ne' => 0],
                    ],
                ],
                // 2. Include completed settlements in current month
                [
                    '$unionWith' => [
                        'coll'     => 'settlements',
                        'pipeline' => [
                            [
                                '$match' => [
                                    'is_active'  => true,
                                    'status'     => 'COMPLETED',
                                    'settled_at' => [
                                        '$gte' => $startUtc,
                                        '$lte' => $endUtc,
                                    ],
                                    '$or' => [
                                        ['payer_id' => ['$in' => [$userObjId, $userIdStr]]],
                                        ['receiver_id' => ['$in' => [$userObjId, $userIdStr]]],
                                    ],
                                ],
                            ],
                            [
                                '$addFields' => [
                                    's_payer_str'    => ['$toString' => '$payer_id'],
                                    's_receiver_str' => ['$toString' => '$receiver_id'],
                                    's_currency'     => ['$toUpper' => ['$ifNull' => ['$currency', 'KHR']]],
                                    's_amount'       => ['$toDouble' => ['$ifNull' => ['$amount', 0]]],
                                ],
                            ],
                            [
                                '$addFields' => [
                                    's_amt_khr' => [
                                        '$cond' => [
                                            'if'   => ['$eq' => ['$s_currency', 'KHR']],
                                            'then' => '$s_amount',
                                            'else' => ['$multiply' => ['$s_amount', 4100.0]],
                                        ],
                                    ],
                                ],
                            ],
                            [
                                '$project' => [
                                    'other_user_id' => [
                                        '$cond' => [
                                            'if'   => ['$eq' => ['$s_payer_str', $userIdStr]],
                                            'then' => '$s_receiver_str',
                                            'else' => '$s_payer_str',
                                        ],
                                    ],
                                    'net' => [
                                        '$cond' => [
                                            'if'   => ['$eq' => ['$s_payer_str', $userIdStr]],
                                            'then' => '$s_amt_khr',
                                            'else' => ['$multiply' => ['$s_amt_khr', -1]],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                // 3. Sum net by other user
                [
                    '$group' => [
                        '_id' => '$other_user_id',
                        'net' => ['$sum' => '$net'],
                    ],
                ],
            ]);
        });

        $rows = json_decode(json_encode(iterator_to_array($cursor)), true);
        $owedToMe = 0.0;
        $iOwe     = 0.0;

        foreach ($rows as $row) {
            $net = round((float) ($row['net'] ?? 0), 2);
            if ($net > 0.01) {
                $owedToMe += $net;
            } elseif ($net < -0.01) {
                $iOwe += abs($net);
            }
        }

        return [$owedToMe, $iOwe];
    }

    /**
     * Fetch recent expenses (last 5)
     */
    protected function fetchRecentExpenses(ObjectId $userObjId, string $userIdStr): array
    {
        $cursor = Expense::raw(function ($collection) use ($userObjId, $userIdStr) {
            return $collection->aggregate([
                [
                    '$match' => [
                        'is_active' => true,
                        '$or'       => [
                            ['paid_by' => ['$in' => [$userObjId, $userIdStr]]],
                            ['splits.user_id' => ['$in' => [$userObjId, $userIdStr]]],
                        ],
                    ],
                ],
                ['$sort' => ['paid_at' => -1, 'created_at' => -1]],
                ['$limit' => 5],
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
                        'from'         => 'users',
                        'localField'   => 'paid_by',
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
                    '$project' => [
                        'id'           => ['$toString' => '$_id'],
                        'description'  => 1,
                        'group_id'     => 1,
                        'group_name'   => '$group_doc.name',
                        'wallet_id'    => 1,
                        'paid_by'      => ['$toString' => '$paid_by'],
                        'payer_name'   => ['$ifNull' => ['$payer_doc.full_name', '$payer_doc.username']],
                        'currency'     => ['$toUpper' => ['$ifNull' => ['$currency', 'KHR']]],
                        'rate'         => ['$toDouble' => ['$ifNull' => ['$rate', 0]]],
                        'total_amount' => ['$toDouble' => ['$ifNull' => ['$total_amount', 0]]],
                        'splits'       => 1,
                        'paid_at'      => 1,
                    ],
                ],
            ]);
        });

        $records = json_decode(json_encode(iterator_to_array($cursor)), true);
        $list    = [];

        foreach ($records as $row) {
            $hasGroup   = !empty($row['group_id']);
            $fromWallet = !empty($row['wallet_id']);
            $splits     = is_array($row['splits'] ?? null) ? $row['splits'] : [];
            $isP2P      = !$hasGroup && count($splits) > 1;

            // Find user's share
            $rawMyShare = 0.0;
            foreach ($splits as $sp) {
                $spUid = is_array($sp['user_id'] ?? null)
                    ? ($sp['user_id']['$oid'] ?? '')
                    : (string) ($sp['user_id'] ?? '');
                if ($spUid === $userIdStr) {
                    $rawMyShare = (float) ($sp['amount'] ?? 0);
                    break;
                }
            }

            $currency = $row['currency'] ?? 'KHR';
            $rate     = (float) ($row['rate'] ?? 0) > 0 ? (float) $row['rate'] : 4100.0;
            $myShareKhr    = $currency === 'KHR' ? $rawMyShare : $rawMyShare * $rate;
            $billTotalKhr  = $currency === 'KHR' ? (float) ($row['total_amount'] ?? 0) : (float) ($row['total_amount'] ?? 0) * $rate;

            $payerStr = (string) ($row['paid_by'] ?? '');
            if ($fromWallet) {
                $paidByLabel = 'កាបូបលុយរួម (Wallet)';
            } elseif ($payerStr === $userIdStr) {
                $paidByLabel = 'ខ្ញុំ (' . ($row['payer_name'] ?? 'Me') . ')';
            } else {
                $paidByLabel = $row['payer_name'] ?? 'សមាជិក';
            }

            $groupName = $hasGroup
                ? ($row['group_name'] ?? 'ចំណាយក្រុម')
                : ($isP2P ? 'ផ្ទាល់ខ្លួន' : 'ផ្ទាល់ខ្លួន');

            $paidAtRaw = $row['paid_at']['$date'] ?? $row['paid_at'] ?? null;
            $paidAtStr = $paidAtRaw
                ? Carbon::parse($paidAtRaw)->setTimezone('Asia/Phnom_Penh')->format('Y-m-d')
                : '';

            $list[] = [
                'id'           => (string) ($row['id'] ?? ''),
                'title'        => (string) ($row['description'] ?? 'ចំណាយ'),
                'group_name'   => $groupName,
                'is_p2p'       => $isP2P,
                'from_wallet'  => $fromWallet,
                'paid_by'      => $paidByLabel,
                'total_amount' => round($billTotalKhr, 2),
                'my_share'     => round($myShareKhr, 2),
                'paid_at'      => $paidAtStr,
            ];
        }

        return $list;
    }

    /**
     * Build top 5 groups summary and calculate user's balance in each group
     */
    protected function buildTopGroupsSummary($groups, ObjectId $userObjId, string $userIdStr): array
    {
        $result = [];

        foreach ($groups as $grp) {
            $gidStr = (string) $grp->_id;
            $gidObj = new ObjectId($gidStr);

            $creatorId = is_array($grp->created_by)
                ? ($grp->created_by['$oid'] ?? '')
                : (string) ($grp->created_by ?? '');

            $members = is_array($grp->members) ? $grp->members : [];
            $membersCount = count($members) > 0 ? count($members) : 1;

            // Calculate user's balance in this group (sum of expenses - sum of payments)
            $myBalance = $this->calculateGroupNetBalance($gidObj, $gidStr, $userObjId, $userIdStr);

            $result[] = [
                'id'            => $gidStr,
                'name'          => $grp->name,
                'members_count' => $membersCount,
                'is_creator'    => $creatorId === $userIdStr,
                'my_balance'    => round($myBalance, 2),
            ];
        }

        return $result;
    }

    /**
     * Calculate user's net balance in a specific group (in KHR)
     */
    protected function calculateGroupNetBalance(ObjectId $gidObj, string $gidStr, ObjectId $userObjId, string $userIdStr): float
    {
        $cursor = Expense::raw(function ($collection) use ($gidObj, $gidStr, $userObjId, $userIdStr) {
            return $collection->aggregate([
                [
                    '$match' => [
                        'is_active' => true,
                        'wallet_id' => null,
                        'group_id'  => ['$in' => [$gidObj, $gidStr]],
                        '$or'       => [
                            ['paid_by' => ['$in' => [$userObjId, $userIdStr]]],
                            ['splits.user_id' => ['$in' => [$userObjId, $userIdStr]]],
                        ],
                    ],
                ],
                ['$unwind' => '$splits'],
                [
                    '$addFields' => [
                        'payer_str'     => ['$toString' => '$paid_by'],
                        'split_uid_str' => ['$toString' => '$splits.user_id'],
                        'exp_currency'  => ['$toUpper' => ['$ifNull' => ['$currency', 'KHR']]],
                        'fx_rate'       => [
                            '$cond' => [
                                'if'   => ['$gt' => [['$toDouble' => ['$ifNull' => ['$rate', 0]]], 0]],
                                'then' => ['$toDouble' => '$rate'],
                                'else' => 4100.0,
                            ],
                        ],
                        'raw_amt' => ['$toDouble' => ['$ifNull' => ['$splits.amount', 0]]],
                    ],
                ],
                [
                    '$addFields' => [
                        'amt_khr' => [
                            '$cond' => [
                                'if'   => ['$eq' => ['$exp_currency', 'KHR']],
                                'then' => '$raw_amt',
                                'else' => ['$multiply' => ['$raw_amt', '$fx_rate']],
                            ],
                        ],
                    ],
                ],
                [
                    '$project' => [
                        'net' => [
                            '$cond' => [
                                'if'   => [
                                    '$and' => [
                                        ['$eq' => ['$payer_str', $userIdStr]],
                                        ['$ne' => ['$split_uid_str', $userIdStr]],
                                    ],
                                ],
                                'then' => '$amt_khr',
                                'else' => [
                                    '$cond' => [
                                        'if'   => [
                                            '$and' => [
                                                ['$eq' => ['$split_uid_str', $userIdStr]],
                                                ['$ne' => ['$payer_str', $userIdStr]],
                                            ],
                                        ],
                                        'then' => ['$multiply' => ['$amt_khr', -1]],
                                        'else' => 0,
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    '$unionWith' => [
                        'coll'     => 'settlements',
                        'pipeline' => [
                            [
                                '$match' => [
                                    'is_active' => true,
                                    'status'    => 'COMPLETED',
                                    'group_id'  => ['$in' => [$gidObj, $gidStr]],
                                    '$or'       => [
                                        ['payer_id' => ['$in' => [$userObjId, $userIdStr]]],
                                        ['receiver_id' => ['$in' => [$userObjId, $userIdStr]]],
                                    ],
                                ],
                            ],
                            [
                                '$addFields' => [
                                    's_payer_str'    => ['$toString' => '$payer_id'],
                                    's_receiver_str' => ['$toString' => '$receiver_id'],
                                    's_currency'     => ['$toUpper' => ['$ifNull' => ['$currency', 'KHR']]],
                                    's_amount'       => ['$toDouble' => ['$ifNull' => ['$amount', 0]]],
                                ],
                            ],
                            [
                                '$addFields' => [
                                    's_amt_khr' => [
                                        '$cond' => [
                                            'if'   => ['$eq' => ['$s_currency', 'KHR']],
                                            'then' => '$s_amount',
                                            'else' => ['$multiply' => ['$s_amount', 4100.0]],
                                        ],
                                    ],
                                ],
                            ],
                            [
                                '$project' => [
                                    'net' => [
                                        '$cond' => [
                                            'if'   => ['$eq' => ['$s_payer_str', $userIdStr]],
                                            'then' => '$s_amt_khr',
                                            'else' => ['$multiply' => ['$s_amt_khr', -1]],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                [
                    '$group' => [
                        '_id'     => null,
                        'balance' => ['$sum' => '$net'],
                    ],
                ],
            ]);
        });

        $res = json_decode(json_encode(iterator_to_array($cursor)), true);
        return (float) ($res[0]['balance'] ?? 0);
    }

    protected function toKhmerDigits(string $value): string
    {
        return strtr($value, [
            '0' => '០', '1' => '១', '2' => '២', '3' => '៣', '4' => '៤',
            '5' => '៥', '6' => '៦', '7' => '៧', '8' => '៨', '9' => '៩',
        ]);
    }
}
