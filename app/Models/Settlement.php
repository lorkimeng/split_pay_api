<?php

namespace App\Models;

use MongoDB\BSON\ObjectId as BsonObjectId;
use MongoDB\Laravel\Eloquent\Casts\ObjectId;
use MongoDB\Laravel\Eloquent\Model;

class Settlement extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'settlements';

    protected $fillable = [
        'group_id',        // null if personal settlement
        'wallet_id',       // null if normal settlement, has ID if pool refund with wallet
        'expense_id',      // ID of the settled expense
        'payer_id',
        'receiver_id',
        'settled_at',
        'settlement_type', // DEBT_PAYMENT or GROUP_SETTLEMENT
        'amount',
        'currency',
        'status',          // PENDING, COMPLETED, REJECTED
        'is_active',
    ];

    protected $attributes = [
        'group_id'        => null,
        'wallet_id'       => null,
        'expense_id'      => null,
        'settled_at'      => null,
        'settlement_type' => 'DEBT_PAYMENT',
        'status'          => 'PENDING',
        'currency'        => 'KHR',
        'is_active'       => true,
    ];

    protected $casts = [
        'group_id'    => ObjectId::class,
        'wallet_id'   => ObjectId::class,
        'expense_id'  => ObjectId::class,
        'payer_id'    => ObjectId::class,
        'receiver_id' => ObjectId::class,
        'amount'      => 'float',
        'settled_at'  => 'datetime',
        'is_active'   => 'boolean',
    ];

    public static function toBsonId($value): mixed
    {
        if (empty($value)) {
            return null;
        }
        if ($value instanceof BsonObjectId) {
            return $value;
        }
        if (is_array($value) && isset($value['$oid'])) {
            $value = $value['$oid'];
        }
        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }
        return preg_match('/^[a-f\d]{24}$/i', $str)
            ? new BsonObjectId($str)
            : $str;
    }

    public function setGroupIdAttribute($value): void
    {
        $this->attributes['group_id'] = self::toBsonId($value);
    }

    public function setWalletIdAttribute($value): void
    {
        $this->attributes['wallet_id'] = self::toBsonId($value);
    }

    public function setExpenseIdAttribute($value): void
    {
        $this->attributes['expense_id'] = self::toBsonId($value);
    }

    public function setPayerIdAttribute($value): void
    {
        $this->attributes['payer_id'] = self::toBsonId($value);
    }

    public function setReceiverIdAttribute($value): void
    {
        $this->attributes['receiver_id'] = self::toBsonId($value);
    }

    // Relationships
    public function group()
    {
        return $this->belongsTo(Group::class, 'group_id');
    }

    public function wallet()
    {
        return $this->belongsTo(Wallet::class, 'wallet_id');
    }

    public function payer()
    {
        return $this->belongsTo(User::class, 'payer_id');
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'receiver_id');
    }
}
