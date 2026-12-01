<?php

declare(strict_types=1);

namespace App\Support\Menu;

/**
 * Appearance controls of a showcase (demo) menu page, built by
 * ShowcaseDemo: the visitor tries layout options and the font pair through
 * the gear panel (layouts/menu → components/menu/demo-panel). The chosen
 * values arrive as `demo[...]` query parameters, are allow-listed and are
 * applied to this page view only; nothing is stored.
 */
final readonly class ThemeDemo
{
    /**
     * @param  list<array{name: string, label: string, value: string, choices: array<string, string>}>  $controls
     * @param  array<string, string>  $hidden  query parameters the form keeps (e.g. lang)
     * @param  array<string, string>  $applied  overrides taken from the request
     */
    public function __construct(
        public string $action,
        public array $controls,
        public array $hidden = [],
        public array $applied = [],
    ) {}

    /**
     * This page with the saved look (demo choices dropped, the language kept).
     */
    public function resetUrl(): string
    {
        return $this->action.($this->hidden === [] ? '' : '?'.http_build_query($this->hidden));
    }

    /**
     * Part of the response ETag: a page with other demo choices is another variant.
     */
    public function signature(): string
    {
        if ($this->applied === []) {
            return '';
        }

        $applied = $this->applied;
        ksort($applied);

        return substr(md5((string) json_encode($applied)), 0, 12);
    }
}
