<?php

namespace Blax\Files\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class File extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'name',
        'extension',
        'type',
        'size',
        'disk',
        'relativepath',
        'meta',
    ];

    protected $casts = [
        'id' => 'string',
        'meta' => 'json',
        'last_accessed_at' => 'datetime',
    ];

    public $incrementing = false;

    protected $keyType = 'string';

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);
        $this->table = config('files.table_names.files') ?: parent::getTable();
    }

    /*
    |--------------------------------------------------------------------------
    | Boot
    |--------------------------------------------------------------------------
    */

    public static function booted()
    {
        static::saving(function (self $file) {
            $file->disk ??= config('files.disk', 'local');

            if (! $file->relativepath) {
                $file->relativepath = static::buildStoragePath($file);
            }

            $file->user_id ??= optional(optional(auth())->user())->id;
        });
    }

    protected static function buildStoragePath(self $file): string
    {
        $template = config('files.storage_path', 'files/{date}/{uuid}');

        return str_replace(
            ['{user_id}', '{uuid}', '{date}'],
            [
                optional(optional(auth())->user())->id ?? 'anonymous',
                $file->id ?? (string) \Illuminate\Support\Str::uuid(),
                now()->format('Y/m/d'),
            ],
            $template,
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function user()
    {
        return $this->belongsTo(
            config('auth.providers.users.model', 'App\\Models\\User'),
            'user_id',
        );
    }

    public function filables()
    {
        return $this->hasMany(config('files.models.filable', Filable::class), 'file_id');
    }

    /*
    |--------------------------------------------------------------------------
    | Scopes
    |--------------------------------------------------------------------------
    */

    public function scopeImages($query)
    {
        return $query->where(function ($q) {
            $q->where('type', 'like', 'image/%')
                ->orWhereIn('extension', ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico']);
        });
    }

    public function scopeByExtension($query, string ...$extensions)
    {
        return $query->whereIn('extension', $extensions);
    }

    public function scopeByDisk($query, string $disk)
    {
        return $query->where('disk', $disk);
    }

    public function scopeOrphaned($query)
    {
        return $query->whereDoesntHave('filables');
    }

    public function scopeRecent($query, int $days = 7)
    {
        return $query->where('created_at', '>=', now()->subDays($days));
    }

    /*
    |--------------------------------------------------------------------------
    | Accessors
    |--------------------------------------------------------------------------
    */

    public function getSizeHumanAttribute(): string
    {
        $bytes = $this->size ?? 0;
        if ($bytes >= 1073741824) {
            return round($bytes / 1073741824, 1) . ' GB';
        } elseif ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . ' MB';
        } elseif ($bytes >= 1024) {
            return round($bytes / 1024, 1) . ' KB';
        }

        return $bytes . ' B';
    }

    public function getPathAttribute(): string
    {
        return Storage::disk($this->disk)->path($this->relativepath);
    }

    public function getUrlAttribute(): string
    {
        $prefix = config('files.warehouse.prefix', 'warehouse');

        return url("{$prefix}/{$this->id}");
    }

    /*
    |--------------------------------------------------------------------------
    | Access Control
    |--------------------------------------------------------------------------
    */

    /**
     * Decide whether the given user (null = guest) may fetch this file.
     *
     * The base model treats every file as public so existing consumers are
     * unaffected. Apps that need serve-time privacy override this (and enable
     * `files.access_control.enabled`) to gate avatars, private uploads, etc.
     */
    public function canBeAccessedBy(?\Illuminate\Contracts\Auth\Authenticatable $user): bool
    {
        return true;
    }

    /*
    |--------------------------------------------------------------------------
    | File Content Operations
    |--------------------------------------------------------------------------
    */

    public function putContents(string $contents): static
    {
        Storage::disk($this->disk)->put($this->relativepath, $contents);
        $this->deleteResizedVariants();

        if (! $this->extension) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mimeType = $finfo->buffer($contents);
            $this->extension = explode('/', $mimeType)[1] ?? null;
        }

        if (! $this->type) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $this->type = $finfo->buffer($contents);
        }

        $this->size = Storage::disk($this->disk)->size($this->relativepath);
        $this->save();

        return $this;
    }

    public function putContentsFromPath(string $absolutePath): static
    {
        return $this->putContents(file_get_contents($absolutePath));
    }

    public function putContentsFromUrl(string $url): static
    {
        return $this->putContents(file_get_contents($url));
    }

    public function putContentsFromUpload(\Illuminate\Http\UploadedFile $upload): static
    {
        $this->name ??= pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME);
        $this->extension ??= $upload->getClientOriginalExtension();
        $this->type ??= $upload->getMimeType();
        $this->save();

        return $this->putContents($upload->getContent());
    }

    public function getContents(): ?string
    {
        return Storage::disk($this->disk)->get($this->relativepath);
    }

    public function hasContents(): bool
    {
        return Storage::disk($this->disk)->exists($this->relativepath);
    }

    public function deleteContents(): static
    {
        Storage::disk($this->disk)->delete($this->relativepath);

        $this->deleteResizedVariants();

        return $this;
    }

    /**
     * Remove the cached resized variants. They are named after the file without
     * its extension ("one.png" is cached as "one.100x100.png.webp").
     */
    protected function deleteResizedVariants(): void
    {
        $resizedDir = pathinfo($this->path, PATHINFO_DIRNAME) . '/resized';
        $name = basename((string) $this->relativepath);
        if ($name === '' || ! is_dir($resizedDir)) {
            return;
        }

        foreach (scandir($resizedDir) as $variant) {
            if (str_starts_with($variant, $name) || str_starts_with($variant, pathinfo($name, PATHINFO_FILENAME) . '.')) {
                @unlink($resizedDir . '/' . $variant);
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Response / Serving
    |--------------------------------------------------------------------------
    */

    public function respond(?\Illuminate\Http\Request $request = null): \Symfony\Component\HttpFoundation\Response
    {
        $request ??= request();

        // If a size is requested and optimization is available, serve resized
        if ($request->has('size') && $this->isImage()) {
            $path = $this->resolveResizedPath($request);
        } else {
            $path = $this->path;
        }

        if (! file_exists($path)) {
            abort(404);
        }

        return response()->file($path);
    }

    public function download(?string $filename = null): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $path = $this->path;

        if (! file_exists($path)) {
            abort(404);
        }

        $name = $filename ?? ($this->name . '.' . $this->extension);

        return response()->download($path, $name);
    }

    public function isImage(): bool
    {
        if ($this->type && str_starts_with($this->type, 'image')) {
            return true;
        }

        $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico'];

        return in_array(strtolower($this->extension ?? ''), $imageExtensions);
    }

    /*
    |--------------------------------------------------------------------------
    | Image Optimization / Resizing
    |--------------------------------------------------------------------------
    */

    /** Whether the suggested spatie/image package is there to resize with. */
    protected static function imageLibraryInstalled(): bool
    {
        return class_exists(\Spatie\Image\Image::class);
    }

    public function resolveResizedPath(\Illuminate\Http\Request $request): string
    {
        if (! static::imageLibraryInstalled()) {
            return $this->path;
        }

        $config = config('files.optimization', []);
        $skipFormats = $config['skip_formats'] ?? ['gif', 'svg', 'svg+xml'];
        $ext = strtolower($this->extension ?? '');

        // Skip non-optimizable formats
        if (in_array($ext, $skipFormats) || str_contains($ext, 'svg')) {
            return $this->path;
        }

        // A parameter sent as an array ("size[]=300") counts as not sent.
        $text = function (string $key, ?string $default = null) use ($request): ?string {
            $value = $request->get($key, $default);

            return is_scalar($value) ? (string) $value : $default;
        };

        $parts = explode('x', $text('size', ''));
        $width = $parts[0] ?? null;
        $height = $parts[1] ?? $width;

        $quality = $request->has('quality') ? (int) $request->get('quality') : ($config['default_quality'] ?? 85);
        $webp = filter_var($request->get('webp', $config['webp_conversion'] ?? true), FILTER_VALIDATE_BOOLEAN);
        $cached = filter_var($request->get('cached', true), FILTER_VALIDATE_BOOLEAN);
        $rounding = filter_var($request->get('rounding', $config['round_dimensions'] ?? true), FILTER_VALIDATE_BOOLEAN);
        $position = $text('position', 'cover');

        return $this->resizedPath(
            $width,
            $height,
            rounding: $rounding,
            toWebp: $webp,
            cached: $cached,
            quality: $quality,
            position: $position,
            canvasX: $text('canvasX'),
            canvasY: $text('canvasY'),
            offsetX: (int) $request->get('x', 0),
            offsetY: (int) $request->get('y', 0),
        );
    }

    public function resizedPath(
        string|int|null $width,
        string|int|null $height,
        bool $rounding = true,
        bool $toWebp = true,
        bool $cached = true,
        ?int $quality = null,
        string $position = 'cover',
        string|int|null $canvasX = null,
        string|int|null $canvasY = null,
        int $offsetX = 0,
        int $offsetY = 0,
    ): string {
        $path = $this->path;

        // Resolve / backfill extension via MIME sniff when missing on the model.
        $ext = strtolower($this->extension ?? '');
        if (! $ext && file_exists($path)) {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $ext = explode('/', $finfo->file($path))[1] ?? pathinfo($path, PATHINFO_EXTENSION);
        }
        $ext = strtolower($ext);

        // Animated / vector formats have no meaningful resize — return source.
        if (in_array($ext, ['gif', 'svg', 'svg+xml'], true)) {
            return $path;
        }

        // Normalize dimensions
        $autoW = is_string($width) && strtolower($width) === 'auto';
        $autoH = is_string($height) && strtolower($height) === 'auto';
        $width = $autoW ? 'auto' : (int) ($width ?: $height ?: 0);
        $height = $autoH ? 'auto' : (int) ($height ?: $width ?: 0);
        if ($width === 0 && $height === 0) {
            return $path;
        }

        // Round to nearest step (caches fewer permutations)
        $roundTo = (int) config('files.optimization.round_to', 50);
        if ($rounding && $roundTo > 0) {
            if ($width !== 'auto') {
                $width = (int) (ceil($width / $roundTo) * $roundTo);
            }
            if ($height !== 'auto') {
                $height = (int) (ceil($height / $roundTo) * $roundTo);
            }
        }

        // These come straight from the URL and end up in a file name: only known
        // positions, whole numbers and a plain extension, so that nobody can
        // steer the cache file out of its folder.
        if (! in_array($position, ['contain', 'fill', 'max', 'stretch'], true)) {
            $position = 'cover';
        }
        $canvasX = (int) $canvasX;
        $canvasY = (int) $canvasY;
        $ext = preg_replace('/[^a-z0-9.+_-]/', '', $ext);

        // Build cache key
        $dir = pathinfo($path, PATHINFO_DIRNAME);
        $resizedDir = $dir . '/resized';
        if (! is_dir($resizedDir)) {
            @mkdir($resizedDir, 0755, true);
        }

        $cacheKey = $width . 'x' . $height;
        if ($position !== 'cover') {
            $cacheKey .= '.' . $position;
        }
        if ($quality !== null && $quality > 0 && $quality < 100) {
            $cacheKey .= '.q' . $quality;
        }
        if ($canvasX || $canvasY) {
            $cacheKey .= '.c' . $canvasX . 'x' . $canvasY;
        }
        if ($offsetX || $offsetY) {
            $cacheKey .= '.o' . $offsetX . 'x' . $offsetY;
        }

        $cachedPath = $resizedDir . '/' . basename($path, '.' . $ext) . '.' . $cacheKey . '.' . $ext;
        if ($toWebp && $this->isImage()) {
            $cachedPath .= '.webp';
        }

        // Cache hit — touch mtime for LRU-style cleanup commands.
        if ($cached && file_exists($cachedPath)) {
            @touch($cachedPath);

            return $cachedPath;
        }

        // Write to a temp file and atomically rename into place. A concurrent
        // request must never observe a partially-written cache file, otherwise
        // downstream decoders will serve broken bytes (IDAT CRC errors on PNG,
        // truncated zlib on WebP, etc.).
        $pi = pathinfo($cachedPath);
        $tmpPath = $pi['dirname'] . '/' . $pi['filename']
            . '.tmp-' . bin2hex(random_bytes(4))
            . (isset($pi['extension']) ? '.' . $pi['extension'] : '');

        try {
            // Decompression-bomb / oversized-source guard. Both healCorruptPng()
            // and Spatie's decode below fully rasterize the image (~4 bytes/pixel
            // in GD/ImageMagick), so a very large source can exhaust the PHP
            // memory_limit — an UNCATCHABLE fatal the catch below cannot recover,
            // which 500s the request (GlitchTip "Allowed memory size exhausted").
            // getimagesize() reads only the header, so this is cheap: when the
            // source blows the pixel budget, skip resizing and serve the original.
            $maxMp = (float) config('files.optimization.max_source_megapixels', 40);
            if ($maxMp > 0) {
                $dims = @getimagesize($path);
                if (is_array($dims) && isset($dims[0], $dims[1]) && $dims[0] > 0 && $dims[1] > 0) {
                    $megapixels = ($dims[0] * $dims[1]) / 1_000_000;
                    if ($megapixels > $maxMp) {
                        if (function_exists('logger')) {
                            logger()->warning('laravel-files: source image exceeds resize budget; serving original', [
                                'file'        => $path,
                                'dimensions'  => $dims[0] . 'x' . $dims[1],
                                'megapixels'  => round($megapixels, 1),
                                'budget_mp'   => $maxMp,
                            ]);
                        }

                        return $path;
                    }
                }
            }

            copy($path, $tmpPath);

            // Some PNGs in storage ship with a miscomputed IDAT CRC, or were
            // uploaded truncated. Browsers decode them fine but libpng (used by
            // both GD and ImageMagick) refuses. Make a best-effort attempt to
            // rewrite the tmp file via a lenient decoder before passing to
            // Spatie, so intact-but-pedantically-invalid PNGs still resize.
            if ($ext === 'png') {
                $this->healCorruptPng($tmpPath);
            }

            $fit = match ($position) {
                'contain' => \Spatie\Image\Enums\Fit::Contain,
                'fill'    => \Spatie\Image\Enums\Fit::Fill,
                'max'     => \Spatie\Image\Enums\Fit::Max,
                'stretch' => \Spatie\Image\Enums\Fit::Stretch,
                default   => \Spatie\Image\Enums\Fit::Crop,
            };

            $image = \Spatie\Image\Image::load($tmpPath)
                ->fit(
                    $fit,
                    ($width === 'auto') ? null : (int) $width,
                    ($height === 'auto') ? null : (int) $height,
                );

            if ($canvasX || $canvasY) {
                $cWidth = $canvasX ?: (int) $width;
                $cHeight = $canvasY ?: (int) $height;
                $image->resizeCanvas(
                    $cWidth,
                    $cHeight,
                    \Spatie\Image\Enums\AlignPosition::Center,
                );
            }

            if ($quality !== null && $quality > 0) {
                $image->quality(min(100, max(1, $quality)));
            }

            $image->save($tmpPath);

            rename($tmpPath, $cachedPath);
        } catch (\Throwable $e) {
            if (isset($tmpPath) && file_exists($tmpPath)) {
                @unlink($tmpPath);
            }

            // Unrecoverable decode failure — typically a truncated upload.
            // Fall back to the original bytes so the caller still gets a 200
            // and the browser renders whatever it can, instead of a 500.
            if (function_exists('logger')) {
                logger()->warning('laravel-files: resize failed; serving original as fallback', [
                    'file'  => $path,
                    'size'  => $width . 'x' . $height,
                    'error' => $e->getMessage(),
                ]);
            }

            return $path;
        }

        return $cachedPath;
    }

    /**
     * Attempt to rewrite a PNG file with valid CRCs, using whichever lenient
     * decoder is available. Silently no-ops on failure — the caller will
     * handle that via the normal fallback path.
     */
    protected function healCorruptPng(string $path): void
    {
        if (function_exists('imagecreatefrompng')) {
            $gd = @imagecreatefrompng($path);
            if ($gd !== false) {
                imagesavealpha($gd, true);
                imagepng($gd, $path);
                imagedestroy($gd);

                return;
            }
        }

        // Not covered: the imagick extension is not part of the test environment.
        // @codeCoverageIgnoreStart
        if (class_exists(\Imagick::class)) {
            try {
                $pre = new \Imagick;
                $pre->setOption('png:preserve-corrupt-image', 'true');
                $pre->readImage($path);
                $pre->setImageFormat('png');
                $pre->writeImage($path);
                $pre->clear();
            } catch (\Throwable $e) {
                // Let the main pipeline throw and take the fallback branch.
            }
        }
        // @codeCoverageIgnoreEnd
    }

    /*
    |--------------------------------------------------------------------------
    | Cleanup
    |--------------------------------------------------------------------------
    */

    protected static function booting()
    {
        static::deleting(function (self $file) {
            $file->deleteContents();
            $file->filables()->delete();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Duplication
    |--------------------------------------------------------------------------
    */

    public function duplicate(?string $newName = null): static
    {
        $clone = $this->replicate(['id', 'relativepath']);
        $clone->name = $newName ?? ($this->name . ' (copy)');
        $clone->save();

        if ($this->hasContents()) {
            $clone->putContents($this->getContents());
        }

        return $clone;
    }

    /*
    |--------------------------------------------------------------------------
    | Serialization
    |--------------------------------------------------------------------------
    */

    public function toArray(): array
    {
        $array = parent::toArray();
        $array['url'] = $this->url;
        $array['size_human'] = $this->size_human;

        return $array;
    }
}
