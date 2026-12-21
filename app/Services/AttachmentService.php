<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

class AttachmentService
{
    public const ALLOWED_MIMES = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx'];

    /** Register files already stored on the private disk (e.g. by a Filament FileUpload) against a record. */
    public function attachStored(Model $model, string|array|null $paths, string $collection, ?User $by = null): array
    {
        $out = [];
        foreach ((array) $paths as $path) {
            if (! $path) continue;
            $disk = Storage::disk(Attachment::DISK);
            $out[] = $model->attachments()->create([
                'collection' => $collection, 'path' => $path, 'original_name' => basename($path),
                'mime' => $disk->exists($path) ? $disk->mimeType($path) : null, 'size' => $disk->exists($path) ? $disk->size($path) : 0,
                'uploaded_by' => $by?->id ?? auth()->id(),
            ]);
        }
        return $out;
    }

    public function store(Model $model, UploadedFile $file, string $collection, ?User $by = null, ?string $title = null): Attachment
    {
        abort_unless(in_array(strtolower($file->getClientOriginalExtension()), self::ALLOWED_MIMES, true), 422, 'File type not allowed.');
        $path = $file->store("{$collection}/".date('Y/m'), Attachment::DISK);
        if (! is_string($path) || $path === '') throw new \RuntimeException('The uploaded file could not be stored.');

        return $model->attachments()->create([
            'collection' => $collection, 'title' => $title, 'path' => $path, 'original_name' => $file->getClientOriginalName(),
            'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'uploaded_by' => $by?->id ?? auth()->id(),
        ]);
    }
}
