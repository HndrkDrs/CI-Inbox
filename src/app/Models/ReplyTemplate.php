<?php

declare(strict_types=1);

namespace CiInbox\App\Models;

/**
 * Text template (Textbaustein). user_id null = team template.
 */
class ReplyTemplate extends BaseModel
{
    protected $table = 'reply_templates';

    protected $fillable = ['user_id', 'title', 'body', 'created_by', 'updated_by'];

    protected $casts = [
        'user_id' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function isTeam(): bool
    {
        return $this->user_id === null;
    }
}
