<?php

namespace App\Models;

use App\Models\Concerns\IsResponseEvidence;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;

class DataRequestResponsePolicy extends Pivot
{
    use IsResponseEvidence;

    public $incrementing = true;

    protected $table = 'data_request_response_policy';

    protected $fillable = [
        'data_request_response_id',
        'policy_id',
        'description',
    ];

    protected function evidenceColumns(): array
    {
        return ['policy_id', 'description'];
    }

    public function dataRequestResponse(): BelongsTo
    {
        return $this->belongsTo(DataRequestResponse::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(Policy::class)->withTrashed();
    }
}
