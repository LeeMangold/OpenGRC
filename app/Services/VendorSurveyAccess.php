<?php

namespace App\Services;

use App\Enums\SurveyStatus;
use App\Models\Survey;
use Illuminate\Support\Str;

/**
 * Remembers, in the server-side session, that this visitor opened the signed
 * link of a survey. The signature only covers the request that carried it, so
 * the public survey access page checks here on every later request.
 */
class VendorSurveyAccess
{
    private const SESSION_KEY = 'vendor_survey_access';

    /**
     * Record the access. Call this only after the link's signature was verified.
     *
     * @param  int|null  $expiresAt  Unix timestamp at which the signed link expires
     */
    public function grant(Survey $survey, ?int $expiresAt = null): void
    {
        $grants = array_filter(
            $this->grants(),
            fn (array $grant): bool => $grant['expires_at'] > now()->getTimestamp()
        );

        $grants[$survey->id] = [
            'email' => self::normalizeEmail($survey->respondent_email),
            'vendor_id' => $survey->vendor_id,
            'expires_at' => $expiresAt
                ?? now()->addHours((int) setting('vendor_portal.magic_link_expiry_hours', 48))->getTimestamp(),
        ];

        session()->put(self::SESSION_KEY, $grants);
    }

    /**
     * Whether the visitor holds unexpired access to this survey, granted while
     * it had the respondent and the vendor it has now.
     */
    public function allows(Survey $survey): bool
    {
        $grant = $this->grants()[$survey->id] ?? null;

        return $grant !== null
            && $grant['expires_at'] > now()->getTimestamp()
            && $grant['email'] === self::normalizeEmail($survey->respondent_email)
            && $grant['vendor_id'] === $survey->vendor_id
            && $this->isAvailable($survey);
    }

    public function revoke(Survey $survey): void
    {
        session()->put(self::SESSION_KEY, array_diff_key($this->grants(), [$survey->id => true]));
    }

    /**
     * Whether the survey can be opened through its link at all: it belongs to a
     * vendor that still exists, is not filled in by staff, and neither it nor its
     * link has expired.
     */
    public function isAvailable(Survey $survey): bool
    {
        return ! $survey->trashed()
            && ! $survey->isInternal()
            && $survey->status !== SurveyStatus::EXPIRED
            && ! $survey->isLinkExpired()
            && $survey->vendor()->exists();
    }

    /**
     * Identifies the survey's current respondent and vendor in its signed link without
     * revealing them, so a link sent before either of them changed stops working.
     */
    public static function respondentKey(Survey $survey): string
    {
        return hash_hmac(
            'sha256',
            implode('|', [$survey->id, $survey->vendor_id, self::normalizeEmail($survey->respondent_email)]),
            (string) config('app.key')
        );
    }

    public static function normalizeEmail(?string $email): ?string
    {
        return blank($email) ? null : Str::lower(trim($email));
    }

    /**
     * @return array<int, array{email: string|null, vendor_id: int|null, expires_at: int}>
     */
    private function grants(): array
    {
        return session()->get(self::SESSION_KEY, []);
    }
}
