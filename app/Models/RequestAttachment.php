<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * A file on a request, kept on the private disk and served only through the app.
 */
class RequestAttachment extends Model
{
    public const KIND_SUPPORTING = 'supporting';

    public const KIND_COMPLETION = 'completion';

    /**
     * Validation rule for one uploaded file: 5 MB, common document and image types.
     * Judged by file extension, so it works on servers without the PHP fileinfo extension.
     */
    public const FILE_RULE = 'file|max:5120|extensions:pdf,jpg,jpeg,png,doc,docx,xls,xlsx';

    protected $table = 'request_attachments';

    protected $fillable = ['request_id', 'uploaded_by', 'kind', 'original_name', 'path', 'mime_type', 'size'];

    public function request(): BelongsTo
    {
        return $this->belongsTo(SchoolRequest::class, 'request_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * Store an uploaded file on the private disk under a random name and return its path.
     * The name uses the client's extension, so no file-type detection is needed.
     */
    public static function storeUpload(UploadedFile $file, string $directory): string
    {
        $name = Str::random(40).'.'.strtolower($file->getClientOriginalExtension());

        return $file->storeAs($directory, $name, 'local');
    }

    public function readableSize(): string
    {
        return $this->size >= 1048576
            ? number_format($this->size / 1048576, 1).' MB'
            : number_format(max(1, $this->size / 1024)).' KB';
    }
}
