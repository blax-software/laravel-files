<?php

namespace Blax\Files\Tests\Unit;

use Blax\Files\FilesServiceProvider;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\WithConfig;
use Orchestra\Testbench\TestCase;

/** A fresh install: nothing published, only `php artisan migrate` (docs/installation.md). */
#[WithConfig('database.default', 'fresh')]
#[WithConfig('database.connections.fresh', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''])]
class ShippedMigrationsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [FilesServiceProvider::class];
    }

    public function test_migrate_creates_the_tables_and_can_be_rolled_back()
    {
        $this->artisan('migrate')->assertSuccessful();
        $this->assertTrue(Schema::hasTable('files'));
        $this->assertTrue(Schema::hasTable('filables'));

        $this->artisan('migrate:rollback')->assertSuccessful();
        $this->assertFalse(Schema::hasTable('files'));
        $this->assertFalse(Schema::hasTable('filables'));
    }

    #[DefineEnvironment('withoutPackageMigrations')]
    public function test_an_app_can_keep_the_package_migrations_out()
    {
        $this->artisan('migrate')->assertSuccessful();

        $this->assertFalse(Schema::hasTable('files'));
    }

    protected function withoutPackageMigrations($app): void
    {
        $app['config']->set('files.run_migrations', false);
    }
}
