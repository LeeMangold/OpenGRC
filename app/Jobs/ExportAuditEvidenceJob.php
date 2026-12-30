<?php

namespace App\Jobs;

use App\Filament\Resources\AuditResource;
use App\Http\Controllers\PdfHelper;
use App\Models\Audit;
use App\Models\DataRequest;
use App\Models\FileAttachment;
use App\Models\User;
use App\Notifications\DropdownNotification;
use App\Services\StoredFile;
use App\Services\StoredPath;
use Barryvdh\DomPDF\Facade\Pdf;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Log;
use RuntimeException;
use Throwable;
use ZipArchive;

class ExportAuditEvidenceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout = 1800; // 30 minutes

    /**
     * Another attempt would run out of time as well. This also makes the worker call failed().
     *
     * @var bool
     */
    public $failOnTimeout = true;

    protected $auditId;

    protected $userId;

    /**
     * Optional array of data request IDs to export. If null, exports all data requests.
     *
     * @var array<int>|null
     */
    protected $dataRequestIds;

    /**
     * Get the middleware the job should pass through.
     */
    public function middleware(): array
    {
        // A second export of the same audit is tried again after 10 minutes. The lock ends by itself when
        // the worker was killed.
        // Use different keys for full vs partial exports to allow them to run independently
        $key = $this->isPartialExport()
            ? $this->auditId.'_partial'
            : $this->auditId;

        return [(new WithoutOverlapping($key))->releaseAfter(600)->expireAfter($this->timeout + 60)];
    }

    /**
     * Create a new job instance.
     *
     * @param  array<int>|null  $dataRequestIds  Optional array of data request IDs. If null, exports all.
     */
    public function __construct(int $auditId, int $userId, ?array $dataRequestIds = null)
    {
        $this->auditId = $auditId;
        $this->userId = $userId;
        $this->dataRequestIds = $dataRequestIds;

        $itemCount = $dataRequestIds ? count($dataRequestIds) : 'all';
        Log::info("ExportAuditEvidenceJob constructed for audit {$auditId}, user {$userId}, data requests: {$itemCount}");
    }

    /**
     * Check if this is a partial export (specific data requests selected).
     */
    protected function isPartialExport(): bool
    {
        return $this->dataRequestIds !== null && count($this->dataRequestIds) > 0;
    }

    /**
     * Execute the job.
     */
    public function handle()
    {
        $tmpDir = $this->temporaryDirectory();
        // An earlier attempt that was killed can have left files here.
        File::deleteDirectory($tmpDir);

        try {
            $this->export($tmpDir);
        } finally {
            // It holds evidence, so it goes however the export ends.
            File::deleteDirectory($tmpDir);
        }
    }

    /**
     * The folder of this job. Its name is known again when the job fails without having ended.
     */
    private function temporaryDirectory(): string
    {
        return sys_get_temp_dir()."/audit_{$this->auditId}_".($this->job?->uuid() ?? uniqid());
    }

    /**
     * Make the ZIP out of files in this temporary folder, attach it to the audit and tell the user.
     */
    private function export(string $tmpDir): void
    {
        $exportType = $this->isPartialExport() ? 'partial' : 'full';
        Log::info("ExportAuditEvidenceJob started for audit {$this->auditId} ({$exportType} export)");

        $audit = Audit::with([
            'auditItems',
            'auditItems.dataRequests.responses.attachments',
            'auditItems.dataRequests.responses.policyAttachments.policy',
            'auditItems.auditable',
        ])->findOrFail($this->auditId);

        $disk = setting('storage.driver', 'private');

        $exportPath = storage_path("app/exports/audit_{$this->auditId}/");
        // Only check/create directory for non-cloud storage
        if ($disk !== 's3' && $disk !== 'digitalocean') {
            if (! Storage::disk($disk)->exists("exports/audit_{$this->auditId}/")) {
                Storage::disk($disk)->makeDirectory("exports/audit_{$this->auditId}/");
            }
        }
        $allFiles = [];
        $takenNames = [];

        // Build data requests query
        $dataRequestsQuery = DataRequest::where('audit_id', $this->auditId)
            ->with(['responses.attachments', 'responses.policyAttachments.policy', 'auditItems.auditable', 'auditItem.auditable']);

        // Filter by data request IDs if this is a partial export
        if ($this->isPartialExport()) {
            $dataRequestsQuery->whereIn('id', $this->dataRequestIds);
        }

        $dataRequests = $dataRequestsQuery->get();

        // Nobody is signed in here; the PDFs show the images this user may see.
        $exportedBy = User::find($this->userId);

        Log::info("Found {$dataRequests->count()} data requests to export");

        // Directory/key prefix for exports
        $exportDir = "exports/audit_{$this->auditId}/";

        // Create a local temp directory for all files
        if (! is_dir($tmpDir)) {
            mkdir($tmpDir, 0770, true);
        }

        foreach ($dataRequests as $dataRequest) {
            Log::info("Processing data request {$dataRequest->id}");
            $dataRequest->loadMissing(['responses.attachments', 'responses.policyAttachments.policy', 'auditItems.auditable']);

            // Collect all attachments for processing
            $attachments = [];
            $pdfAttachments = [];
            $otherAttachments = [];

            foreach ($dataRequest->responses as $response) {
                foreach ($response->attachments as $attachment) {
                    // Never export a file the row should not name.
                    if (! StoredPath::isInside($attachment->file_path, StoredPath::RESPONSE_ATTACHMENTS)) {
                        Log::warning("Skipping attachment {$attachment->id}: its path is outside the evidence folders");

                        continue;
                    }

                    $ext = strtolower(pathinfo($attachment->file_name, PATHINFO_EXTENSION));
                    $imageExts = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'];

                    if (in_array($ext, $imageExts)) {
                        // Image: add base64 for PDF embedding
                        $storage = \Storage::disk($disk);
                        $attachment->base64_image = null;
                        if ($storage->exists($attachment->file_path)) {
                            $imgRaw = $storage->get($attachment->file_path);
                            $mime = $storage->mimeType($attachment->file_path);
                            $attachment->base64_image = 'data:'.$mime.';base64,'.base64_encode($imgRaw);
                        }
                        $attachments[] = $attachment;
                    } elseif ($ext === 'pdf') {
                        // PDF: collect for merging
                        $pdfAttachments[] = $attachment;
                    } else {
                        // Other files: export as original
                        $otherAttachments[] = $attachment;
                    }
                }
            }

            // Generate the main PDF with embedded images
            // Support both single audit item (old) and multiple audit items (new many-to-many)
            $pdfData = [
                'audit' => $audit,
                'dataRequest' => $dataRequest,
                'exportedBy' => $exportedBy,
            ];

            // Check if using many-to-many relationship
            if ($dataRequest->auditItems && $dataRequest->auditItems->count() > 0) {
                $pdfData['auditItems'] = $dataRequest->auditItems;
                Log::info("Data request {$dataRequest->id} has {$dataRequest->auditItems->count()} audit items (many-to-many)");
            } elseif ($dataRequest->auditItem) {
                $pdfData['auditItem'] = $dataRequest->auditItem;
                Log::info("Data request {$dataRequest->id} has single audit item (legacy)");
            }

            $pdf = Pdf::loadView('pdf.audit-item', $pdfData);

            // The PDF and the attachments of a request start with the same text. Codes can be long,
            // need not be unique, and two of them can become the same here.
            $filenamePrefix = $dataRequest->code ?
                'data_request_'.mb_strcut(str_replace([' ', '/', '\\', '|', ':', '*', '?', '"', '<', '>', '.'], '_', $dataRequest->code), 0, 100, 'UTF-8') :
                "data_request_{$dataRequest->id}";

            $mainPdfPath = $tmpDir.'/'.self::uniqueFileName($filenamePrefix.'.pdf', $takenNames);
            $filenamePrefix = basename($mainPdfPath, '.pdf');
            $pdf->save($mainPdfPath);

            // If there are PDF attachments, merge them with the main PDF
            if (! empty($pdfAttachments)) {
                $tempMainPath = $tmpDir.'/unmerged.pdf';
                rename($mainPdfPath, $tempMainPath);
                PdfHelper::mergePdfs($tempMainPath, $pdfAttachments, $mainPdfPath, $disk, $unmerged);
                unlink($tempMainPath);

                // Export these as they are, so that no evidence is missing.
                $otherAttachments = [...$otherAttachments, ...$unmerged];
            }

            $allFiles[] = $mainPdfPath;
            Log::info("Generated PDF for data request {$dataRequest->id}: {$mainPdfPath}");

            // Export other attachments with prefixed names
            foreach ($otherAttachments as $attachment) {
                $storage = \Storage::disk($disk);
                if ($storage->exists($attachment->file_path)) {
                    $newFilename = $filenamePrefix.'_'.($attachment->file_name ?: basename($attachment->file_path));
                    $localPath = $tmpDir.'/'.self::uniqueFileName($newFilename, $takenNames);

                    file_put_contents($localPath, $storage->get($attachment->file_path));
                    $allFiles[] = $localPath;
                }
            }
        }

        Log::info('Total files to include in zip: '.count($allFiles));

        // There is no new ZIP then, and the one of an earlier export stays what it was.
        if ($allFiles === []) {
            User::find($this->userId)?->notify(new DropdownNotification(
                title: 'Nothing to export',
                body: 'There are no data requests to export, so no file was made. An earlier export stays as it was.',
            ));

            return;
        }

        // Create a hashfile for all files
        $hashes = array_map(fn (string $file): string => hash_file('sha256', $file).'  '.basename($file)."\n", $allFiles);
        file_put_contents($tmpDir.'/hashes.txt', $hashes);
        $allFiles[] = $tmpDir.'/hashes.txt';

        // Determine file naming and description based on export type
        $isPartial = $this->isPartialExport();
        $zipFilename = $isPartial
            ? "audit_{$this->auditId}_partial_data_requests.zip"
            : "audit_{$this->auditId}_data_requests.zip";
        $description = $isPartial
            ? 'Partial audit evidence export ZIP'
            : 'Exported audit evidence ZIP';

        if ($disk === 's3' || $disk === 'digitalocean') {
            // Create ZIP locally
            $zipLocalPath = $tmpDir.'/'.$zipFilename;
            self::createZip($zipLocalPath, $allFiles);

            // Upload ZIP to S3
            StoredFile::write($disk, $exportDir.$zipFilename, File::get($zipLocalPath));
            $zipSize = filesize($zipLocalPath);
        } else {
            // Local disk: create ZIP directly in export dir
            $exportPath = storage_path('app/private/'.$exportDir);
            if (! is_dir($exportPath)) {
                mkdir($exportPath, 0770, true);
            }
            self::createZip($exportPath.$zipFilename, $allFiles);
            $zipSize = filesize($exportPath.$zipFilename);
        }

        // Create or update FileAttachment for the ZIP
        FileAttachment::updateOrCreate(
            [
                'audit_id' => $this->auditId,
                'data_request_response_id' => null,
                'file_name' => $zipFilename,
            ],
            [
                'file_path' => $exportDir.$zipFilename,
                'file_size' => $zipSize,
                'uploaded_by' => $this->userId,
                'description' => $description,
            ]
        );

        Log::info("ExportAuditEvidenceJob completed for audit {$this->auditId} ({$exportType} export)");

        // Notify the user who initiated the export
        Log::info('Attempting to notify user. User ID: '.($this->userId ?? 'null'));
        if ($this->userId) {
            $user = User::find($this->userId);
            Log::info('User found: '.($user ? $user->name : 'null'));
            if ($user) {
                try {
                    // Generate URL to the audit's attachments tab
                    $auditUrl = AuditResource::getUrl('view', [
                        'record' => $this->auditId,
                        'activeRelationManager' => 2, // Index of attachments relation manager (0: AuditItems, 1: DataRequests, 2: Attachments)
                    ]);

                    Log::info("Generated audit URL: {$auditUrl}");

                    $notificationTitle = $isPartial ? 'Partial Evidence Export Completed' : 'Evidence Export Completed';
                    $notificationBody = $isPartial
                        ? 'Your partial evidence export is ready for download.'
                        : 'Your evidence export is ready for download.';

                    $user->notify(new DropdownNotification(
                        title: $notificationTitle,
                        body: $notificationBody,
                        icon: 'heroicon-o-check-circle',
                        color: 'success',
                        actionUrl: $auditUrl,
                        actionLabel: 'View Attachments'
                    ));

                    Log::info("Notification sent successfully to user {$user->id}");
                } catch (Exception $e) {
                    Log::error('Failed to send notification: '.$e->getMessage());
                    Log::error($e->getTraceAsString());
                }
            } else {
                Log::warning("User with ID {$this->userId} not found");
            }
        } else {
            Log::warning('No user ID provided to export job');
        }
    }

    /**
     * @param  list<string>  $files
     *
     * @throws RuntimeException
     */
    private static function createZip(string $path, array $files): void
    {
        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($opened !== true) {
            throw new RuntimeException("The ZIP {$path} could not be opened (error {$opened}).");
        }

        foreach ($files as $file) {
            if (! $zip->addFile($file, basename($file))) {
                throw new RuntimeException("The file {$file} could not be added to the ZIP.");
            }
        }

        // Only this writes the file.
        if (! $zip->close()) {
            throw new RuntimeException("The ZIP {$path} could not be written: {$zip->getStatusString()}.");
        }
    }

    /**
     * A file name that is safe to write and that no other file of the export has. Windows and
     * macOS take names that differ only in case for the same file.
     *
     * @param  array<string, true>  $taken
     */
    private static function uniqueFileName(string $name, array &$taken): string
    {
        $name = rtrim((string) preg_replace('~[\x00-\x1F\x7F/\\\\|:*?"<>]~', '_', $name), '. ');
        $dot = strrpos($name, '.');

        // Most file systems take at most 255 bytes.
        $extension = $dot === false ? '' : mb_strcut(substr($name, $dot), 0, 40, 'UTF-8');
        $stem = mb_strcut($dot === false ? $name : substr($name, 0, $dot), 0, 200, 'UTF-8');

        // Windows drops spaces and dots at the end, also those that end there because of the cut.
        $extension = rtrim($extension, '. ');
        $unique = rtrim($stem.$extension, '. ');

        for ($copy = 2; isset($taken[mb_strtolower($unique)]); $copy++) {
            $unique = "{$stem} ({$copy}){$extension}";
        }

        $taken[mb_strtolower($unique)] = true;

        return $unique;
    }

    /**
     * Handle a job failure.
     */
    public function failed(Throwable $exception): void
    {
        Log::error("ExportAuditEvidenceJob failed for audit {$this->auditId}: ".$exception->getMessage());

        // The worker stops right after this, before handle() can clean up. Any other failure can come
        // from a second worker, while the first one still uses the folder.
        if ($exception instanceof TimeoutExceededException) {
            File::deleteDirectory($this->temporaryDirectory());
        }

        User::find($this->userId)?->notify(new DropdownNotification(
            title: 'The evidence export failed',
            body: 'Your evidence export could not be made. Please try again, or ask an administrator to check the file storage.',
            icon: 'heroicon-o-exclamation-triangle',
            color: 'danger',
        ));
    }
}
