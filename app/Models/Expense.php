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
        'created_by',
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
        'created_by' => ObjectId::class,
        'rate'         => 'float',
        'total_amount' => 'float',
        'paid_at'      => 'datetime',
        'is_settled'   => 'boolean',
        'is_active'    => 'boolean',
    ];

    /* -----------------------------------------------------------------
     |  Helper: Convert ID to MongoDB BSON ObjectId
     | ----------------------------------------------------------------- */
    public static function toBsonId($value): ?\MongoDB\BSON\ObjectId
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \MongoDB\BSON\ObjectId) {
            return $value;
        }

        if (is_string($value)) {
            $hex = trim($value);
            return preg_match('/^[a-f0-9]{24}$/i', $hex)
                ? new \MongoDB\BSON\ObjectId($hex)
                : null;
        }

        if (is_array($value) && isset($value['$oid'])) {
            $hex = trim((string) $value['$oid']);
            return preg_match('/^[a-f0-9]{24}$/i', $hex)
                ? new \MongoDB\BSON\ObjectId($hex)
                : null;
        }

        if (is_object($value)) {
            if (method_exists($value, 'getValue')) {
                return self::toBsonId($value->getValue());
            }

            if (isset($value->oid)) {
                return self::toBsonId($value->oid);
            }

            if (method_exists($value, 'jsonSerialize')) {
                return self::toBsonId($value->jsonSerialize());
            }

            $json = json_encode($value);
            if ($json !== false) {
                $decoded = json_decode($json, true);
                if (is_string($decoded) || is_array($decoded)) {
                    return self::toBsonId($decoded);
                }
            }
        }

        return null;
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

    public function setCreatedByAttribute($value): void
    {
        $this->attributes['created_by'] = self::toBsonId($value);
    }

    public function setSplitsAttribute($value): void
    {
        $normalized = [];

        foreach ((array) $value as $split) {
            if (!is_array($split)) {
                continue;
            }

            $splitId = self::toBsonId($split['_id'] ?? null) ?? new ObjectId();
            $userId = self::toBsonId($split['user_id'] ?? null);

            $normalized[] = [
                '_id'        => $splitId,
                'user_id'    => $userId,
                'amount'     => round((float) ($split['amount'] ?? 0), 2),
                'is_settled' => (bool) ($split['is_settled'] ?? false),
                'settled_at' => $split['settled_at'] ?? null,
            ];
        }

        $this->attributes['splits'] = $normalized;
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
