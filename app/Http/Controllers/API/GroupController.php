<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\User;
use App\Models\Expense;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\Exception as MongoDriverException;
use Throwable;

class GroupController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try {
            $userId = new ObjectId((string) $request->user()->_id);

            $andConditions = [
                ['is_active' => true],
                [
                    '$or' => [
                        ['created_by'      => $userId],
                        ['members.user_id' => $userId],
                    ],
                ],
            ];

            // Filter by role (created = groups I created, joined = groups I joined)
            $roleFilter = strtolower(trim((string) $request->input('role', 'all')));
            if ($roleFilter === 'created') {
                $andConditions[] = ['created_by' => $userId];
            } elseif ($roleFilter === 'joined') {
                $andConditions[] = ['created_by' => ['$ne' => $userId]];
            }

            // Search by name or description
            if ($request->filled('search')) {
                $keyword = preg_quote(trim((string) $request->search), '/');
                $andConditions[] = [
                    '$or' => [
                        ['name'        => ['$regex' => $keyword, '$options' => 'i']],
                        ['description' => ['$regex' => $keyword, '$options' => 'i']],
                    ],
                ];
            }

            $matchStage = ['$and' => $andConditions];

            $perPage = max(1, min(100, (int) ($request->per_page ?? 15)));
            $page    = max(1, (int) ($request->page ?? 1));
            $skip    = ($page - 1) * $perPage;

