<?php

namespace App\Models;

use App\Notifications\CustomerResetPassword;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Customer extends Authenticatable
{
    /** @use HasFactory<CustomerFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'price_category_id',
        'tier_set_by_admin',
        'verified_phone',
        'verified_email',
        'company_name',
        'tax_id',
        'company_address',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'tier_set_by_admin' => 'boolean',
        ];
    }

    public function addresses()
    {
        return $this->hasMany(CustomerAddress::class);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new CustomerResetPassword($token));
    }

    public function orders()
    {
        return $this->hasMany(LocalOrder::class);
    }

    public function priceCategory()
    {
        return $this->belongsTo(SyncedPriceCategory::class, 'price_category_id');
    }
}
