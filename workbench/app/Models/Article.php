<?php

namespace Workbench\App\Models;

use Blax\Files\Traits\HasFiles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Article extends Model
{
    use HasFactory;
    use HasFiles;

    protected $fillable = ['title'];

    protected static function newFactory()
    {
        return \Workbench\Database\Factories\ArticleFactory::new();
    }
}
