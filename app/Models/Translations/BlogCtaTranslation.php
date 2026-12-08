<?php

declare(strict_types=1);

namespace App\Models\Translations;

use Illuminate\Database\Eloquent\Model;

class BlogCtaTranslation extends Model
{
    /** @var list<string> */
    protected $fillable = [
        'locale',
        'eyebrow',
        'heading',
        'body',
        'button_label',
    ];
}
