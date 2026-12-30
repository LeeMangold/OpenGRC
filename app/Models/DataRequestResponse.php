<?php

/** @noinspection SpellCheckingInspection */

namespace App\Models;

use App\Casts\SanitizedHtml;
use App\Enums\ResponseStatus;
use App\Models\Concerns\DeletesInTransaction;
use App\Services\HtmlSanitizerService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kirschbaum\Commentions\CommentSubscription;
use Kirschbaum\Commentions\Contracts\Commentable;
use Kirschbaum\Commentions\HasComments;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class DataRequestResponse extends Model implements Commentable
{
    use DeletesInTransaction, HasComments, HasFactory, LogsActivity;

    protected $casts = [
        'status' => ResponseStatus::class,
        'due_at' => 'datetime',
        'response' => SanitizedHtml::class,
    ];

    protected function casts(): array
    {
        return [
            'status' => ResponseStatus::class,
        ];
    }

    /**
     * An acceptance is for the text that was accepted, on every surface that can change it.
     */
    protected static function booted(): void
    {
        static::updating(function (self $response): void {
            if ($response->status !== $response->getOriginal('status') && $response->status !== ResponseStatus::ACCEPTED) {
                return;
            }

            // Someone can have accepted the response after this copy of it was read. Locked, because
            // a plain read in a transaction can miss that too.
            if ($response->textChanged() && static::query()->whereKey($response->getKey())->lockForUpdate()->value('status') === ResponseStatus::ACCEPTED) {
                $response->original['status'] = ResponseStatus::ACCEPTED->value;
                $response->status = ResponseStatus::RESPONDED;
            }
        });

        // One by one, so that each takes its stored file along. After the response, so that there
        // is no acceptance left to take back.
        static::deleted(function (self $response): void {
            $response->attachments()->get()->each->delete();
        });
    }

    /**
     * The responses that concern this user: the ones they answer, follow or were mentioned in.
     *
     * @param  Builder<DataRequestResponse>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->isSuperAdmin()) {
            return;
        }

        $query->where(fn (Builder $query) => $query
            ->where('requestee_id', $user->id)
            ->orWhereIn($query->qualifyColumn('id'), CommentSubscription::query()
                ->where('subscribable_type', self::class)
                ->where('subscriber_type', User::class)
                ->where('subscriber_id', $user->id)
                ->select('subscribable_id'))
            ->orWhereHas('comments', fn (Builder $comments) => $comments->where('body', 'like', '%data-id="'.$user->id.'"%')));
    }

    private function textChanged(): bool
    {
        $original = (string) $this->getRawOriginal('response');
        $text = (string) $this->response;

        // Text from before the sanitizer is stored differently on its next save, unedited too.
        if (in_array($text, [$original, app(HtmlSanitizerService::class)->sanitize($original)], true)) {
            return false;
        }

        // The editor puts plain text, which the API accepts, in paragraphs.
        return strip_tags($original) !== $original || strip_tags($text, '<p><br>') !== $text || self::words($text) !== self::words($original);
    }

    private static function words(string $text): string
    {
        return Str::squish(html_entity_decode(strip_tags(str_replace(['<p>', '<br'], [' <p>', ' <br'], $text)), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * The evidence of a response changed: it has to be accepted again. Reads the status from the
     * database, because a copy of the response in memory can be older.
     */
    public static function takeBackAcceptance(?int $id): void
    {
        // Locked, so a decision of the reviewer at the same moment is not overwritten.
        DB::transaction(function () use ($id): void {
            $response = $id === null ? null : static::query()->lockForUpdate()->find($id);

            if ($response?->status === ResponseStatus::ACCEPTED) {
                $response->update(['status' => ResponseStatus::RESPONDED]);
            }
        });
    }

    public function dataRequest(): BelongsTo
    {
        return $this->belongsTo(DataRequest::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    public function requestee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requestee_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(FileAttachment::class, 'data_request_response_id');
    }

    public function policyAttachments(): HasMany
    {
        return $this->hasMany(DataRequestResponsePolicy::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'due_at', 'requester_id', 'requestee_id', 'data_request_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
