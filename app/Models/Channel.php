<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Channel extends Model
{
    use HasFactory;
    protected $hidden = [
        'access_token',
        'page_access_token',
        'refresh_token',
    ];

    protected $fillable = [
        'user_id',
        'business_id',
        'default_ecommerce_connection_id',
        'type',
        'page_id',
        'page_name',
        'page_access_token',
        'instagram_account_id',
        'store_id',
        'store_name',
        'access_token',
        'refresh_token',
        'status',
        'connected_at',
        'token_expires_at',
        'metadata',
        'ai_enabled',
        'auto_order_confirmation_enabled',
        'last_event_at',
        'last_sync_at',
        'last_error_at',
        'last_error_code',
    ];

    protected $casts = [
        'connected_at' => 'datetime',
        'token_expires_at' => 'datetime',
        'metadata' => 'array',
        'auto_order_confirmation_enabled' => 'boolean',
        'last_event_at' => 'datetime',
        'last_sync_at' => 'datetime',
        'last_error_at' => 'datetime',
    ];

    public function setAccessTokenAttribute($value)
    {
        // For WhatsApp, we store empty string (instance_name is in page_id)
        if (empty($value)) {
            $this->attributes['access_token'] = '';
        } else {
            $this->attributes['access_token'] = encrypt($value);
        }
    }

    public function getAccessTokenAttribute($value)
    {
        // For WhatsApp, we store empty string in access_token (instance_name is in page_id)
        if (empty($value)) {
            return null;
        }

        try {
            return decrypt($value);
        } catch (\Exception $e) {
            // If decryption fails, return the value as-is (might be already decrypted)
            return $value;
        }
    }

    public function setPageAccessTokenAttribute($value)
    {
        if (empty($value)) {
            $this->attributes['page_access_token'] = '';
        } else {
            $this->attributes['page_access_token'] = encrypt($value);
        }
    }

    public function getPageAccessTokenAttribute($value)
    {
        if (empty($value)) {
            return null;
        }

        try {
            return decrypt($value);
        } catch (\Exception $e) {
            return $value;
        }
    }

    public function setRefreshTokenAttribute($value)
    {
        if (empty($value)) {
            $this->attributes['refresh_token'] = null;
        } else {
            $this->attributes['refresh_token'] = encrypt($value);
        }
    }

    public function getRefreshTokenAttribute($value)
    {
        if (empty($value)) {
            return null;
        }

        try {
            return decrypt($value);
        } catch (\Exception $e) {
            return $value;
        }
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function business()
    {
        return $this->belongsTo(BusinessProfile::class, 'business_id');
    }

    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }

    public function messages()
    {
        return $this->hasManyThrough(Message::class, Conversation::class);
    }

    public function bots()
    {
        return $this->belongsToMany(Bot::class, 'bot_channels', 'channel_id', 'bot_id')
            ->withPivot(['is_primary', 'ecommerce_connection_id', 'comment_automation_enabled', 'public_comment_reply_enabled', 'private_comment_reply_enabled', 'comment_settings'])
            ->withCasts(['comment_automation_enabled' => 'boolean', 'public_comment_reply_enabled' => 'boolean', 'private_comment_reply_enabled' => 'boolean'])
            ->withTimestamps();
    }

    public function ecommerceBots()
    {
        return $this->belongsToMany(Bot::class, 'bot_ecommerce_connections', 'ecommerce_connection_id', 'bot_id')
            ->withPivot(['is_enabled', 'is_default', 'settings'])
            ->withTimestamps();
    }

    public function defaultEcommerceConnection()
    {
        return $this->belongsTo(self::class, 'default_ecommerce_connection_id');
    }

    public function isEcommerceConnection(): bool
    {
        return in_array(strtolower((string) $this->type), ['salla', 'shopify', 'woocommerce'], true);
    }
}
