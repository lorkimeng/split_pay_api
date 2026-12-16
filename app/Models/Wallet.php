<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Eloquent\Casts\ObjectId;

class Wallet extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'wallets';

    protected $fillable = [
        'group_id',
        'holder_id',
        'created_by',
        'is_enabled',
        'total_deposited',
        'remaining_balance',
        'is_active',
        'deposits', // Array of objects: [['_id' => ObjectId, 'user_id' => ObjectId, 'amount' => 100000]]
    ];
    
    protected $attributes = [
        'is_enabled'        => true,
        'is_active'         => true,
        'total_deposited'   => 0,
        'remaining_balance' => 0,
        'deposits'          => [],
    ];

    protected $casts = [
        'is_enabled'        => 'boolean',
        'is_active'         => 'boolean',
        'total_deposited'   => 'float',
        'remaining_balance' => 'float',
    ];

    /**
     * Check if User is the holder of this wallet
     */
    public function isHolder(mixed $userId): bool
    {
        return (string) $this->holder_id === (string) $userId;
    }

    /**
     * Calculate total amount deposited by each member
     * Return: ['user_id_str' => total_amount]
     */
    public function getMemberContributions(): array
    {
        $totals = [];

        foreach ((array) ($this->deposits ?? []) as $deposit) {
            $uid    = (string) ($deposit['user_id'] ?? '');
            $amount = (float) ($deposit['amount'] ?? 0);

            if ($uid !== '') {
                $totals[$uid] = ($totals[$uid] ?? 0) + $amount;
            }
        }

        return $totals;
    }

    // Relationships
    public function group()
    {
        return $this->belongsTo(Group::class, 'group_id');
    }

    public function holder()
    {
        return $this->belongsTo(User::class, 'holder_id');
    }
}
