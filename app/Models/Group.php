<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Casts\ObjectId;
use MongoDB\Laravel\Eloquent\Model;

class Group extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'groups';

    protected $fillable = [
        'name',
        'description',
        'created_by',
        'members', // Array of objects: [['user_id' => ObjectId, 'role' => 'ADMIN'|'MEMBER']]
        'is_active',
    ];

    protected $attributes = [
        'description' => null,
        'members'     => [],
        'is_active'   => true,
    ];

    protected $casts = [
        'is_active'  => 'boolean',
        'created_by' => ObjectId::class,
    ];

    /**
     * Check if user is admin or creator of the group
     */
    public function isAdmin(mixed $userId): bool
    {
        if ((string) $this->created_by === (string) $userId) {
            return true;
        }

        foreach ((array) ($this->members ?? []) as $member) {
            $mId  = (string) ($member['user_id'] ?? '');
            $role = strtoupper((string) ($member['role'] ?? 'MEMBER'));

            if ($mId === (string) $userId && $role === 'ADMIN') {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if user is member of the group
     */
    public function hasMember(mixed $userId): bool
    {
        if ((string) $this->created_by === (string) $userId) {
            return true;
        }

        foreach ((array) ($this->members ?? []) as $member) {
            if ((string) ($member['user_id'] ?? '') === (string) $userId) {
                return true;
            }
        }

        return false;
    }

    // Relationships
    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function wallet()
    {
        return $this->hasOne(Wallet::class, 'group_id');
    }

    public function expenses()
    {
        return $this->hasMany(Expense::class, 'group_id');
    }

    public function settlements()
    {
        return $this->hasMany(Settlement::class, 'group_id');
    }
}
