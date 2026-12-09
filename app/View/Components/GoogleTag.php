<?php

declare(strict_types=1);

namespace App\View\Components;

use App\Support\GoogleTag as Tag;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\View\Component;

/**
 * <x-google-tag />: the Google Ads snippet for the <head> (tracking section of
 * layouts.public) plus the cookie consent banner at the end of the body.
 * Placed only on the marketing pages, /register and /email/verify; renders
 * nothing outside production.
 */
final class GoogleTag extends Component
{
    public function __construct(private readonly Tag $tag, private readonly Request $request) {}

    public function shouldRender(): bool
    {
        return app()->isProduction();
    }

    public function render(): View
    {
        $this->tag->markRendered($this->request);

        return view('components.google-tag', ['id' => Tag::ID, 'snippet' => Tag::SNIPPET]);
    }
}