            $rawResult = Group::raw(function ($collection) use ($matchStage, $skip, $perPage, $userId) {
                return $collection->aggregate([
                    ['$match' => $matchStage],
                    ['$sort'  => ['updated_at' => -1, 'created_at' => -1]],

                    [
                        '$facet' => [
                            'metadata' => [['$count' => 'total']],
                            'data'     => [
                                ['$skip'  => $skip],
                                ['$limit' => $perPage],

                                // 1. Lookup creator (ObjectId -> ObjectId)
                                [
                                    '$lookup' => [
                                        'from'         => 'users',
                                        'localField'   => 'created_by',
                                        'foreignField' => '_id',
                                        'as'           => 'creator_doc',
                                    ],
                                ],
                                [
                                    '$unwind' => [
                                        'path'                       => '$creator_doc',
                                        'preserveNullAndEmptyArrays' => true,
                                    ],
                                ],

                                // 2. Lookup all members (ObjectId -> ObjectId)
                                [
                                    '$lookup' => [
                                        'from'         => 'users',
                                        'localField'   => 'members.user_id',
                                        'foreignField' => '_id',
                                        'as'           => 'member_docs',
                                    ],
                                ],

                                // 3. Project the output
                                [
                                    '$project' => [
                                        '_id'           => 0,
                                        'id'            => ['$toString' => '$_id'],
                                        'name'          => 1,
                                        'description'   => 1,
                                        'is_active'     => 1,
                                        'members_count' => [
                                            '$cond' => [
                                                'if'   => ['$isArray' => '$members'],
                                                'then' => ['$size' => '$members'],
                                                'else' => 0,
                                            ],
                                        ],
                                        'created_at' => [
                                            '$cond' => [
                                                'if'   => ['$ifNull' => ['$created_at', false]],
                                                'then' => [
                                                    '$dateToString' => [
                                                        'format' => '%Y-%m-%dT%H:%M:%S.%LZ',
                                                        'date'   => '$created_at',
                                                    ],
                                                ],
                                                'else' => null,
                                            ],
                                        ],
                                        'is_creator' => [
                                            '$eq' => ['$created_by', $userId],
                                        ],
                                        'creator' => [
                                            '$cond' => [
                                                'if'   => ['$ifNull' => ['$creator_doc', false]],
                                                'then' => [
                                                    'id'       => ['$toString' => '$creator_doc._id'],
                                                    'username' => '$creator_doc.username',
                                                    'email'    => '$creator_doc.email',
                                                ],
                                                'else' => null,
                                            ],
                                        ],
                                        'members' => [
                                            '$map' => [
                                                'input' => ['$ifNull' => ['$members', []]],
                                                'as'    => 'm',
                                                'in'    => [
                                                    '$let' => [
                                                        'vars' => [
                                                            'matchedUser' => [
                                                                '$arrayElemAt' => [
                                                                    [
                                                                        '$filter' => [
                                                                            'input' => '$member_docs',
                                                                            'as'    => 'ud',
                                                                            'cond'  => ['$eq' => ['$$ud._id', '$$m.user_id']],
                                                                        ],
                                                                    ],
                                                                    0,
                                                                ],
                                                            ],
                                                        ],
                                                        'in' => [
                                                            'id'       => ['$toString' => '$$m.user_id'],
                                                            'username' => ['$ifNull' => ['$$matchedUser.username', 'Unknown']],
                                                            'email'    => ['$ifNull' => ['$$matchedUser.email', '']],
                                                            'role'     => ['$ifNull' => ['$$m.role', 'MEMBER']],
                                                        ],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]);
            });

            $resultArray = json_decode(json_encode(iterator_to_array($rawResult)), true);
            $total       = (int) ($resultArray[0]['metadata'][0]['total'] ?? 0);
            $items       = $resultArray[0]['data'] ?? [];
            $lastPage    = $total > 0 ? (int) ceil($total / $perPage) : 1;

            return response()->json([
                'status'  => true,
                'message' => 'ទាញយកបញ្ជីក្រុមបានជោគជ័យ',
                'data'    => [
                    'current_page' => $page,
                    'per_page'     => $perPage,
                    'total'        => $total,
                    'last_page'    => $lastPage,
                    'data'         => $items,
                ],
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in GroupController@index: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in GroupController@index: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការទាញយកបញ្ជីក្រុម។',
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
                    'name'              => 'required|string|max:255',
                    'description'       => 'nullable|string|max:500',
                    'members'           => 'nullable|array',
                    'members.*.user_id' => ['required_with:members', 'string', 'regex:/^[a-f\d]{24}$/i'],
                    'members.*.role'    => 'nullable|string|in:ADMIN,MEMBER,admin,member',
                ],
                [
                    'name.required'                   => 'សូមបញ្ចូលឈ្មោះក្រុម (Group Name)។',
                    'name.string'                     => 'ឈ្មោះក្រុមត្រូវតែជាអក្សរ។',
                    'name.max'                        => 'ឈ្មោះក្រុមមិនអាចលើសពី ២៥៥ តួអក្សរបានទេ។',
                    'description.string'              => 'ការពិពណ៌នាត្រូវតែជាអក្សរ។',
                    'description.max'                 => 'ការពិពណ៌នាមិនអាចលើសពី ៥០០ តួអក្សរបានទេ។',
                    'members.array'                   => 'បញ្ជីសមាជិកត្រូវតែជាទម្រង់ Array។',
                    'members.*.user_id.required_with' => 'សូមបញ្ជាក់ user_id របស់សមាជិក។',
                    'members.*.user_id.regex'         => 'លេខសម្គាល់សមាជិក (user_id) មិនត្រឹមត្រូវតាមទម្រង់ ObjectId ទេ។',
                    'members.*.role.in'               => 'តួនាទីសមាជិកត្រូវតែជា ADMIN ឬ MEMBER ប៉ុណ្ណោះ។',
                ]
            );

            if ($validator->fails()) {
                $firstMsg = $validator->errors()->first() ?? 'ទិន្នន័យដែលបានបញ្ចូលមិនត្រឹមត្រូវទេ។';

                return response()->json([
                    'status'  => false,
                    'message' => $firstMsg,
                    'errors'  => $validator->errors(),
                ], 422);
            }

            $creator    = $request->user();
            $creatorStr = (string) $creator->_id;
            $creatorId  = new ObjectId($creatorStr);

            // The creator is automatically ADMIN
            $members = [
                [
                    'user_id' => $creatorId,
                    'role'    => 'ADMIN',
                ],
            ];
            $addedIds = [$creatorStr];

            // Collect ObjectId of other members and validate their existence in users collection
            if ($request->filled('members') && is_array($request->members)) {
                $requestedObjIds = [];
                $roleMap         = [];

                foreach ($request->members as $member) {
                    $mIdStr = (string) ($member['user_id'] ?? '');
                    if ($mIdStr === '' || in_array($mIdStr, $addedIds, true)) {
                        continue;
                    }

                    $addedIds[]        = $mIdStr;
                    $requestedObjIds[] = new ObjectId($mIdStr);
                    $roleMap[$mIdStr]  = strtoupper((string) ($member['role'] ?? 'MEMBER')) === 'ADMIN'
                        ? 'ADMIN'
                        : 'MEMBER';
                }

                if (!empty($requestedObjIds)) {
                    $validUsers = User::whereIn('_id', $requestedObjIds)
                        ->where('is_active', true)
                        ->get(['_id', 'username', 'email']);

                    foreach ($validUsers as $validUser) {
                        $validIdStr = (string) $validUser->_id;
                        $members[]  = [
                            'user_id' => new ObjectId($validIdStr),
                            'role'    => $roleMap[$validIdStr] ?? 'MEMBER',
                        ];
                    }
                }
            }

            $group = Group::create([
                'name'        => trim((string) $request->name),
                'description' => $request->filled('description') ? trim((string) $request->description) : null,
                'created_by'  => $creatorId,
                'members'     => $members,
                'is_active'   => true,
            ]);

            // Format output to be consistent with index()
            $memberObjIds = array_map(fn($m) => $m['user_id'], $members);
            $userDocs     = User::whereIn('_id', $memberObjIds)
                ->get(['_id', 'username', 'email'])
                ->keyBy(fn($u) => (string) $u->_id);

            $formattedMembers = [];
            foreach ($members as $m) {
                $uidStr = (string) $m['user_id'];
                $uDoc   = $userDocs->get($uidStr);

                $formattedMembers[] = [
                    'id'       => $uidStr,
                    'username' => $uDoc->username ?? 'Unknown',
                    'email'    => $uDoc->email ?? '',
                    'role'     => $m['role'],
                ];
            }

            return response()->json([
                'status'  => true,
                'message' => 'បង្កើតក្រុមថ្មីបានដោយជោគជ័យ!',
                'data'    => [
                    'id'            => (string) $group->_id,
                    'name'          => $group->name,
                    'description'   => $group->description,
                    'is_active'     => (bool) $group->is_active,
                    'members_count' => count($formattedMembers),
                    'created_at'    => $group->created_at?->toISOString(),
                    'is_creator'    => true,
                    'creator'       => [
                        'id'       => $creatorStr,
                        'username' => $creator->username ?? '',
                        'email'    => $creator->email ?? '',
                    ],
                    'members'       => $formattedMembers,
                ],
            ], 201);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in GroupController@store: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in GroupController@store: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការបង្កើតក្រុម។',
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
                    'message' => 'លេខសម្គាល់ក្រុមមិនត្រឹមត្រូវ!',
                ], 400);
            }

            $groupId = new ObjectId($id);
            $userId  = new ObjectId((string) $request->user()->_id);

            $rawResult = Group::raw(function ($collection) use ($groupId, $userId) {
                return $collection->aggregate([
                    [
                        '$match' => [
                            '_id'       => $groupId,
                            'is_active' => true,
                            '$or'       => [
                                ['created_by'      => $userId],
                                ['members.user_id' => $userId],
                            ],
                        ],
                    ],
                    [
                        '$lookup' => [
                            'from'         => 'users',
                            'localField'   => 'created_by',
                            'foreignField' => '_id',
                            'as'           => 'creator_doc',
                        ],
                    ],
                    [
                        '$unwind' => [
                            'path'                       => '$creator_doc',
                            'preserveNullAndEmptyArrays' => true,
                        ],
                    ],
                    [
                        '$lookup' => [
                            'from'         => 'users',
                            'localField'   => 'members.user_id',
                            'foreignField' => '_id',
                            'as'           => 'member_docs',
                        ],
                    ],
                    [
                        '$addFields' => [
                            'safe_members' => [
                                '$cond' => [
                                    'if'   => ['$isArray' => '$members'],
                                    'then' => '$members',
                                    'else' => [],
                                ],
                            ],
                        ],
                    ],
                    [
                        '$project' => [
                            '_id'           => 0,
                            'id'            => ['$toString' => '$_id'],
                            'name'          => 1,
                            'description'   => 1,
                            'is_active'     => 1,
                            'members_count' => ['$size' => '$safe_members'],
                            'created_at'    => [
                                '$cond' => [
                                    'if'   => ['$ifNull' => ['$created_at', false]],
                                    'then' => [
                                        '$dateToString' => [
                                            'format' => '%Y-%m-%dT%H:%M:%S.%LZ',
                                            'date'   => '$created_at',
                                        ],
                                    ],
                                    'else' => null,
                                ],
                            ],
                            'is_creator' => [
                                '$eq' => ['$created_by', $userId],
                            ],
                            'creator' => [
                                '$cond' => [
                                    'if'   => ['$ifNull' => ['$creator_doc', false]],
                                    'then' => [
                                        'id'       => ['$toString' => '$creator_doc._id'],
                                        'username' => '$creator_doc.username',
                                        'email'    => '$creator_doc.email',
                                    ],
                                    'else' => null,
                                ],
                            ],
                            'members' => [
                                '$map' => [
                                    'input' => '$safe_members',
                                    'as'    => 'm',
                                    'in'    => [
                                        '$let' => [
                                            'vars' => [
                                                'matchedUser' => [
                                                    '$arrayElemAt' => [
                                                        [
                                                            '$filter' => [
                                                                'input' => '$member_docs',
                                                                'as'    => 'ud',
                                                                'cond'  => ['$eq' => ['$$ud._id', '$$m.user_id']],
                                                            ],
                                                        ],
                                                        0,
                                                    ],
                                                ],
                                            ],
                                            'in' => [
                                                'id'       => ['$toString' => '$$m.user_id'],
                                                'username' => ['$ifNull' => ['$$matchedUser.username', 'Unknown']],
                                                'email'    => ['$ifNull' => ['$$matchedUser.email', '']],
                                                'phone'    => ['$ifNull' => ['$$matchedUser.contact', '']],
                                                'role'     => ['$ifNull' => ['$$m.role', 'MEMBER']],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ]);
            });

            $groupData = json_decode(json_encode(iterator_to_array($rawResult)), true)[0] ?? null;

            if (!$groupData) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញក្រុមនេះ ឬអ្នកមិនមានសិទ្ធិចូលមើលទេ!',
                ], 404);
            }

            // add is_admin and current_user_role for frontend role management
            $currentUserIdStr = (string) $userId;
            $isAdmin          = (bool) ($groupData['is_creator'] ?? false);
            $currentRole      = $isAdmin ? 'ADMIN' : 'MEMBER';

            foreach ($groupData['members'] ?? [] as $m) {
                if (($m['id'] ?? '') === $currentUserIdStr) {
                    $currentRole = strtoupper((string) ($m['role'] ?? 'MEMBER'));
                    if ($currentRole === 'ADMIN') {
                        $isAdmin = true;
                    }
                    break;
                }
            }

            $groupData['is_admin']          = $isAdmin;
            $groupData['current_user_role'] = $currentRole;

            return response()->json([
                'status'  => true,
                'message' => 'ទាញយកព័ត៌មានក្រុមបានជោគជ័យ',
                'data'    => $groupData,
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in GroupController@show: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in GroupController@show: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការទាញយកព័ត៌មានក្រុម។',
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
                    'message' => 'លេខសម្គាល់ក្រុមមិនត្រឹមត្រូវ!',
                ], 400);
            }

            $group = Group::where('_id', new ObjectId($id))
                ->where('is_active', true)
                ->first();

            if (!$group) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញក្រុមនេះទេ ឬក្រុមត្រូវបានលុបរួចហើយ។',
                ], 404);
            }

            $userId = new ObjectId((string) $request->user()->_id);

            // Check permissions: only creator or ADMIN in group can update
            if (!$group->isAdmin($userId)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'មានតែអ្នកបង្កើតក្រុម ឬអ្នកគ្រប់គ្រងក្រុម (Admin) ប៉ុណ្ណោះដែលអាចកែប្រែព័ត៌មានក្រុមបាន។',
                ], 403);
            }

            $validator = Validator::make(
                $request->all(),
                [
                    'name'              => 'sometimes|required|string|max:255',
                    'description'       => 'nullable|string|max:500',
                    'members'           => 'sometimes|array',
                    'members.*.user_id' => ['required_with:members', 'string', 'regex:/^[a-f\d]{24}$/i'],
                    'members.*.role'    => 'nullable|string|in:ADMIN,MEMBER,admin,member',
                ],
                [
                    'name.required'                   => 'សូមបញ្ចូលឈ្មោះក្រុម។',
                    'name.string'                     => 'ឈ្មោះក្រុមត្រូវតែជាអក្សរ។',
                    'name.max'                        => 'ឈ្មោះក្រុមមិនអាចលើសពី ២៥៥ តួអក្សរបានទេ។',
                    'description.string'              => 'ការពិពណ៌នាត្រូវតែជាអក្សរ។',
                    'description.max'                 => 'ការពិពណ៌នាមិនអាចលើសពី ៥០០ តួអក្សរបានទេ។',
                    'members.array'                   => 'បញ្ជីសមាជិកត្រូវតែជាទម្រង់ Array។',
                    'members.*.user_id.required_with' => 'សូមបញ្ជាក់ user_id របស់សមាជិក។',
                    'members.*.user_id.regex'         => 'លេខសម្គាល់សមាជិក (user_id) មិនត្រឹមត្រូវតាមទម្រង់ ObjectId ទេ។',
                    'members.*.role.in'               => 'តួនាទីសមាជិកត្រូវតែជា ADMIN ឬ MEMBER ប៉ុណ្ណោះ។',
                ]
            );

            if ($validator->fails()) {
                $firstMsg = $validator->errors()->first() ?? 'ទិន្នន័យដែលបានបញ្ចូលមិនត្រឹមត្រូវទេ។';

                return response()->json([
                    'status'  => false,
                    'message' => $firstMsg,
                    'errors'  => $validator->errors(),
                ], 422);
            }

            if ($request->has('name')) {
                $group->name = trim((string) $request->name);
            }

            if ($request->has('description')) {
                $group->description = $request->filled('description')
                    ? trim((string) $request->description)
                    : null;
            }

            if ($request->has('members') && is_array($request->members)) {
                $creatorIdStr = (string) $group->created_by;
                $creatorObjId = new ObjectId($creatorIdStr);

                // Keep group creator as ADMIN by default (prevent removal from members list)
                $formattedMembers = [
                    [
                        'user_id' => $creatorObjId,
                        'role'    => 'ADMIN',
                    ],
                ];
                $addedIds        = [$creatorIdStr];
                $requestedObjIds = [];
                $roleMap         = [];

                foreach ($request->members as $member) {
                    $mIdStr = (string) ($member['user_id'] ?? '');
                    if ($mIdStr === '' || in_array($mIdStr, $addedIds, true)) {
                        continue;
                    }

                    $addedIds[]        = $mIdStr;
                    $requestedObjIds[] = new ObjectId($mIdStr);
                    $roleMap[$mIdStr]  = strtoupper((string) ($member['role'] ?? 'MEMBER')) === 'ADMIN'
                        ? 'ADMIN'
                        : 'MEMBER';
                }

                if (!empty($requestedObjIds)) {
                    $validUsers = User::whereIn('_id', $requestedObjIds)
                        ->where('is_active', true)
                        ->get(['_id']);

                    foreach ($validUsers as $validUser) {
                        $validIdStr         = (string) $validUser->_id;
                        $formattedMembers[] = [
                            'user_id' => new ObjectId($validIdStr),
                            'role'    => $roleMap[$validIdStr] ?? 'MEMBER',
                        ];
                    }
                }

                $group->members = $formattedMembers;
            }

            $group->save();

            // Format output to be consistent with index(), store(), and show()
            $creatorIdStr = (string) $group->created_by;
            $memberList   = (array) ($group->members ?? []);
            $lookupIds    = array_values(array_unique(array_merge(
                [$creatorIdStr],
                array_map(fn($m) => (string) $m['user_id'], $memberList)
            )));
            $lookupObjIds = array_map(fn($uid) => new ObjectId($uid), $lookupIds);

            $userDocs = User::whereIn('_id', $lookupObjIds)
                ->get(['_id', 'username', 'email', 'contact'])
                ->keyBy(fn($u) => (string) $u->_id);

            $creatorDoc       = $userDocs->get($creatorIdStr);
            $formattedMembers = [];

            foreach ($memberList as $m) {
                $uidStr = (string) $m['user_id'];
                $uDoc   = $userDocs->get($uidStr);

                $formattedMembers[] = [
                    'id'       => $uidStr,
                    'username' => $uDoc->username ?? 'Unknown',
                    'email'    => $uDoc->email ?? '',
                    'phone'    => $uDoc->contact ?? '',
                    'role'     => strtoupper((string) ($m['role'] ?? 'MEMBER')),
                ];
            }

            return response()->json([
                'status'  => true,
                'message' => 'ទិន្នន័យត្រូវបានកែប្រែ និងរក្សាទុកដោយជោគជ័យ!',
                'data'    => [
                    'id'            => (string) $group->_id,
                    'name'          => $group->name,
                    'description'   => $group->description,
                    'is_active'     => (bool) $group->is_active,
                    'members_count' => count($formattedMembers),
                    'created_at'    => $group->created_at?->toISOString(),
                    'is_creator'    => $creatorIdStr === (string) $userId,
                    'is_admin'      => $group->isAdmin($userId),
                    'creator'       => $creatorDoc ? [
                        'id'       => $creatorIdStr,
                        'username' => $creatorDoc->username ?? '',
                        'email'    => $creatorDoc->email ?? '',
                    ] : null,
                    'members'       => $formattedMembers,
                ],
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in GroupController@update: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in GroupController@update: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការកែប្រែក្រុម។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        try {
            if (!preg_match('/^[a-f\d]{24}$/i', $id)) {
                return response()->json([
                    'status'  => false,
                    'message' => 'លេខសម្គាល់ក្រុមមិនត្រឹមត្រូវ!',
                ], 400);
            }

            $groupId = new ObjectId($id);
            $group   = Group::where('_id', $groupId)
                ->where('is_active', true)
                ->first();

            if (!$group) {
                return response()->json([
                    'status'  => false,
                    'message' => 'រកមិនឃើញក្រុមនេះទេ ឬក្រុមត្រូវបានលុបរួចហើយ។',
                ], 404);
            }

            $userId = new ObjectId((string) $request->user()->_id);

            // Only the group creator can delete the group
            if ((string) $group->created_by !== (string) $userId) {
                return response()->json([
                    'status'  => false,
                    'message' => 'មានតែអ្នកបង្កើតក្រុមប៉ុណ្ណោះដែលអាចលុបក្រុមនេះបាន។',
                ], 403);
            }

            // Check if there are any unsettled expenses in the group
            $hasUnsettledExpenses = Expense::where('group_id', $groupId)
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->where('is_settled', '!=', true)
                        ->orWhereNull('is_settled');
                })
                ->exists();

            if ($hasUnsettledExpenses) {
                return response()->json([
                    'status'  => false,
                    'message' => 'មិនអាចលុបក្រុមនេះបានទេ ព្រោះនៅមានប្រតិបត្តិការចំណាយដែលមិនទាន់បានទូទាត់សងគ្នារួចរាល់!',
                ], 422);
            }

            $group->is_active = false;
            $group->save();

            return response()->json([
                'status'  => true,
                'message' => "ក្រុម '{$group->name}' ត្រូវបានលុបដោយជោគជ័យ!",
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in GroupController@destroy: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in GroupController@destroy: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការលុបក្រុម។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }
}
