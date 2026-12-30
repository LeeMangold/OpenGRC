<?php

namespace App\Http\Controllers\API;

use App\Models\Audit;
use App\Models\DataRequest;
use App\Models\DataRequestResponse;
use App\Models\FileAttachment;
use App\Services\StoredPath;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class FileAttachmentController extends BaseApiController
{
    protected string $modelClass = FileAttachment::class;

    protected string $resourceName = 'FileAttachments';

    protected array $indexRelations = [];

    protected array $showRelations = [];

    protected array $allowedWith = ['audit', 'auditItem', 'dataRequest'];

    protected array $searchableFields = ['file_name', 'description'];

    protected array $sortableFields = ['id', 'file_name', 'created_at', 'updated_at'];

    /**
     * Names that never matched a column, and columns the server fills. Whoever may read an
     * attachment may read the file it names, so its path never comes from the client.
     */
    private const REFUSED_FIELDS = [
        'filename' => 'missing',
        'original_filename' => 'missing',
        'path' => 'missing',
        'mime_type' => 'missing',
        'size' => 'missing',
        'attachable_type' => 'missing',
        'attachable_id' => 'missing',
        'file_path' => 'missing',
        'file_name' => 'missing',
        'file_size' => 'missing',
        'uploaded_by' => 'missing',
    ];

    protected function validateStore(Request $request): array
    {
        $validated = $request->validate([
            ...self::REFUSED_FIELDS,
            'file' => ['bail', 'required', 'file', 'max:10240', function (string $attribute, mixed $value, Closure $fail): void {
                $name = $value instanceof UploadedFile ? $value->getClientOriginalName() : '';

                if (! mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 255) {
                    $fail('The file name must be valid text of at most 255 characters.');
                }
            }],
            'description' => 'required|string|max:1024',
            'data_request_response_id' => 'required_without:audit_id|prohibits:audit_id|nullable|integer|exists:data_request_responses,id',
            'audit_id' => 'nullable|integer|exists:audits,id',
        ]);

        $parent = isset($validated['data_request_response_id'])
            ? DataRequestResponse::findOrFail($validated['data_request_response_id'])
            : Audit::findOrFail($validated['audit_id']);

        $this->authorize('create', [FileAttachment::class, $parent]);

        return [
            ...Arr::only($validated, ['description', 'data_request_response_id']),
            'audit_id' => $parent instanceof Audit ? $parent->id : DataRequest::findOrFail($parent->data_request_id)->audit_id,
            'uploaded_by' => $request->user()->id,
        ];
    }

    protected function createRecord(Request $request, array $validatedData): Model
    {
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $disk = StoredPath::privateDisk();
        $path = $file->store(rtrim(StoredPath::RESPONSE_ATTACHMENTS[0], '/'), ['disk' => $disk, 'visibility' => 'private']);

        if ($path === false) {
            throw new RuntimeException('The uploaded file could not be stored.');
        }

        try {
            return DB::transaction(fn (): FileAttachment => FileAttachment::create([
                ...$validatedData,
                'file_path' => $path,
                'file_name' => $file->getClientOriginalName(),
                'file_size' => $file->getSize(),
            ]));
        } catch (Throwable $e) {
            Storage::disk($disk)->delete($path);

            throw $e;
        }
    }

    protected function validateUpdate(Request $request, $resource): array
    {
        return $request->validate([
            ...self::REFUSED_FIELDS,
            'file' => 'missing',
            'data_request_response_id' => 'missing',
            'audit_id' => 'missing',
            'description' => 'sometimes|string|max:1024',
        ]);
    }
}
