<?php

namespace App\Models;

use App\Models\Category;
use App\Models\InvoiceCounter;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\RestaurantTable;
use App\Models\Settlement;
use App\Models\TenantApplication;
use App\Models\Subscription;
use App\Models\TenantModuleOverride;
use App\Models\User;
use App\Models\Voucher;
use App\Models\PosShift;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Tenant extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'email',
        'phone',
        'address',
        'logo',
        'logo_dark',
        'favicon',
        'primary_color',
        'secondary_color',
        'accent_color',
        'description',
        'social_links',
        'banner_image',
        'authorized_wifi_ip',
        'payment_mode',
        'commission_rate',
        'currency',
        'tax_rate',
        'vat_registered',
        'vat_number',
        'default_vat_rate',
        'default_sd_rate',
        'vat_inclusive',
        'kitchen_target_minutes',
        'is_active',
        'max_users',
        'trial_ends_at',
        'payment_sslcommerz_enabled',
        'payment_sslcommerz_store_id',
        'payment_sslcommerz_store_password',
        'payment_sslcommerz_sandbox',
        'payment_bkash_enabled',
        'payment_bkash_app_key',
        'payment_bkash_app_secret',
        'payment_bkash_username',
        'payment_bkash_password',
        'payment_bkash_sandbox',
    ];

    protected $hidden = [
        'payment_sslcommerz_store_id',
        'payment_sslcommerz_store_password',
        'payment_bkash_app_key',
        'payment_bkash_app_secret',
        'payment_bkash_username',
        'payment_bkash_password',
    ];

    protected function casts(): array
    {
        return [
            'commission_rate' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'vat_registered' => 'boolean',
            'default_vat_rate' => 'decimal:2',
            'default_sd_rate' => 'decimal:2',
            'vat_inclusive' => 'boolean',
            'is_active' => 'boolean',
            'max_users' => 'integer',
            'kitchen_target_minutes' => 'integer',
            'social_links' => 'array',
            'trial_ends_at' => 'datetime',
            'payment_sslcommerz_enabled' => 'boolean',
            'payment_sslcommerz_store_id' => 'encrypted',
            'payment_sslcommerz_store_password' => 'encrypted',
            'payment_sslcommerz_sandbox' => 'boolean',
            'payment_bkash_enabled' => 'boolean',
            'payment_bkash_app_key' => 'encrypted',
            'payment_bkash_app_secret' => 'encrypted',
            'payment_bkash_username' => 'encrypted',
            'payment_bkash_password' => 'encrypted',
            'payment_bkash_sandbox' => 'boolean',
        ];
    }

    public function getAvailablePaymentGatewaysAttribute(): array
    {
        if ($this->payment_mode !== 'seller') {
            return [];
        }

        $gateways = [];

        if ($this->payment_sslcommerz_enabled && $this->hasSslCommerzCredentials()) {
            $gateways[] = 'sslcommerz';
        }

        if ($this->payment_bkash_enabled && $this->hasBkashCredentials()) {
            $gateways[] = 'bkash';
        }

        return $gateways;
    }

    public function getPaymentGatewayCredentialsAttribute(): array
    {
        return [
            'sslcommerz' => $this->hasSslCommerzCredentials(),
            'bkash' => $this->hasBkashCredentials(),
        ];
    }

    private function hasSslCommerzCredentials(): bool
    {
        return !empty($this->payment_sslcommerz_store_id)
            && !empty($this->payment_sslcommerz_store_password);
    }

    private function hasBkashCredentials(): bool
    {
        return !empty($this->payment_bkash_app_key)
            && !empty($this->payment_bkash_app_secret)
            && !empty($this->payment_bkash_username)
            && !empty($this->payment_bkash_password);
    }

    /**
     * Minutes a kitchen ticket may run before it counts as delayed (Settings > Kitchen).
     */
    public static function kitchenTargetMinutes(?int $tenantId): int
    {
        return ($tenantId ? static::whereKey($tenantId)->value('kitchen_target_minutes') : null) ?? 20;
    }

    // Relationships
    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function tables()
    {
        return $this->hasMany(RestaurantTable::class);
    }

    public function categories()
    {
        return $this->hasMany(Category::class);
    }

    public function menuItems()
    {
        return $this->hasMany(MenuItem::class);
    }

    public function vouchers()
    {
        return $this->hasMany(Voucher::class);
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }

    public function settlements()
    {
        return $this->hasMany(Settlement::class);
    }

    /**
     * Get all module overrides for this tenant.
     */
    public function moduleOverrides()
    {
        return $this->hasMany(TenantModuleOverride::class);
    }

    /**
     * Get all granted module overrides for this tenant.
     */
    public function grantedModules()
    {
        return $this->moduleOverrides()->where('type', 'grant');
    }

    /**
     * Get all revoked module overrides for this tenant.
     */
    public function revokedModules()
    {
        return $this->moduleOverrides()->where('type', 'revoke');
    }

    public function invoiceCounter()
    {
        return $this->hasOne(InvoiceCounter::class);
    }

    public function shifts()
    {
        return $this->hasMany(PosShift::class);
    }

    public function activeSubscription()
    {
        return $this->hasOne(Subscription::class)
            ->where('status', 'active')
            ->where('expires_at', '>=', today())
            ->latest();
    }

    /**
     * The subscription that currently lets the tenant use the platform: a paid-up
     * one, or one still inside its grace window. activeSubscription() is the
     * strictly paid-up one; EnsureActiveSubscription already lets grace through,
     * so module and POS gating must agree with it.
     */
    public function accessSubscription()
    {
        return $this->hasOne(Subscription::class)
            ->where(function ($query) {
                $query->where(fn ($active) => $active->where('status', 'active')->where('expires_at', '>=', today()))
                    ->orWhere(fn ($grace) => $grace->where('status', 'grace')->where('grace_ends_at', '>=', now()));
            })
            ->latest();
    }

    public function hasServiceAccess(): bool
    {
        return $this->accessSubscription()->exists();
    }

    // Helpers
    public function hasActiveSubscription(): bool
    {
        return $this->activeSubscription()->exists();
    }

    public function isSubscriptionExpired(): bool
    {
        return !$this->hasActiveSubscription();
    }

    /** True while the free-trial window is still open (no paid sub required). */
    public function isOnTrial(): bool
    {
        return $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
    }

    /** Days left in the trial (0 if expired or no trial). */
    public function trialDaysRemaining(): int
    {
        if (!$this->trial_ends_at || $this->trial_ends_at->isPast()) {
            return 0;
        }
        return (int) now()->diffInDays($this->trial_ends_at, false);
    }

    /** True when a trial was granted but has since expired with no paid subscription. */
    public function trialExpired(): bool
    {
        return $this->trial_ends_at !== null
            && $this->trial_ends_at->isPast()
            && !$this->hasActiveSubscription();
    }

    /** Tenant may use the platform if they have a paid subscription OR an active trial. */
    public function hasAccessRights(): bool
    {
        return $this->hasActiveSubscription() || $this->isOnTrial();
    }

    public function isWifiEnforced(): bool
    {
        return !empty($this->authorized_wifi_ip);
    }

    public function isPlatformCollection(): bool
    {
        return $this->payment_mode === 'platform';
    }
}
