<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Eloquent\Casts\ObjectId;
use MongoDB\BSON\ObjectId as BsonObjectId;

class Expense extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'expenses';

    protected $fillable = [
        'group_id',
        'wallet_id',
        'paid_by',
        'description',
        'currency',
        'rate',
        'total_amount',
        'paid_at',
        'is_settled',
        'split_type',  // EQUAL, CUSTOM
        'splits',      // Array: [['user_id' => ObjectId, 'amount' => float]]
        'is_active',
    ];

    protected $attributes = [
        'group_id'   => null,
        'wallet_id'  => null,
        'paid_by'    => null,
        'is_settled' => false,
        'currency'   => 'KHR',
        'rate'       => 0.0,
        'split_type' => 'EQUAL',
        'splits'     => [],
        'is_active'  => true,
    ];

    protected $casts = [
        'group_id'     => ObjectId::class,
        'wallet_id'    => ObjectId::class,
        'paid_by'      => ObjectId::class,
        'rate'         => 'float',
        'total_amount' => 'float',
        'paid_at'      => 'datetime',
        'is_settled'   => 'boolean',
        'is_active'    => 'boolean',
    ];

    /* -----------------------------------------------------------------
     |  Helper: Convert ID to MongoDB BSON ObjectId
     | ----------------------------------------------------------------- */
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
        } elseif (is_object($value) && isset($value->{'$oid'})) {
            $value = $value->{'$oid'};
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        return preg_match('/^[a-f\d]{24}$/i', $str)
            ? new BsonObjectId($str)
            : $str;
    }

    /* -----------------------------------------------------------------
     |  Mutators
     | ----------------------------------------------------------------- */
    public function setGroupIdAttribute($value): void
    {
        $this->attributes['group_id'] = self::toBsonId($value);
    }

    public function setWalletIdAttribute($value): void
    {
        $this->attributes['wallet_id'] = self::toBsonId($value);
    }

    public function setPaidByAttribute($value): void
    {
        $this->attributes['paid_by'] = self::toBsonId($value);
    }

    public function setSplitsAttribute($value): void
    {
        if (!is_array($value)) {
            $this->attributes['splits'] = [];
            return;
        }

        $formatted = array_map(function ($item) {
            return [
                'user_id' => self::toBsonId($item['user_id'] ?? null),
                'amount'  => round((float) ($item['amount'] ?? 0), 2),
            ];
        }, $value);

        $this->attributes['splits'] = array_values($formatted);
    }

    /* -----------------------------------------------------------------
     |  Relationships
     | ----------------------------------------------------------------- */
    public function group()
    {
        return $this->belongsTo(Group::class, 'group_id', '_id');
    }

    public function wallet()
    {
        return $this->belongsTo(Wallet::class, 'wallet_id', '_id');
    }

    public function payer()
    {
        return $this->belongsTo(User::class, 'paid_by', '_id');
    }

    /* -----------------------------------------------------------------
     |  Domain Helpers & Query Scopes
     | ----------------------------------------------------------------- */
    public function isPaidByWallet(): bool
    {
        return !empty($this->wallet_id);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForGroup($query, $groupId)
    {
        return $query->where('group_id', self::toBsonId($groupId));
    }
}
