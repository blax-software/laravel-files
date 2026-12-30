<?php

namespace Blax\Files\Tests\Unit;

use Blax\Files\FilesServiceProvider;
use Blax\Files\Models\Filable;
use Blax\Files\Models\File;
use Blax\Files\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Workbench\App\Models\Article;

class AppFile extends File {}

class AppFilable extends Filable {}

/** Registered while a web request is served; own class, own publish list. */
class WebRequestProvider extends FilesServiceProvider {}

class FilesServiceProviderTest extends TestCase
{
    protected function useAppModels($app): void
    {
        $app['config']->set('files.models', ['file' => AppFile::class, 'filable' => AppFilable::class]);
    }

    protected function withoutWarehouse($app): void
    {
        $app['config']->set('files.warehouse.enabled', false);
    }

    #[DefineEnvironment('useAppModels')]
    public function test_a_file_model_with_another_class_name_can_be_attached_and_deleted()
    {
        $article = Article::create(['title' => 'A']);

        $file = $article->uploadFileFromContents('text', 'one', as: 'document');

        $this->assertInstanceOf(AppFile::class, $file);
        $this->assertTrue($article->fileAs('document')->is($file));
        $this->assertSame(0, AppFile::orphaned()->count());

        $file->delete();
        $this->assertSame(0, Filable::count());
    }

    #[DefineEnvironment('useAppModels')]
    public function test_the_container_gives_out_the_configured_models()
    {
        $this->assertInstanceOf(AppFile::class, $this->app->make(File::class));
        $this->assertInstanceOf(AppFilable::class, $this->app->make(Filable::class));
    }

    public function test_the_container_gives_out_the_package_models_by_default()
    {
        $this->assertSame(File::class, $this->app->make(File::class)::class);
        $this->assertSame(Filable::class, $this->app->make(Filable::class)::class);
    }

    #[DefineEnvironment('withoutWarehouse')]
    public function test_the_warehouse_route_can_be_switched_off()
    {
        $file = File::create(['name' => 'one'])->putContents('x');

        $this->get('warehouse/'.$file->id)->assertNotFound();
        $this->assertFalse($this->app['router']->has('files.warehouse'));
        $this->assertTrue($this->app['router']->has('files.upload'));
    }

    public function test_published_migrations_keep_their_file_names()
    {
        $published = ServiceProvider::pathsToPublish(FilesServiceProvider::class, 'files-migrations');

        $this->assertCount(2, $published);
        foreach ($published as $from => $to) {
            $this->assertSame(database_path('migrations/'.basename($from)), $to);
        }
        $this->assertSame(
            [config_path('files.php')],
            array_values(ServiceProvider::pathsToPublish(FilesServiceProvider::class, 'files-config')),
        );
    }

    public function test_console_only_parts_stay_out_of_web_requests()
    {
        $this->assertArrayHasKey('files:cleanup', $this->app[Kernel::class]->all());

        (fn () => $this->isRunningInConsole = false)->call($this->app);
        $this->app->register(WebRequestProvider::class);

        $this->assertSame([], ServiceProvider::pathsToPublish(WebRequestProvider::class));
        $this->assertTrue($this->app['router']->has('files.warehouse'));
    }
}
