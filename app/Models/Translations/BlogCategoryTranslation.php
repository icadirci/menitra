<?php

declare(strict_types=1);

namespace App\Models\Translations;

use Illuminate\Database\Eloquent\Model;

class BlogCategoryTranslation extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'locale',
        'slug',
        'name',
        'description',
        'meta_title',
        'meta_description',
    ];
}
