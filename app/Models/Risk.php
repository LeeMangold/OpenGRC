<?php

namespace App\Models;

use Aliziodev\LaravelTaxonomy\Traits\HasTaxonomy;
use App\Enums\MitigationType;
use App\Enums\RiskStatus;
use App\Mcp\Traits\HasMcpSupport;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Risk extends Model
{
    use HasFactory, HasMcpSupport, HasTaxonomy, LogsActivity;

    /**
     * MCP configuration overrides. Mitigations have no policy of their own: whoever may
     * read the risk may read them.
     *
     * @return array<string, mixed>
     */
    public static function mcpConfig(): array
    {
        return ['owned_relations' => ['mitigations']];
    }

    /** What the table fills in for a likelihood or an impact. */
    private const DEFAULT_FACTOR = 3;

    protected $casts = [
        'id' => 'integer',
        'action' => MitigationType::class,
        'status' => RiskStatus::class,
        'is_active' => 'boolean',
    ];

    protected $fillable = [
        'code',
        'name',
        'description',
        'status',
        'inherent_likelihood',
        'inherent_impact',
        'inherent_risk',
        'residual_likelihood',
        'residual_impact',
        'residual_risk',
        'is_active',
    ];

    public function implementations(): BelongsToMany
    {
        return $this->BelongsToMany(Implementation::class);
    }

    public function policies(): BelongsToMany
    {
        return $this->belongsToMany(Policy::class, 'policy_risk')
            ->withTimestamps();
    }

    public function programs(): BelongsToMany
    {
        return $this->belongsToMany(Program::class);
    }

    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(Asset::class)
            ->withTimestamps();
    }

    public function mitigations(): MorphMany
    {
        return $this->morphMany(Mitigation::class, 'mitigatable');
    }

    public function latestMitigation(): ?Mitigation
    {
        return $this->mitigations()->latest('date_implemented')->first();
    }

    /**
     * Get the name of the index associated with the model.
     */
    public function searchableAs(): string
    {
        return 'risks_index';
    }

    /**
     * Get the array representation of the model for search.
     */
    public function toSearchableArray(): array
    {
        return $this->toArray();
    }

    /**
     * Add the scores that follow from these values: likelihood times impact. A new risk gets the
     * likelihoods and impacts that the table fills in, a changed one keeps those it has.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function withScores(array $values, ?self $risk = null): array
    {
        foreach (['inherent', 'residual'] as $kind) {
            $factors = ["{$kind}_likelihood", "{$kind}_impact"];

            if ($risk === null || Arr::hasAny($values, $factors)) {
                [$likelihood, $impact] = array_map(
                    fn (string $factor): int => (int) ($values[$factor] ?? $risk?->getAttribute($factor) ?? self::DEFAULT_FACTOR),
                    $factors,
                );
                $values["{$kind}_risk"] = $likelihood * $impact;
            }
        }

        return $values;
    }

    public static function next()
    {
        return static::max('id') + 1;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'code',
                'name',
                'description',
                'inherent_likelihood',
                'inherent_impact',
                'inherent_risk',
                'residual_likelihood',
                'residual_impact',
                'residual_risk',
                'status',
                'is_active',
            ])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
