<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Eloquent\Casts\ObjectId;

class ActivityLog extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'activity_logs';

    protected $fillable = [
        'group_id',
        'actor_id',
        'target_user_id',
        'expense_id',
        'settlement_id',
        'wallet_id',
        'action_type',  // ADD_EXPENSE, CREATE_SHARE_POOL, DEPOSIT_SHARE, CONFIRM_SETTLEMENT...
        'description',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'group_id' => ObjectId::class,
        'actor_id' => ObjectId::class,
        'target_user_id' => ObjectId::class,
        'expense_id' => ObjectId::class,
        'settlement_id' => ObjectId::class,
        'wallet_id' => ObjectId::class,
    ];
    protected $attributes = [
        'group_id' => null,
        'wallet_id' => null,
        'expense_id' => null,
        'settlement_id' => null,
        'target_user_id' => null,
        'is_active' => true,
    ];

    // Relationships
    public function group()
    {
        return $this->belongsTo(Group::class, 'group_id');
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function targetUser()
    {
        return $this->belongsTo(User::class, 'target_user_id');
    }
    
    public function expense()
    {
        return $this->belongsTo(Expense::class, 'expense_id');
    }
    
    public function settlement()
    {
        return $this->belongsTo(Settlement::class, 'settlement_id');
    }
    
    public function wallet()
    {
        return $this->belongsTo(Wallet::class, 'wallet_id');
    }
}
