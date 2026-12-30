<?php

namespace Blax\Files\Tests\Unit;

use Blax\Files\Events\ChunkUploadProgress;
use Blax\Files\Models\File;
use Blax\Files\Tests\TestCase;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Auth\User as Account;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/**
 * The upload API as a client sees it: POST api/files/upload, chunk/init and
 * chunk/upload (docs/uploading.md).
 */
class FileUploadRoutesTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Sanctum is not installed here; the session guard stands in for it.
        $app['config']->set('files.upload.middleware', ['api', 'auth']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs((new Account)->forceFill(['id' => 7]));
    }

    private function init(int $chunks, array $overrides = []): string
    {
        return $this->postJson('api/files/chunk/init', array_merge([
            'filename' => 'notes.txt',
            'filesize' => 9,
            'total_chunks' => $chunks,
            'mime_type' => 'text/plain',
        ], $overrides))->assertCreated()->json('upload_id');
    }

    private function chunk(string $uploadId, int $index, string $contents)
    {
        return $this->post('api/files/chunk/upload', [
            'upload_id' => $uploadId,
            'chunk_index' => $index,
            'chunk' => UploadedFile::fake()->createWithContent('blob', $contents),
        ], ['Accept' => 'application/json']);
    }

    // ─── single upload ─────────────────────────────────────────────

    public function test_guests_can_not_upload()
    {
        $this->app['auth']->forgetGuards();

        $this->postJson('api/files/upload', ['file' => UploadedFile::fake()->create('a.txt', 1)])->assertUnauthorized();
        $this->postJson('api/files/chunk/init')->assertUnauthorized();
        $this->postJson('api/files/chunk/upload')->assertUnauthorized();
        $this->assertSame(0, File::count());
    }

    public function test_the_shipped_config_protects_every_upload_route_with_sanctum()
    {
        $shipped = require __DIR__.'/../../config/files.php';

        $this->assertSame(['api', 'auth:sanctum'], $shipped['upload']['middleware']);
        foreach (['files.upload', 'files.chunk.init', 'files.chunk.upload'] as $name) {
            $this->assertContains('auth', Route::getRoutes()->getByName($name)->gatherMiddleware());
        }
    }

    public function test_an_upload_is_stored_for_the_user_and_described_in_the_response()
    {
        $response = $this->postJson('api/files/upload', [
            'file' => UploadedFile::fake()->createWithContent('report.txt', str_repeat('a', 1536)),
        ])->assertCreated();

        $file = File::sole();
        $response->assertExactJson([
            'id' => $file->id,
            'name' => 'report',
            'type' => 'text/plain',
            'extension' => 'txt',
            'size' => 1536,
            'size_human' => '1.5 KB',
            'url' => url('warehouse/'.$file->id),
        ]);
        $this->assertSame(str_repeat('a', 1536), $file->getContents());
        $this->assertEquals(7, $file->user_id);
    }

    public function test_an_upload_without_a_file_is_rejected()
    {
        $this->postJson('api/files/upload', ['file' => 'just text'])->assertJsonValidationErrors('file');

        $this->assertSame(0, File::count());
    }

    public function test_a_file_over_the_size_limit_is_rejected()
    {
        config(['files.upload.max_size' => 10]);

        $this->postJson('api/files/upload', ['file' => UploadedFile::fake()->create('big.txt', 11)])
            ->assertJsonValidationErrors('file');
        $this->assertSame(0, File::count());

        $this->postJson('api/files/upload', ['file' => UploadedFile::fake()->create('ok.txt', 10)])->assertCreated();
    }

    public function test_the_type_is_judged_by_content_not_by_the_file_name()
    {
        config(['files.upload.allowed_mimes' => ['png']]);

        // A real UploadedFile: the fake one derives its type from the name.
        $path = tempnam(sys_get_temp_dir(), 'files-test');
        file_put_contents($path, '<html><body>not a picture</body></html>');

        try {
            $this->postJson('api/files/upload', ['file' => new UploadedFile($path, 'photo.png', 'image/png', null, true)])
                ->assertJsonValidationErrors('file');
        } finally {
            @unlink($path);
        }
        $this->assertSame(0, File::count());

        $this->postJson('api/files/upload', ['file' => UploadedFile::fake()->image('photo.png')])->assertCreated();
    }

    public function test_a_name_with_folders_can_not_choose_where_the_file_lands()
    {
        $this->postJson('api/files/upload', [
            'file' => UploadedFile::fake()->createWithContent('../../../public/evil.txt', 'x'),
        ])->assertCreated();

        $file = File::sole();
        $this->assertSame('evil', $file->name);
        $this->assertMatchesRegularExpression('#^files/\d{4}/\d\d/\d\d/[0-9a-f-]{36}$#', $file->relativepath);
        $this->assertSame([$file->relativepath], Storage::disk('local')->allFiles());
    }

    // ─── chunked upload ────────────────────────────────────────────

    public function test_chunk_init_validates_its_input()
    {
        $this->postJson('api/files/chunk/init', ['total_chunks' => 0])
            ->assertJsonValidationErrors(['filename', 'filesize', 'total_chunks']);

        $this->assertSame(0, File::count());
    }

    public function test_chunk_upload_validates_its_input()
    {
        $this->postJson('api/files/chunk/upload', ['chunk_index' => -1])
            ->assertJsonValidationErrors(['upload_id', 'chunk_index']);
    }

    public function test_chunks_sent_out_of_order_become_the_original_file()
    {
        $id = $this->init(3);

        $this->chunk($id, 2, 'CCC')->assertOk()->assertExactJson([
            'upload_id' => $id, 'chunk_index' => 2, 'received' => 1, 'total_chunks' => 3, 'complete' => false,
        ]);
        $this->chunk($id, 0, 'AAA')->assertJson(['received' => 2, 'complete' => false]);
        $this->assertFalse(File::find($id)->hasContents());
        $this->chunk($id, 1, 'BBB')->assertJson(['received' => 3, 'complete' => true]);

        $file = File::find($id);
        $this->assertSame('AAABBBCCC', $file->getContents());
        $this->assertSame(9, $file->size);
        // The temporary chunks are gone, only the file is left.
        $this->assertSame([$file->relativepath], Storage::disk('local')->allFiles());
        $this->chunk($id, 0, 'AAA')->assertNotFound();
    }

    public function test_a_repeated_chunk_does_not_stand_in_for_a_missing_one()
    {
        $id = $this->init(2);

        $this->chunk($id, 0, 'old');
        $this->chunk($id, 0, 'new')->assertJson(['received' => 1, 'complete' => false]);
        $this->chunk($id, 1, '!')->assertJson(['complete' => true]);

        $this->assertSame('new!', File::find($id)->getContents());
    }

    public function test_a_chunk_beyond_the_announced_total_is_refused()
    {
        $id = $this->init(2);

        $this->chunk($id, 0, 'AAA');
        $this->chunk($id, 2, 'ZZZ')->assertUnprocessable();
        $this->assertFalse(File::find($id)->hasContents());

        $this->chunk($id, 1, 'BBB')->assertJson(['received' => 2, 'complete' => true]);
        $this->assertSame('AAABBB', File::find($id)->getContents());
    }

    public function test_chunks_for_an_unknown_upload_are_refused_and_not_stored()
    {
        $this->chunk('../../../escape', 0, 'x')->assertNotFound();

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_chunked_name_with_folders_can_not_choose_where_the_file_lands()
    {
        $id = $this->init(1, ['filename' => '../../public/evil.php', 'extension' => '../../x']);
        $this->chunk($id, 0, 'x')->assertOk();

        $file = File::find($id);
        $this->assertSame('evil', $file->name);
        $this->assertSame([$file->relativepath], Storage::disk('local')->allFiles());
    }

    public function test_an_upload_session_expires_after_24_hours()
    {
        $id = $this->init(1);

        $this->travel(25)->hours();

        $this->chunk($id, 0, 'x')->assertNotFound();
    }

    public function test_size_and_type_limits_apply_to_the_single_upload_only()
    {
        // Documented under "Single File Upload"; the chunked route is for files beyond that limit.
        config(['files.upload.max_size' => 1, 'files.upload.allowed_mimes' => ['png']]);

        $id = $this->init(1, ['filesize' => 5000]);
        $this->chunk($id, 0, str_repeat('x', 5000))->assertJson(['complete' => true]);

        $this->assertSame(5000, File::find($id)->size);
    }

    public function test_every_chunk_broadcasts_its_progress()
    {
        Event::fake([ChunkUploadProgress::class]);
        $id = $this->init(2);

        $this->chunk($id, 1, 'B');
        $this->chunk($id, 0, 'A');

        $seen = Event::dispatched(ChunkUploadProgress::class)->map(fn ($call) => [
            $call[0]->uploadId, $call[0]->chunkIndex, $call[0]->totalChunks, $call[0]->complete,
        ])->all();
        $this->assertSame([[$id, 1, 2, false], [$id, 0, 2, true]], $seen);
    }

    public function test_a_broken_broadcaster_does_not_break_the_upload()
    {
        Event::listen(ChunkUploadProgress::class, fn () => throw new \RuntimeException('socket server is down'));
        $id = $this->init(1);

        $this->chunk($id, 0, 'data')->assertOk()->assertJson(['complete' => true]);

        $this->assertSame('data', File::find($id)->getContents());
    }

    public function test_a_file_finished_by_a_parallel_request_is_left_as_it_is()
    {
        $id = $this->init(1);

        // Another request finishes the same upload right after ours stored its
        // chunk: it writes the file and closes the session.
        Event::listen(KeyWritten::class, function (KeyWritten $event) use ($id) {
            if ($event->key === "chunk_upload:{$id}") {
                File::find($id)->putContents('assembled by the other request');
                cache()->forget($event->key);
            }
        });

        $this->chunk($id, 0, 'late')->assertOk();

        $this->assertSame('assembled by the other request', File::find($id)->getContents());
    }
}
