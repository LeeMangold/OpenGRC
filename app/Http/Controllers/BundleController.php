<?php

namespace App\Http\Controllers;

use App\Enums\ControlCategory;
use App\Enums\ControlEnforcementCategory;
use App\Enums\ControlType;
use App\Models\Bundle;
use App\Models\Standard;
use App\Services\StoredFile;
use BackedEnum;
use Exception;
use Filament\Notifications\Notification;
use Http;
use Illuminate\Http\Client\HttpClientException;
use JsonException;

class BundleController extends Controller
{
    public static function generate($code): array
    {
        try {
            $standard = Standard::where('code', $code)->with('controls')->firstOrFail();
            $filePath = 'bundlegen/'.$code.'.json';
            StoredFile::write('private', $filePath, json_encode($standard, JSON_THROW_ON_ERROR));

            return ['success' => 'Bundle generated successfully! Saved to storage/app/private/'.$filePath];
        } catch (Exception $e) {
            return ['error' => $e->getMessage()];
        }
    }

    public static function retrieve(): void
    {
        $repo = setting('general.repo', 'https://repo.opengrc.com');

        try {
            $response = Http::withHeaders([
                'Cache-Control' => 'no-cache, no-store, must-revalidate',
                'Pragma' => 'no-cache',
                'Expires' => '0',
            ])->get($repo)->throw();
            $bundles = json_decode($response->body());

            if (! is_array($bundles)) {
                throw new JsonException('The repository did not send a list of bundles: '.$repo);
            }

            foreach ($bundles as $bundle) {
                Bundle::updateOrCreate(
                    ['code' => $bundle->code],
                    [
                        'code' => $bundle->code,
                        'name' => $bundle->name,
                        'version' => $bundle->version,
                        'authority' => $bundle->authority,
                        'description' => $bundle->description,
                        'repo_url' => $bundle->url,
                        'type' => $bundle->type ?? 'Standard',
                    ]
                );
            }

        } catch (Exception $e) {
            report($e);

            Notification::make()
                ->title('Error Updating Repository')
                ->body(match (true) {
                    $e instanceof HttpClientException => 'The repository could not be reached or refused the request, so the list of bundles was not updated. Please check the repository address in the settings, and try again.',
                    $e instanceof JsonException => 'The repository did not send a valid list of bundles, so nothing was updated. Please check the repository address in the settings, and try again.',
                    default => 'Not all bundles of the list could be saved. The error was logged for an administrator.',
                })
                ->color('danger')
                ->send();

            return;
        }

        Notification::make()
            ->title('Repository Updated')
            ->body('Latest Repository content has been retrieved successfully!')
            ->send();
    }

    public static function importBundle(Bundle $bundle): void
    {
        \Log::info('Importing bundle: '.$bundle->code);

        try {
            $response = Http::get($bundle->repo_url)->throw();

            // GitHub raw URLs return application/octet-stream, so we need to force decode
            // Clean invalid UTF-8 sequences that might break JSON parsing
            $body = mb_convert_encoding($response->body(), 'UTF-8', 'UTF-8');
            $bundle_content = json_decode($body, true);

            // Debug: Check if JSON parsing failed
            if (! is_array($bundle_content)) {
                \Log::error('JSON decode failed', [
                    'url' => $bundle->repo_url,
                    'status' => $response->status(),
                    'content_type' => $response->header('Content-Type'),
                    'body_preview' => substr($response->body(), 0, 500),
                ]);
                throw new JsonException('Failed to decode JSON response from: '.$bundle->repo_url);
            }

            // Validate required fields exist
            if (! isset($bundle_content['code']) || ! isset($bundle_content['controls'])) {
                \Log::error('Invalid bundle structure', [
                    'url' => $bundle->repo_url,
                    'keys' => array_keys($bundle_content),
                ]);
                throw new JsonException('Bundle JSON is missing required fields (code or controls)');
            }

            $standard = Standard::updateOrCreate(
                ['code' => $bundle->code],
                [
                    'code' => $bundle_content['code'],
                    'name' => $bundle_content['name'],
                    'authority' => $bundle_content['authority'],
                    'description' => $bundle_content['description'],
                ]
            );

            \Log::info('Importing bundle: '.$bundle->code);

            foreach ($bundle_content['controls'] as $control) {

                $standard->controls()->updateOrCreate(
                    ['code' => $control['code']],
                    [

                        'title' => $control['title'],
                        'code' => $control['code'],
                        'description' => $control['description'],
                        'discussion' => $control['discussion'] ?? null,
                        'test' => $control['test'] ?? null,
                        'type' => self::normalizeEnum(ControlType::class, $control['type'] ?? null, ControlType::OTHER),
                        'category' => self::normalizeEnum(ControlCategory::class, $control['category'] ?? null, ControlCategory::OTHER),
                        'enforcement' => self::normalizeEnum(ControlEnforcementCategory::class, $control['enforcement'] ?? null, ControlEnforcementCategory::OTHER),
                    ]
                );
            }

            $bundle->update(['status' => 'imported']);

        } catch (HttpClientException $e) {
            // Catch exceptions such as 4xx/5xx HTTP status codes or connection issues
            report($e);
            \Log::error('Bundle download failed', [
                'bundle' => $bundle->code,
                'url' => $bundle->repo_url,
                'error' => $e->getMessage(),
            ]);

            Notification::make()
                ->title('Bundle Import Failed')
                ->body('The bundle could not be downloaded, so nothing was imported. Please check that this server can reach the repository, and try again.')
                ->color('danger')
                ->send();

            return;
        } catch (Exception $e) {
            // Catch any other potential exceptions
            report($e);
            \Log::error('Bundle import error', [
                'bundle' => $bundle->code,
                'url' => $bundle->repo_url,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            Notification::make()
                ->title('Bundle Import Failed')
                ->body($e instanceof JsonException
                    ? 'The downloaded file is not a valid bundle, so nothing was imported. Please ask whoever maintains the repository to check it.'
                    : 'The bundle was not fully imported. The error was logged for an administrator. You can import the bundle again.')
                ->color('danger')
                ->send();

            return;
        }

        Notification::make()
            ->title('Repository Updated')
            ->body('Latest Repository content has been retrieved successfully!')
            ->send();

    }

    /**
     * Map a bundle value onto one of the app's control enums.
     *
     * Bundles carry their framework's own vocabulary (OWASP SAMM business
     * functions, ASVS levels and so on), which the enum-backed control columns
     * cannot store. Values match case-insensitively; anything else falls back.
     *
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @param  T  $fallback
     * @return T
     */
    public static function normalizeEnum(string $enum, mixed $value, BackedEnum $fallback): BackedEnum
    {
        if (! is_string($value)) {
            return $fallback;
        }

        $value = trim($value);

        foreach ($enum::cases() as $case) {
            if (strcasecmp((string) $case->value, $value) === 0) {
                return $case;
            }
        }

        return $fallback;
    }
}
