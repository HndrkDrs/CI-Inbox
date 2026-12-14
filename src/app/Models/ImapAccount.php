<?php

namespace CiInbox\App\Models;

/**
 * ImapAccount Model
 * 
 * Represents IMAP account configurations.
 */
class ImapAccount extends BaseModel
{
    protected $table = 'imap_accounts';

    protected $fillable = [
        'user_id',
        'email',
        'imap_host',
        'imap_port',
        'imap_username',
        'imap_password_encrypted',
        'imap_encryption',
        'inbox_folder',
        'validate_cert',
        'is_default',
        'is_shared',
        'is_active',
        'last_sync_at',
        'last_error',
        'sync_count',
        'name',
        'smtp_host',
        'smtp_port',
        'smtp_encryption',
        'smtp_username',
        'smtp_password_encrypted',
        'auth_type',
        'oauth_provider',
        'oauth_refresh_token_encrypted',
        'oauth_access_token_encrypted',
        'oauth_expires_at',
        'save_to_sent',
        'sent_folder',
    ];

    protected $hidden = [
        'imap_password_encrypted',
        'smtp_password_encrypted',
        'oauth_refresh_token_encrypted',
        'oauth_access_token_encrypted',
    ];

    protected $casts = [
        'imap_port' => 'integer',
        'is_default' => 'boolean',
        'is_shared' => 'boolean',
        'validate_cert' => 'boolean',
        'is_active' => 'boolean',
        'sync_count' => 'integer',
        'last_sync_at' => 'datetime',
        'smtp_port' => 'integer',
        'save_to_sent' => 'boolean',
        'oauth_expires_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get the user that owns this IMAP account
     */
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Users assigned to this team mailbox (none = visible to everyone)
     */
    public function members()
    {
        return $this->belongsToMany(User::class, 'imap_account_user', 'imap_account_id', 'user_id')->withTimestamps();
    }

    /**
     * Uses OAuth2 (Microsoft 365 / Google) instead of a password
     */
    public function usesOAuth(): bool
    {
        return $this->auth_type === 'oauth';
    }

    /**
     * Label shown in the inbox: name, else the address
     */
    public function label(): string
    {
        return (string) ($this->name ?: $this->email);
    }

    /**
     * Get emails fetched from this account
     */
    public function emails()
    {
        return $this->hasMany(Email::class);
    }
}
