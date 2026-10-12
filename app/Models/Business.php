<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Business extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'facebook_page_id',
        'facebook_page_token',
        'instagram_id',
        'whatsapp_number',
        'courier_credentials',
    ];

    // The Page Access Token and the courier API keys let whoever holds them
    // act as the seller, so they are encrypted at rest (APP_KEY) and never
    // serialized into an API response. Server code can still read them —
    // `hidden` only affects toArray()/JSON.
    protected $hidden = [
        'facebook_page_token',
        'courier_credentials',
    ];

    protected $casts = [
        'facebook_page_token' => 'encrypted',
        // { "steadfast": {...}, "pathao": {...}, "redx": {...} }
        'courier_credentials' => 'encrypted:array',
    ];

    // This seller's settings for one courier (steadfast | pathao | redx).
    // Always an array — empty when they haven't set that courier up.
    public function courierConfig(string $courier): array
    {
        return $this->courier_credentials[$courier] ?? [];
    }

    // Business belongs to one seller
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Business has many products
    public function products()
    {
        return $this->hasMany(Product::class);
    }

    // Business has many customers
    public function customers()
    {
        return $this->hasMany(Customer::class);
    }

    // Business has many orders
    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    // Business has one subscription plan
    public function subscription()
    {
        return $this->hasOne(Subscription::class);
    }

    // Business has many Messenger conversations
    public function conversations()
    {
        return $this->hasMany(Conversation::class);
    }
}
