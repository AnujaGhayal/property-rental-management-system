<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class Attachment extends Model
{
    public const DISK = 'private';
    protected $guarded = ['id'];
    public function attachable() { return $this->morphTo(); }
    public function uploader() { return $this->belongsTo(User::class, 'uploaded_by'); }
    public function isImage(): bool { return str_starts_with((string) $this->mime, 'image/'); }
    public function exists(): bool { return Storage::disk(self::DISK)->exists($this->path); }
    /** Authorised, signed-in download URL (never a public storage link). */
    public function url(): string { return route('attachments.show', $this); }
}
