<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Expense;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Exception\Exception as MongoDriverException;
use Throwable;

class ReportController extends Controller
{
    /**
     * Get summary report (daily / weekly / monthly)
     */
    public function summary(Request $request)
    {
        try {
            $validated = $request->validate([
                'period'   => ['nullable', 'string', 'in:daily,weekly,monthly'],
                'date'     => ['nullable', 'date'],
                'currency' => ['nullable', 'string', 'in:KHR,USD'],
            ]);

            $period         = $validated['period'] ?? 'monthly';
            $baseDate       = !empty($validated['date'])
                ? Carbon::parse($validated['date'], 'Asia/Phnom_Penh')
                : Carbon::now('Asia/Phnom_Penh');
            $targetCurrency = strtoupper($validated['currency'] ?? 'KHR');

            $userIdStr = (string) $request->user()->_id;
            $userObjId = new ObjectId($userIdStr);

            // 1. Set date range, Khmer title text, and chart labels
            [$startDate, $endDate, $labelText, $chartLabels] = $this->resolvePeriodRange($period, $baseDate);

            $startUtc = new UTCDateTime($startDate->copy()->utc()->getTimestampMs());
            $endUtc   = new UTCDateTime($endDate->copy()->utc()->getTimestampMs());

            // 2. MongoDB Aggregation calculate user's expense share
            $rawResults = Expense::raw(function ($collection) use ($userIdStr, $userObjId, $startUtc, $endUtc, $targetCurrency) {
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
                    // Get group information (if group_id exists)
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
                    // Split splits to get only user's share
                    [
                        '$addFields' => [
                            'splits_count' => [
                                '$cond' => [
                                    'if'   => ['$isArray' => '$splits'],
                                    'then' => ['$size' => '$splits'],
                                    'else' => 1,
                                ],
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
                            'raw_my_share'   => ['$toDouble' => ['$ifNull' => ['$splits.amount', 0]]],
                            'raw_bill_total' => ['$toDouble' => ['$ifNull' => ['$total_amount', 0]]],
                        ],
                    ],
                    [
                        '$project' => [
                            'group_id'     => 1,
                            'group_name'   => '$group_doc.name',
                            'wallet_id'    => 1,
                            'paid_at'      => 1,
                            'splits_count' => 1,
                            'scope'        => [
                                '$cond' => [
                                    'if'   => ['$ifNull' => ['$group_id', false]],
                                    'then' => 'group',
                                    'else' => 'personal',
                                ],
                            ],
                            'my_share' => $this->buildCurrencyConversionExpr('raw_my_share', $targetCurrency),
                            'bill_total' => $this->buildCurrencyConversionExpr('raw_bill_total', $targetCurrency),
                        ],
                    ],
                ]);
            });

            $records = json_decode(json_encode(iterator_to_array($rawResults)), true);

            // 3. Organize chart series and sum by type/group
            $seriesCount    = count($chartLabels);
            $groupSeries    = array_fill(0, $seriesCount, 0.0);
            $personalSeries = array_fill(0, $seriesCount, 0.0);
            $categoryMap    = [];

            foreach ($records as $row) {
                $scope      = $row['scope'] ?? 'personal';
                $myShare    = round((float) ($row['my_share'] ?? 0), 2);
                $billTotal  = round((float) ($row['bill_total'] ?? 0), 2);
                $hasWallet  = !empty($row['wallet_id']);
                $walletUsed = $hasWallet ? $myShare : 0.0;

                // Calculate chart bucket index by paid_at
                $paidAtRaw = $row['paid_at']['$date'] ?? $row['paid_at'] ?? null;
                if ($paidAtRaw) {
                    $paidAtCarbon = Carbon::parse($paidAtRaw)->setTimezone('Asia/Phnom_Penh');
                    $bucketIndex  = $this->resolveChartBucketIndex($period, $paidAtCarbon, $startDate, $seriesCount);

                    if ($scope === 'group') {
                        $groupSeries[$bucketIndex] = round($groupSeries[$bucketIndex] + $myShare, 2);
                    } else {
                        $personalSeries[$bucketIndex] = round($personalSeries[$bucketIndex] + $myShare, 2);
                    }
                }

                // Organize category names (Group or Personal)
                if ($scope === 'group') {
                    $gid     = is_array($row['group_id']) ? ($row['group_id']['$oid'] ?? 'group') : (string) $row['group_id'];
                    $catKey  = 'group_' . $gid;
                    $catName = $row['group_name'] ?? 'ចំណាយក្រុម';
                } else {
                    $isP2P   = ((int) ($row['splits_count'] ?? 1)) > 1;
                    $catKey  = $isP2P ? 'personal_p2p' : 'personal_solo';
                    $catName = $isP2P ? 'ផ្ទាល់ខ្លួន' : 'ផ្ទាល់ខ្លួន';
                }

                if (!isset($categoryMap[$catKey])) {
                    $categoryMap[$catKey] = [
                        'name'        => $catName,
                        'scope'       => $scope,
                        'count'       => 0,
                        'my_share'    => 0.0,
                        'bill_total'  => 0.0,
                        'wallet_used' => 0.0,
                    ];
                }

                $categoryMap[$catKey]['count']       += 1;
                $categoryMap[$catKey]['my_share']     = round($categoryMap[$catKey]['my_share'] + $myShare, 2);
                $categoryMap[$catKey]['bill_total']   = round($categoryMap[$catKey]['bill_total'] + $billTotal, 2);
                $categoryMap[$catKey]['wallet_used']  = round($categoryMap[$catKey]['wallet_used'] + $walletUsed, 2);
            }

            $categories = array_values($categoryMap);
            usort($categories, fn ($a, $b) => $b['my_share'] <=> $a['my_share']);

            return response()->json([
                'status'  => true,
                'message' => 'ទាញយករបាយការណ៍សង្ខេបបានជោគជ័យ',
                'data'    => [
                    'period'         => $period,
                    'currency'       => $targetCurrency,
                    'labelText'      => $labelText,
                    'chartLabels'    => $chartLabels,
                    'groupSeries'    => $groupSeries,
                    'personalSeries' => $personalSeries,
                    'categories'     => $categories,
                ],
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'ប៉ារ៉ាម៉ែត្ររបាយការណ៍មិនត្រឹមត្រូវទេ។',
                'errors'  => $e->errors(),
            ], 422);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in ReportController@summary: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in ReportController@summary: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការបង្កើតរបាយការណ៍សង្ខេប។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Get detail report (daily / weekly / monthly)
     */
    public function detail(Request $request)
    {
        try {
            $validated = $request->validate([
                'period'   => ['nullable', 'string', 'in:daily,weekly,monthly'],
                'date'     => ['nullable', 'date'],
                'scope'    => ['nullable', 'string', 'in:all,group,personal'],
                'group_id' => ['nullable', 'string'],
                'search'   => ['nullable', 'string', 'max:120'],
                'currency' => ['nullable', 'string', 'in:KHR,USD'],
            ]);

            $period         = $validated['period'] ?? 'monthly';
            $baseDate       = !empty($validated['date'])
                ? Carbon::parse($validated['date'], 'Asia/Phnom_Penh')
                : Carbon::now('Asia/Phnom_Penh');
            $scope          = $validated['scope'] ?? 'all';
            $groupIdFilter  = $validated['group_id'] ?? 'all';
            $search         = trim((string) ($validated['search'] ?? ''));
            $targetCurrency = strtoupper($validated['currency'] ?? 'KHR');

            $userIdStr = (string) $request->user()->_id;
            $userObjId = new ObjectId($userIdStr);

            [$startDate, $endDate, $labelText] = $this->resolvePeriodRange($period, $baseDate);
            $startUtc = new UTCDateTime($startDate->copy()->utc()->getTimestampMs());
            $endUtc   = new UTCDateTime($endDate->copy()->utc()->getTimestampMs());

            // construct match stage
            $matchStage = [
                'is_active'      => true,
                'splits.user_id' => ['$in' => [$userObjId, $userIdStr]],
                'paid_at'        => [
                    '$gte' => $startUtc,
                    '$lte' => $endUtc,
                ],
            ];

            if ($scope === 'personal') {
                $matchStage['group_id'] = null;
            } elseif ($scope === 'group') {
                if ($groupIdFilter !== 'all' && preg_match('/^[a-f\d]{24}$/i', $groupIdFilter)) {
                    $matchStage['group_id'] = ['$in' => [new ObjectId($groupIdFilter), $groupIdFilter]];
                } else {
                    $matchStage['group_id'] = ['$ne' => null];
                }
            }

            // 1. Get detailed transactions with lookup to groups and users (paid_by)
            $rawTransactions = Expense::raw(function ($collection) use ($matchStage, $userIdStr, $userObjId, $targetCurrency) {
                return $collection->aggregate([
                    ['$match' => $matchStage],
                    ['$sort' => ['paid_at' => -1, 'created_at' => -1]],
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
                    // Count splits before $unwind
                    [
                        '$addFields' => [
                            'splits_count' => [
                                '$cond' => [
                                    'if'   => ['$isArray' => '$splits'],
                                    'then' => ['$size' => '$splits'],
                                    'else' => 1,
                                ],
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
                            'raw_my_share'   => ['$toDouble' => ['$ifNull' => ['$splits.amount', 0]]],
                            'raw_bill_total' => ['$toDouble' => ['$ifNull' => ['$total_amount', 0]]],
                        ],
                    ],
                    [
                        '$project' => [
                            'id'           => ['$toString' => '$_id'],
                            'description'  => 1,
                            'group_id'     => [
                                '$cond' => [
                                    'if'   => ['$ifNull' => ['$group_id', false]],
                                    'then' => ['$toString' => '$group_id'],
                                    'else' => null,
                                ],
                            ],
                            'group_name'   => '$group_doc.name',
                            'wallet_id'    => 1,
                            'paid_by'      => 1,
                            'payer_name'   => ['$ifNull' => ['$payer_doc.username', '$payer_doc.name']],
                            'paid_at'      => 1,
                            'splits_count' => 1,
                            'my_share'     => $this->buildCurrencyConversionExpr('raw_my_share', $targetCurrency),
                            'total_amount' => $this->buildCurrencyConversionExpr('raw_bill_total', $targetCurrency),
                        ],
                    ],
                ]);
            });

            $records = json_decode(json_encode(iterator_to_array($rawTransactions)), true);

            $transactions = [];
            foreach ($records as $row) {
                $rawId = $row['id'] ?? $row['_id'] ?? '';
                $idStr = is_array($rawId) ? ($rawId['$oid'] ?? '') : (string) $rawId;

                $hasGroup = !empty($row['group_id']);
                $gidStr   = $hasGroup
                    ? (is_array($row['group_id']) ? ($row['group_id']['$oid'] ?? '') : (string) $row['group_id'])
                    : null;

                $isP2P     = !$hasGroup && ((int) ($row['splits_count'] ?? 1)) > 1;
                $groupName = $hasGroup
                    ? ($row['group_name'] ?? 'ចំណាយក្រុម')
                    : ($isP2P ? 'ផ្ទាល់ខ្លួន' : 'ផ្ទាល់ខ្លួន (Solo)');

                $fromWallet = !empty($row['wallet_id']);
                $paidByText = $fromWallet
                    ? 'Wallet'
                    : ($row['payer_name'] ?? 'សមាជិក');

                $paidAtRaw = $row['paid_at']['$date'] ?? $row['paid_at'] ?? null;
                $paidAtStr = $paidAtRaw
                    ? Carbon::parse($paidAtRaw)->setTimezone('Asia/Phnom_Penh')->format('Y-m-d')
                    : '';

                $title = (string) ($row['description'] ?? 'ចំណាយ');

                // Filter by search keyword
                if ($search !== '') {
                    $q = mb_strtolower($search, 'UTF-8');
                    $matchTitle = mb_stripos($title, $q, 0, 'UTF-8') !== false;
                    $matchGroup = mb_stripos($groupName, $q, 0, 'UTF-8') !== false;
                    $matchPayer = mb_stripos($paidByText, $q, 0, 'UTF-8') !== false;
                    if (!$matchTitle && !$matchGroup && !$matchPayer) {
                        continue;
                    }
                }

                $transactions[] = [
                    'id'           => $idStr,
                    'title'        => $title,
                    'scope'        => $hasGroup ? 'group' : 'personal',
                    'group_id'     => $gidStr,
                    'group_name'   => $groupName,
                    'paid_by'      => $paidByText,
                    'from_wallet'  => $fromWallet,
                    'my_share'     => round((float) ($row['my_share'] ?? 0), 2),
                    'total_amount' => round((float) ($row['total_amount'] ?? 0), 2),
                    'paid_at'      => $paidAtStr,
                ];
            }

            // 2. Get list of groups where User is a member for Dropdown Filter
            $groups = \App\Models\Group::where('is_active', true)
                ->where(function ($q) use ($userObjId, $userIdStr) {
                    $q->whereIn('created_by', [$userObjId, $userIdStr])
                      ->orWhereIn('members.user_id', [$userObjId, $userIdStr]);
                })
                ->get(['_id', 'name'])
                ->map(fn ($g) => [
                    'id'   => (string) $g->_id,
                    'name' => $g->name,
                ])
                ->values()
                ->all();

            return response()->json([
                'status'  => true,
                'message' => 'ទាញយករបាយការណ៍លម្អិតបានជោគជ័យ',
                'data'    => [
                    'period'       => $period,
                    'currency'     => $targetCurrency,
                    'labelText'    => $labelText,
                    'groups'       => $groups,
                    'transactions' => $transactions,
                ],
            ], 200);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => false,
                'message' => 'ប៉ារ៉ាម៉ែត្ររបាយការណ៍លម្អិតមិនត្រឹមត្រូវទេ។',
                'errors'  => $e->errors(),
            ], 422);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in ReportController@detail: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in ReportController@detail: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការបង្កើតរបាយការណ៍លម្អិត។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Set date range, Khmer title text, and chart labels
     */
    protected function resolvePeriodRange(string $period, Carbon $baseDate): array
    {
        $khMonths = [
            1 => 'មករា', 2 => 'កុម្ភៈ', 3 => 'មីនា', 4 => 'មេសា',
            5 => 'ឧសភា', 6 => 'មិថុនា', 7 => 'កក្កដា', 8 => 'សីហា',
            9 => 'កញ្ញា', 10 => 'តុលា', 11 => 'វិច្ឆិកា', 12 => 'ធ្នូ',
        ];

        if ($period === 'daily') {
            $start = $baseDate->copy()->startOfDay();
            $end   = $baseDate->copy()->endOfDay();
            $label = sprintf(
                'ប្រចាំថ្ងៃទី %s ខែ%s ឆ្នាំ %s',
                $this->toKhmerDigits($baseDate->format('d')),
                $khMonths[(int) $baseDate->format('n')],
                $this->toKhmerDigits($baseDate->format('Y'))
            );
            $labels = ['ព្រឹក (6-11)', 'ថ្ងៃត្រង់ (11-14)', 'រសៀល (14-18)', 'យប់ (18-23)'];

            return [$start, $end, $label, $labels];
        }

        if ($period === 'weekly') {
            $start = $baseDate->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
            $end   = $baseDate->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();
            $label = sprintf(
                'ប្រចាំសប្តាហ៍ (%s - %s ខែ%s ឆ្នាំ %s)',
                $this->toKhmerDigits($start->format('d')),
                $this->toKhmerDigits($end->format('d')),
                $khMonths[(int) $end->format('n')],
                $this->toKhmerDigits($end->format('Y'))
            );
            $labels = ['ចន្ទ', 'អង្គារ', 'ពុធ', 'ព្រហស្បតិ៍', 'សុក្រ', 'សៅរ៍', 'អាទិត្យ'];

            return [$start, $end, $label, $labels];
        }

        // Default: monthly
        $start = $baseDate->copy()->startOfMonth()->startOfDay();
        $end   = $baseDate->copy()->endOfMonth()->endOfDay();
        $label = sprintf(
            'ប្រចាំខែ%s ឆ្នាំ %s',
            $khMonths[(int) $baseDate->format('n')],
            $this->toKhmerDigits($baseDate->format('Y'))
        );
        $labels = ['សប្តាហ៍ទី ១', 'សប្តាហ៍ទី ២', 'សប្តាហ៍ទី ៣', 'សប្តាហ៍ទី ៤'];

        return [$start, $end, $label, $labels];
    }

    /**
     * Calculate chart bucket index
     */
    protected function resolveChartBucketIndex(string $period, Carbon $paidAt, Carbon $periodStart, int $maxBuckets): int
    {
        if ($period === 'daily') {
            $hour = (int) $paidAt->format('G');
            if ($hour < 11) return 0;      
            if ($hour < 14) return 1;      
            if ($hour < 18) return 2;      
            return 3;                      
        }

        if ($period === 'weekly') {
            // dayOfWeekIso:
            return max(0, min($maxBuckets - 1, $paidAt->dayOfWeekIso - 1));
        }

        // monthly:
        $weekIdx = (int) floor(($paidAt->day - 1) / 7);
        return max(0, min($maxBuckets - 1, $weekIdx));
    }

    /**
     * Convert Latin digits to Khmer digits
     */
    protected function toKhmerDigits(string $value): string
    {
        return strtr($value, [
            '0' => '០', '1' => '១', '2' => '២', '3' => '៣', '4' => '៤',
            '5' => '៥', '6' => '៦', '7' => '៧', '8' => '៨', '9' => '៩',
        ]);
    }

    /**
     * Convert currency expression for MongoDB
     */
    protected function buildCurrencyConversionExpr(string $fieldName, string $targetCurrency): array
    {
        if ($targetCurrency === 'USD') {
            return [
                '$cond' => [
                    'if'   => ['$eq' => ['$exp_currency', 'USD']],
                    'then' => '$' . $fieldName,
                    'else' => ['$divide' => ['$' . $fieldName, '$fx_rate']],
                ],
            ];
        }

        return [
            '$cond' => [
                'if'   => ['$eq' => ['$exp_currency', 'KHR']],
                'then' => '$' . $fieldName,
                'else' => ['$multiply' => ['$' . $fieldName, '$fx_rate']],
            ],
        ];
    }
}
