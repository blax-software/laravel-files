<?php

namespace Blax\Files\Tests\Unit;

use Blax\Files\Models\File;
use Blax\Files\Tests\TestCase;
use Illuminate\Support\Facades\File as Filesystem;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/** A host without the suggested spatie/image package. */
class FileWithoutImageLibrary extends File
{
    protected static function imageLibraryInstalled(): bool
    {
        return false;
    }
}

/** Real resizing with spatie/image and GD (docs/image-optimization.md). */
class ImageResizingTest extends TestCase
{
    private function png(int $width, int $height): string
    {
        $gd = imagecreatetruecolor($width, $height);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 200, 30, 30));
        ob_start();
        imagepng($gd);

        return ob_get_clean();
    }

    private function image(int $width = 600, int $height = 400, array $attributes = []): File
    {
        return File::create($attributes + ['name' => 'photo'])->putContents($this->png($width, $height));
    }

    /** [width, height, mime] of an image on disk. */
    private function describe(string $path): array
    {
        $info = getimagesize($path);

        return [$info[0], $info[1], $info['mime']];
    }

    private function servedPath(File $file, string $query): string
    {
        return $this->get("warehouse/{$file->id}?{$query}")->assertOk()->baseResponse->getFile()->getPathname();
    }

    private function resizedFiles(File $file): array
    {
        return glob(dirname($file->path).'/resized/*');
    }

    // ─── over the warehouse ────────────────────────────────────────

    #[DataProvider('sizes')]
    public function test_the_warehouse_serves_the_requested_size(string $query, array $expected)
    {
        $file = $this->image();

        $this->assertSame($expected, $this->describe($this->servedPath($file, $query)));
        $this->assertSame([600, 400, 'image/png'], $this->describe($file->path));
    }

    public static function sizes(): array
    {
        return [
            'webp by default' => ['size=300x200', [300, 200, 'image/webp']],
            'one number is a square' => ['size=100', [100, 100, 'image/webp']],
            'missing height is a square' => ['size=100x', [100, 100, 'image/webp']],
            'original format' => ['size=300x200&webp=false', [300, 200, 'image/png']],
            'rounded up to 50' => ['size=280x180', [300, 200, 'image/webp']],
            'exact size' => ['size=280x180&rounding=false', [280, 180, 'image/webp']],
            'cover crops' => ['size=100x300', [100, 300, 'image/webp']],
            'contain keeps the ratio' => ['size=300x300&position=contain', [300, 200, 'image/webp']],
            'fill pads' => ['size=300x300&position=fill', [300, 300, 'image/webp']],
            'max does not enlarge' => ['size=900x900&position=max', [600, 400, 'image/webp']],
            'stretch ignores the ratio' => ['size=300x300&position=stretch', [300, 300, 'image/webp']],
            'canvas around the image' => ['size=100x100&canvasX=400&canvasY=250', [400, 250, 'image/webp']],
            'canvas in one direction' => ['size=100x100&canvasX=400', [400, 100, 'image/webp']],
            'canvas height only' => ['size=100x100&canvasY=250', [100, 250, 'image/webp']],
            'no usable size' => ['size=', [600, 400, 'image/png']],
            'size is not a text' => ['size[]=300', [600, 400, 'image/png']],
            'other values are not texts' => ['size=100&position[]=max&canvasX[]=9&canvasY[]=9', [100, 100, 'image/webp']],
        ];
    }

    public function test_auto_is_proportional_with_contain_and_crops_with_cover()
    {
        $file = $this->image();

        $this->assertSame([300, 200, 'image/webp'], $this->describe($file->resizedPath(300, 'auto', position: 'contain')));
        $this->assertSame([150, 100, 'image/webp'], $this->describe($file->resizedPath('auto', 100, position: 'contain')));
        // Today's behaviour of the default position: the other side keeps the source's length.
        $this->assertSame([300, 400, 'image/webp'], $this->describe($file->resizedPath(300, 'auto')));
        $this->assertSame([600, 100, 'image/webp'], $this->describe($file->resizedPath('auto', 100)));
    }

    public function test_a_lower_quality_makes_a_smaller_file()
    {
        $gd = imagecreatetruecolor(200, 200);
        mt_srand(1);
        for ($i = 0; $i < 40000; $i++) {
            imagesetpixel($gd, $i % 200, intdiv($i, 200), mt_rand(0, 0xFFFFFF));
        }
        ob_start();
        imagejpeg($gd, null, 100);
        $file = File::create(['name' => 'noise', 'extension' => 'jpg'])->putContents(ob_get_clean());

        $low = $this->servedPath($file, 'size=200&quality=10');
        $high = $this->servedPath($file, 'size=200&quality=95');

        $this->assertLessThan(filesize($high), filesize($low));
    }

    public function test_formats_that_can_not_be_resized_are_served_as_they_are()
    {
        $svg = File::create(['name' => 'logo', 'extension' => 'svg', 'type' => 'image/svg+xml'])->putContents('<svg/>');
        $gif = File::create(['name' => 'anim', 'extension' => 'gif', 'type' => 'image/gif'])->putContents('GIF89a');

        $this->assertSame($svg->path, $this->servedPath($svg, 'size=100'));
        $this->assertSame($gif->path, $this->servedPath($gif, 'size=100'));
        $this->assertSame($gif->path, $gif->resizedPath(100, 100));
    }

    public function test_a_size_on_something_that_is_no_image_is_ignored()
    {
        $file = File::create(['name' => 'notes', 'extension' => 'txt'])->putContents('text');

        $this->assertSame($file->path, $this->servedPath($file, 'size=100'));
    }

    public function test_without_spatie_image_the_original_is_served()
    {
        $file = $this->image();
        config(['files.models.file' => FileWithoutImageLibrary::class]);

        $this->assertSame($file->path, $this->servedPath($file, 'size=100'));
    }

    public function test_the_format_is_read_from_the_file_when_the_record_has_none()
    {
        $file = $this->image();
        $file->extension = null;

        $this->assertSame([100, 100, 'image/png'], $this->describe($file->resizedPath(100, 100, toWebp: false)));
    }

    // ─── cache ─────────────────────────────────────────────────────

    public function test_the_same_size_comes_from_the_cache_unless_asked_otherwise()
    {
        $file = $this->image();
        $path = $this->servedPath($file, 'size=100');
        file_put_contents($path, 'cached');
        touch($path, time() - 1000);

        $this->assertSame($path, $this->servedPath($file, 'size=100'));
        $this->assertStringEqualsFile($path, 'cached');
        clearstatcache();
        $this->assertGreaterThan(time() - 100, filemtime($path), 'a hit marks the file as recently used');

        $this->servedPath($file, 'size=100&cached=false');
        $this->assertSame([100, 100, 'image/webp'], $this->describe($path));
    }

    public function test_every_variant_has_its_own_cache_file()
    {
        $file = $this->image();

        $paths = array_map(fn ($query) => $this->servedPath($file, $query), [
            'size=100', 'size=150', 'size=100&position=fill', 'size=100&quality=50',
            'size=100&canvasX=200', 'size=100&x=5', 'size=100&webp=false',
        ]);

        $this->assertCount(7, array_unique($paths));
        $this->assertCount(7, $this->resizedFiles($file), 'no temporary files are left behind');
    }

    public function test_new_contents_replace_the_cached_variants()
    {
        $file = $this->image();
        $this->servedPath($file, 'size=100');

        $gd = imagecreatetruecolor(300, 300);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 0, 0, 255));
        ob_start();
        imagepng($gd);
        $file->putContents(ob_get_clean());

        $served = imagecreatefromwebp($this->servedPath($file, 'size=100'));
        $colour = imagecolorsforindex($served, imagecolorat($served, 50, 50));
        $this->assertGreaterThan(200, $colour['blue']);
        $this->assertLessThan(50, $colour['red']);
    }

    #[DataProvider('storagePaths')]
    public function test_deleting_a_file_deletes_its_variants(string $path)
    {
        $file = $this->image(attributes: ['relativepath' => $path]);
        $this->servedPath($file, 'size=100');
        $this->servedPath($file, 'size=100&webp=false');
        $this->assertCount(2, $this->resizedFiles($file));

        $file->delete();

        $this->assertSame([], $this->resizedFiles($file));
        $this->assertFalse($file->hasContents());
    }

    public static function storagePaths(): array
    {
        return ['path without extension' => ['pictures/one'], 'path with extension' => ['pictures/one.png']];
    }

    // ─── broken and hostile input ──────────────────────────────────

    public function test_a_broken_image_is_served_as_it_is()
    {
        $file = $this->image();
        Storage::disk('local')->put($file->relativepath, substr($this->png(600, 400), 0, 60));

        $this->assertSame($file->path, $this->servedPath($file, 'size=100'));
        $this->assertSame([], $this->resizedFiles($file));
    }

    #[DataProvider('hostileRequests')]
    public function test_a_request_can_not_write_outside_the_cache_folder(string $extension, string $query)
    {
        Storage::disk('local')->makeDirectory('public');
        $file = File::create(['name' => 'x', 'type' => 'image/png', 'extension' => $extension, 'relativepath' => 'a/pic'])
            ->putContents('<?php echo "owned";');

        $this->servedPath($file, $query);

        $written = array_map(
            fn ($found) => $found->getPathname(),
            Filesystem::allFiles(Storage::disk('local')->path('')),
        );
        $this->assertSame([$file->path], $written);
    }

    public static function hostileRequests(): array
    {
        return [
            'position' => ['php', 'size=100&webp=false&position=x/../../../public/shell'],
            'canvas' => ['php', 'size=100&webp=false&canvasX=x/../../../public/shell'],
            'extension' => ['x/../../../public/shell.php', 'size=100&webp=false'],
        ];
    }
}
