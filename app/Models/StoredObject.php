<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class StoredObject extends Model
{
    public $incrementing = false;
    protected $table = 'objects';
    protected $keyType = 'string';
    protected $fillable = [
        'id', 'bucket_id', 'user_id', 'key', 'original_name', 'mime_type',
        'size', 'checksum', 'disk', 'visibility', 'metadata',
    ];

    protected $casts = ['metadata' => 'array'];

    protected static function booted(): void
    {
        static::creating(fn (StoredObject $object) => $object->id ??= (string) Str::uuid());
    }

    public function publicImageExtension(): ?string
    {
        return match ($this->mime_type) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => null,
        };
    }

    public function publicUrl(?Bucket $bucket = null): ?string
    {
        if ($this->visibility !== 'public') {
            return null;
        }
        $extension = $this->publicImageExtension();
        if ($extension === null) {
            return route('objects.public-download', ['object' => $this->id]);
        }

        return route('objects.public-image', [
            'bucketName' => ($bucket ?? $this->bucket)->name,
            'object' => $this->id,
            'extension' => $extension,
        ]);
    }

    public function bucket()
    {
        return $this->belongsTo(Bucket::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}


