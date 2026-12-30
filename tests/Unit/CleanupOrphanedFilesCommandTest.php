<?php

namespace Blax\Files\Tests\Unit;

use Blax\Files\Models\File;
use Blax\Files\Tests\TestCase;
use Illuminate\Support\Str;
use Workbench\App\Models\Article;

/** An app that also uses files outside the pivot protects them in the scope. */
class PinnableFile extends File
{
    public function scopeOrphaned($query)
    {
        return parent::scopeOrphaned($query)->where('name', '!=', 'pinned');
    }
}

class CleanupOrphanedFilesCommandTest extends TestCase
{
    private function makeFile(string $name, int $ageInDays): File
    {
        $file = File::create(['name' => $name])->putContents($name);
        $file->forceFill(['created_at' => now()->subDays($ageInDays)])->save();

        return $file;
    }

    private function names(): array
    {
        return File::orderBy('name')->pluck('name')->all();
    }

    public function test_only_old_files_without_any_attachment_are_deleted()
    {
        $orphan = $this->makeFile('orphan', 31);
        $young = $this->makeFile('young', 29);
        $used = $this->makeFile('used', 400);
        Article::create(['title' => 'A'])->attachFile($used);

        $this->artisan('files:cleanup')->expectsOutput('Deleted 1 file(s).')->assertSuccessful();

        $this->assertSame(['used', 'young'], $this->names());
        $this->assertFalse($orphan->hasContents());
        $this->assertSame('young', $young->getContents());
        $this->assertSame('used', $used->getContents());
    }

    public function test_a_file_stays_until_its_last_attachment_is_gone()
    {
        $file = $this->makeFile('shared', 90);
        [$a, $b] = [Article::create(['title' => 'A']), Article::create(['title' => 'B'])];
        $a->attachFile($file);
        $b->attachFile($file);

        $a->detachFile($file);
        $this->artisan('files:cleanup')->expectsOutput('No orphaned files found.')->assertSuccessful();
        $this->assertTrue($file->hasContents());

        $b->detachFile($file);
        $this->artisan('files:cleanup')->assertSuccessful();
        $this->assertFalse($file->hasContents());
    }

    public function test_the_age_is_configurable()
    {
        $this->makeFile('eight', 8);
        $this->makeFile('six', 6);

        $this->artisan('files:cleanup', ['--days' => 7])->assertSuccessful();

        $this->assertSame(['six'], $this->names());
    }

    public function test_a_dry_run_reports_and_deletes_nothing()
    {
        $file = $this->makeFile('orphan', 31);

        $this->artisan('files:cleanup', ['--dry-run' => true])
            ->expectsOutputToContain('[DRY RUN] Would delete 1 orphaned file(s) older than 30 days')
            ->doesntExpectOutputToContain('Deleted')
            ->assertSuccessful();

        $this->assertTrue($file->fresh()->hasContents());
    }

    public function test_an_unreadable_age_deletes_nothing()
    {
        $this->makeFile('fresh', 1);

        $this->artisan('files:cleanup', ['--days' => 'week'])->assertFailed();

        $this->assertSame(['fresh'], $this->names());
    }

    public function test_one_run_deletes_all_orphans_however_many_there_are()
    {
        $rows = array_map(fn ($i) => [
            'id' => (string) Str::uuid(), 'name' => "f{$i}", 'disk' => 'local',
            'relativepath' => "old/{$i}", 'created_at' => now()->subYear(),
        ], range(1, 1005));
        foreach (array_chunk($rows, 200) as $chunk) {
            File::insert($chunk);
        }

        $this->artisan('files:cleanup')->expectsOutput('Deleted 1005 file(s).')->assertSuccessful();

        $this->assertSame(0, File::count());
    }

    public function test_the_orphaned_scope_of_the_configured_model_decides()
    {
        config(['files.models.file' => PinnableFile::class]);
        $this->makeFile('pinned', 90);
        $this->makeFile('orphan', 90);

        $this->artisan('files:cleanup')->assertSuccessful();

        $this->assertSame(['pinned'], $this->names());
    }
}
