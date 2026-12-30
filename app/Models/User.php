<?php

namespace App\Models;

use App\Enums\ResponseStatus;
use App\Models\Concerns\DeletesInTransaction;
use App\Traits\Concerns\HasSuperAdmin;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Jeffgreco13\FilamentBreezy\Traits\TwoFactorAuthenticatable;
use Kirschbaum\Commentions\Contracts\Commenter;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property Carbon|null $last_activity
 */
class User extends Authenticatable implements Commenter, FilamentUser
{
    use DeletesInTransaction, HasApiTokens, HasFactory, HasRoles, HasSuperAdmin, LogsActivity, Notifiable, softDeletes, TwoFactorAuthenticatable;

    /**
     * Roles and permissions are stored for the web guard. Without this the guard that signed the
     * user in would count, and a token of the MCP server signs in through "api".
     */
    protected string $guard_name = 'web';

    protected static $logOnlyDirty = true;

    protected static $logName = 'user';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'text',
        'email',
        'password',
    ];

    /**
     * The attributes that should be guarded from mass assignment.
     *
     * @var array<int, string>
     */
    protected $guarded = [
        'last_activity',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'breezySessions',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'last_activity' => 'datetime',
        'password' => 'hashed',
    ];

    protected static function booted(): void
    {
        // The database would delete them without the model events that remove their evidence.
        static::deleting(function (self $user): void {
            if ($user->isForceDeleting()) {
                DataRequestResponse::where('requester_id', $user->id)->orWhere('requestee_id', $user->id)->get()->each->delete();
            }
        });
    }

    /**
     * Update the user's last activity timestamp.
     */
    public function updateLastActivity(): void
    {
        DB::table('users')
            ->where('id', $this->id)
            ->update(['last_activity' => now()]);

    }

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }

    public function audits(): BelongsToMany
    {
        return $this->belongsToMany(Audit::class);
    }

    public function todos(): HasMany
    {
        return $this->hasMany(DataRequestResponse::class, 'requestee_id');
    }

    public function openTodos(): HasMany
    {
        return $this->hasMany(DataRequestResponse::class, 'requestee_id')
            ->whereIn('status', [ResponseStatus::PENDING, ResponseStatus::REJECTED]);
    }

    public function managedPrograms(): HasMany
    {
        return $this->hasMany(Program::class, 'program_manager_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the display name, appending (Deactivated) for soft-deleted users.
     */
    public function displayName(): string
    {
        return $this->trashed() ? $this->name.' (Deactivated)' : $this->name;
    }

    /**
     * Get active (non-deleted) user options for select fields.
     *
     * @return array<int, string>
     */
    public static function activeOptions(): array
    {
        return static::whereNotNull('name')
            ->pluck('name', 'id')
            ->toArray();
    }

    /**
     * The validation rule for a user something can be assigned to: one who is not deactivated,
     * or the one the record already has.
     */
    public static function assignableRule(?int $current = null): Exists
    {
        return Rule::exists('users', 'id')->where(
            fn (QueryBuilder $query) => $query->whereNull('deleted_at')->when($current !== null, fn (QueryBuilder $query) => $query->orWhere('id', $current)),
        );
    }

    /**
     * Get user options for select fields, including soft-deleted users with (Deactivated) label.
     *
     * @return array<int, string>
     */
    public static function optionsWithDeactivated(): array
    {
        return static::withTrashed()
            ->whereNotNull('name')
            ->get()
            ->mapWithKeys(fn (User $user) => [
                $user->id => $user->trashed() ? "{$user->name} (Deactivated)" : $user->name,
            ])
            ->toArray();
    }
}
