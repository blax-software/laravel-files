<?php

namespace Workbench\App\Models;

use Blax\Files\Traits\HasFiles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    use HasFactory;
    use HasFiles;

    protected $fillable = ['name', 'email'];

    protected static function newFactory()
    {
        return \Workbench\Database\Factories\UserFactory::new();
    }
}
