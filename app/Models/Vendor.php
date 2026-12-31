<?php

namespace App\Models;

use App\Enums\SurveyType;
use App\Enums\VendorRiskRating;
use App\Enums\VendorStatus;
use App\Mcp\Traits\HasMcpSupport;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Vendor extends Model
{
    use HasFactory, HasMcpSupport, LogsActivity, SoftDeletes;

    protected $fillable = [
        'name',
        'description',
        'url',
        'logo',
        'vendor_manager_id',
        'contact_name',
        'contact_email',
        'contact_phone',
        'address',
        'status',
        'risk_rating',
        'risk_score',
        'risk_score_calculated_at',
        'notes',
    ];

    protected $casts = [
        'status' => VendorStatus::class,
        'risk_rating' => VendorRiskRating::class,
        'logo' => 'array',
        'risk_score' => 'integer',
        'risk_score_calculated_at' => 'datetime',
    ];

    public function vendorManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'vendor_manager_id');
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /**
     * The surveys of the vendor. A checklist can name a vendor too, but has pages and permissions of its own.
     */
    public function surveys(): HasMany
    {
        return $this->hasMany(Survey::class)->where('type', '!=', SurveyType::INTERNAL_CHECKLIST);
    }

    public function vendorUsers(): HasMany
    {
        return $this->hasMany(VendorUser::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(VendorDocument::class);
    }

    public function implementations(): BelongsToMany
    {
        return $this->belongsToMany(Implementation::class)
            ->withTimestamps();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'status', 'risk_rating', 'vendor_manager_id', 'contact_name', 'contact_email'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
