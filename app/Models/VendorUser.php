<?php

namespace App\Models;

use App\Services\VendorSurveyAccess;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\URL;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class VendorUser extends Authenticatable implements FilamentUser
{
    use HasFactory, LogsActivity, Notifiable, SoftDeletes;

    protected $fillable = [
        'vendor_id',
        'name',
        'email',
        'password',
        'email_verified_at',
        'last_login_at',
        'is_primary',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'magic_login_version',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'last_login_at' => 'datetime',
        'is_primary' => 'boolean',
        'password' => 'hashed',
        'magic_login_version' => 'integer',
    ];

    /**
     * The app turns mass assignment protection off. An older version would make used
     * sign-in links work again, so only useMagicLogin() writes it.
     */
    public function fill(array $attributes): static
    {
        unset($attributes['magic_login_version']);

        return parent::fill($attributes);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'vendor';
    }

    /**
     * Check if the user has set a password (account is activated).
     */
    public function hasPassword(): bool
    {
        return ! is_null($this->password);
    }

    /**
     * Check if this is a pending (not yet activated) account.
     */
    public function isPending(): bool
    {
        return ! $this->hasPassword();
    }

    protected static function booted(): void
    {
        // Whoever changes the address, nobody has confirmed the new one yet
        static::updating(function (VendorUser $user) {
            if (VendorSurveyAccess::normalizeEmail($user->getOriginal('email')) !== VendorSurveyAccess::normalizeEmail($user->email)
                && ! $user->isDirty('email_verified_at')) {
                $user->email_verified_at = null;
            }
        });
    }

    /**
     * A link that signs this user in once. Using it ends every other link of the
     * account, and so does another email address, vendor or password.
     */
    public function getMagicLoginUrl(\DateTimeInterface $expiresAt): string
    {
        return URL::temporarySignedRoute(
            'vendor.magic-login',
            $expiresAt,
            ['vendorUser' => $this->id, 'account' => $this->magicLoginKey()]
        );
    }

    public function magicLoginKey(): string
    {
        $account = [$this->id, $this->vendor_id, VendorSurveyAccess::normalizeEmail($this->email), $this->password];

        // Left out while it is 0, so that links mailed before uses were counted still work
        if ($this->magic_login_version > 0) {
            $account[] = $this->magic_login_version;
        }

        return hash_hmac('sha256', implode('|', $account), (string) config('app.key'));
    }

    /**
     * Use up the sign-in link this account was loaded and checked for. Of several
     * requests at once only one succeeds, and none if the account has changed since.
     */
    public function useMagicLogin(): bool
    {
        $used = static::query()
            ->whereKey($this->getKey())
            ->where($this->only(['magic_login_version', 'vendor_id', 'email', 'password']))
            ->update([
                'magic_login_version' => $this->magic_login_version + 1,
                'last_login_at' => now(),
            ]);

        if ($used !== 1) {
            return false;
        }

        $this->refresh();

        return true;
    }

    /**
     * Whether this user may see and answer a survey: one of their own vendor, or
     * one sent to their confirmed address. Checklists, and assessments that staff
     * fill in about the vendor, are never theirs. SurveyResource::getEloquentQuery()
     * lists by the same rule.
     */
    public function canAccessSurvey(Survey $survey): bool
    {
        return ! $survey->isInternal()
            && ($survey->vendor_id === $this->vendor_id || $this->isRespondentOf($survey));
    }

    /**
     * Whether this user is the respondent a survey was sent to, which gives access to
     * it even across vendors. An address nobody has confirmed proves nothing.
     */
    public function isRespondentOf(Survey $survey): bool
    {
        $email = VendorSurveyAccess::normalizeEmail($this->email);

        return $this->email_verified_at !== null
            && $email !== null
            && $email === VendorSurveyAccess::normalizeEmail($survey->respondent_email);
    }

    /**
     * The surveys isRespondentOf() accepts, without the internal ones. The database may
     * treat different addresses as equal (MySQL ignores accents), so it only preselects.
     *
     * @return array<int, int>
     */
    public function respondentSurveyIds(): array
    {
        if ($this->email_verified_at === null) {
            return [];
        }

        return Survey::query()
            ->external()
            ->where(fn (Builder $query) => $query
                ->where('respondent_email', $this->email)
                ->orWhereRaw('lower(respondent_email) = ?', [VendorSurveyAccess::normalizeEmail($this->email)]))
            ->get(['id', 'respondent_email'])
            ->filter(fn (Survey $survey): bool => $this->isRespondentOf($survey))
            ->modelKeys();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'is_primary', 'vendor_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Send the password reset notification using the vendor panel's route.
     */
    public function sendPasswordResetNotification($token): void
    {
        // Set up the reset URL to use the vendor panel's password reset route with signature
        ResetPassword::createUrlUsing(function ($notifiable, $token) {
            return URL::temporarySignedRoute(
                'filament.vendor.auth.password-reset.reset',
                now()->addMinutes(60),
                [
                    'token' => $token,
                    'email' => $notifiable->getEmailForPasswordReset(),
                ]
            );
        });

        $this->notify(new ResetPassword($token));
    }
}
