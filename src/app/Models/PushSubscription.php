<?php

declare(strict_types=1);

namespace CiInbox\App\Models;

/**
 * Push Subscription Model
 *
 * A browser/device on which a user enabled Web Push notifications.
 *
 * @property int $id
 * @property int $user_id
 * @property string $endpoint
 * @property string $endpoint_hash
 * @property string $public_key
 * @property string $auth_token
 * @property string|null $user_agent
 */
class PushSubscription extends BaseModel
{
    protected $table = 'push_subscriptions';

    protected $fillable = [
        'user_id',
        'endpoint',
        'endpoint_hash',
        'public_key',
        'auth_token',
        'user_agent',
        'last_success_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'last_success_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
