<?php

namespace Blax\Files\Tests\Unit;

use Blax\Files\Events\FileAccessed;
use Blax\Files\Events\FileNotFound;
use Blax\Files\Models\File;
use Blax\Files\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Auth\User as Account;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

/** A File model as the docs ask for: the owner reads it, nobody else. */
class OwnerOnlyFile extends File
{
    public function canBeAccessedBy(?Authenticatable $user): bool
    {
        return $user !== null && $user->getAuthIdentifier() == $this->user_id;
    }
}

/** Host app lookup without the package's contract, just invokable. */
class SecretNameResolver
{
    public function __invoke(Request $request): ?File
    {
        return $request->route('identifier') === 'by-name' ? OwnerOnlyFile::firstWhere('name', 'secret') : null;
    }
}

/** GET /warehouse/{identifier}: what is served, and to whom (docs/serving-files.md). */
class WarehouseRouteTest extends TestCase
{
    private function makeFile(array $attributes = [], string $contents = 'content'): File
    {
        return File::create($attributes + ['name' => 'secret', 'user_id' => 1])->putContents($contents);
    }

    private function account(int $id): Account
    {
        return (new Account)->forceFill(['id' => $id]);
    }

    private function gate(): void
    {
        config(['files.access_control.enabled' => true, 'files.models.file' => OwnerOnlyFile::class]);
    }

    public function test_a_file_is_served_by_its_id()
    {
        Event::fake([FileAccessed::class, FileNotFound::class]);
        $file = $this->makeFile();

        $response = $this->get('warehouse/'.$file->id)->assertOk();

        $this->assertSame($file->path, $response->baseResponse->getFile()->getPathname());
        Event::assertDispatched(FileAccessed::class, fn ($event) => $event->file->is($file)
            && $event->request->path() === 'warehouse/'.$file->id);
        Event::assertNotDispatched(FileNotFound::class);
    }

    public function test_the_id_can_come_as_a_query_parameter()
    {
        $file = $this->makeFile();

        $response = $this->get('warehouse?id='.$file->id)->assertOk();

        $this->assertSame($file->path, $response->baseResponse->getFile()->getPathname());
    }

    public function test_an_unknown_identifier_is_a_404_and_reported()
    {
        Event::fake([FileAccessed::class, FileNotFound::class]);

        $this->get('warehouse/nothing/here')->assertNotFound();
        $this->get('warehouse')->assertNotFound();

        Event::assertDispatched(FileNotFound::class, fn ($event) => $event->identifier === 'nothing/here');
        Event::assertDispatched(FileNotFound::class, fn ($event) => $event->identifier === null);
        Event::assertNotDispatched(FileAccessed::class);
    }

    public function test_a_record_without_its_file_on_disk_is_a_404()
    {
        $file = File::create(['name' => 'lost']);

        $this->get('warehouse/'.$file->id)->assertNotFound();
    }

    public function test_paths_that_leave_the_disk_are_not_found()
    {
        file_put_contents(dirname(Storage::disk('local')->path('')).'/outside.txt', 'outside the disk');

        try {
            $this->get('warehouse/../outside.txt')->assertNotFound();
            $this->get('warehouse/storage/../../outside.txt')->assertNotFound();
            $this->get('warehouse?id='.urlencode('../outside'))->assertNotFound();
        } finally {
            @unlink(dirname(Storage::disk('local')->path('')).'/outside.txt');
        }
    }

    // ─── access control ────────────────────────────────────────────

    public function test_only_the_owner_reads_a_file_gated_by_the_configured_model()
    {
        $file = $this->makeFile();
        $this->gate();

        $this->get('warehouse/'.$file->id)->assertForbidden();
        $this->get('warehouse/'.encrypt($file->id))->assertForbidden();
        $this->get('warehouse?id='.$file->id)->assertForbidden();
        $this->actingAs($this->account(2))->get('warehouse/'.$file->id)->assertForbidden();
        $this->actingAs($this->account(1))->get('warehouse/'.$file->id)->assertOk();
    }

    public function test_a_refused_request_is_not_reported_as_an_access()
    {
        Event::fake([FileAccessed::class]);
        $file = $this->makeFile();
        $this->gate();

        $this->get('warehouse/'.$file->id.'?size=100')->assertForbidden();

        Event::assertNotDispatched(FileAccessed::class);
    }

    public function test_a_missing_file_stays_a_404_with_access_control()
    {
        $this->gate();

        $this->get('warehouse/nothing')->assertNotFound();
    }

    public function test_assets_without_a_record_bypass_access_control()
    {
        $this->gate();
        Storage::disk('local')->put('images/logo.svg', '<svg/>');

        $this->get('warehouse/images/logo')->assertOk();
    }

    public function test_a_gated_file_is_still_served_by_its_raw_storage_path()
    {
        // Today's documented behaviour: path lookups yield no record and bypass
        // the check, also when a gated record owns that path.
        $file = $this->makeFile();
        $this->gate();

        $this->get('warehouse/'.$file->relativepath)->assertOk();
    }

    public function test_an_invokable_resolver_replaces_the_lookup()
    {
        $file = $this->makeFile();
        $this->gate();
        config(['files.warehouse.resolver' => SecretNameResolver::class]);

        $this->get('warehouse/by-name')->assertForbidden();
        $this->actingAs($this->account(1))->get('warehouse/by-name')->assertOk();
        $this->actingAs($this->account(1))->get('warehouse/'.$file->id)->assertNotFound();
    }
}
