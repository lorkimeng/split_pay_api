<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Exception\Exception as MongoDriverException;
use Throwable;

class UserController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        try {
            $matchStage = [
                'is_active' => true,
            ];

            if ($request->boolean('exclude_me') && $request->user()) {
                $currentUserId = new ObjectId((string) $request->user()->_id);
                $matchStage['_id'] = ['$ne' => $currentUserId];
            }

            if ($request->filled('search')) {
                $keyword = preg_quote(trim($request->input('search')), '/');
                $matchStage['$or'] = [
                    ['username' => ['$regex' => $keyword, '$options' => 'i']],
                    ['email'    => ['$regex' => $keyword, '$options' => 'i']],
                    ['contact'  => ['$regex' => $keyword, '$options' => 'i']],
                ];
            }

            $limit = max(1, min(200, (int) ($request->limit ?? 100)));

            $rawUsers = User::raw(function ($collection) use ($matchStage, $limit) {
                return $collection->aggregate([
                    ['$match' => $matchStage],
                    ['$sort'  => ['username' => 1]],
                    ['$limit' => $limit],
                    [
                        '$project' => [
                            '_id'        => 0,
                            'id'         => ['$toString' => '$_id'],
                            'username'   => 1,
                            'email'      => 1,
                            'contact'    => 1,
                            'avatar_url' => 1,
                        ],
                    ],
                ]);
            });

            $users = json_decode(json_encode(iterator_to_array($rawUsers)), true);

            return response()->json([
                'status'  => true,
                'message' => 'ទាញយកបញ្ជីអ្នកប្រើប្រាស់បានជោគជ័យ',
                'data'    => $users,
            ], 200);
        } catch (MongoDriverException $e) {
            Log::error('MongoDB Error in UserController@index: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានបញ្ហាក្នុងការតភ្ជាប់ទៅកាន់មូលដ្ឋានទិន្នន័យ (Database Error)។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        } catch (Throwable $e) {
            Log::error('Error in UserController@index: ' . $e->getMessage());

            return response()->json([
                'status'  => false,
                'message' => 'មានកំហុសប្រព័ន្ធកើតឡើងក្នុងការទាញយកបញ្ជីអ្នកប្រើប្រាស់។',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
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
    public function destroy(string $id)
    {
        //
    }
}
