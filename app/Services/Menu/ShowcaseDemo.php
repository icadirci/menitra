<?php

declare(strict_types=1);

namespace App\Services\Menu;

use App\Enums\MenuFontPair;
use App\Enums\MenuTheme;
use App\Http\Middleware\ResolveMenuLocale;
use App\Support\Menu\ThemeDemo;
use App\Support\Menu\ThemeSettings;
use App\Tenancy\ResolvedTenant;
use Illuminate\Http\Request;

/**
 * "Try the look" on the theme showcase menus (config marketing.showcase):
 * visitors change layout options and the font pair of the theme for their
 * own page view through `demo[...]` query parameters.
 *
 * - Only showcase businesses; on any other tenant the parameters are ignored
 *   and no panel is shown.
 * - Only values the theme itself allows (MenuTheme layout defaults and
 *   layoutChoices(), fontPairs()); the result goes through
 *   ThemeSettings::fromStored(), i.e. the same validation as saved settings.
 *   Colours are never taken from the request.
 * - Nothing is stored or cached; the snapshot and the saved settings stay
 *   untouched.
 */
final class ShowcaseDemo
{
    public const string PARAMETER = 'demo';

    public function isShowcase(ResolvedTenant $tenant): bool
    {
        return in_array($tenant->slug, array_values((array) config('marketing.showcase')), true);
    }

    public function apply(Request $request, ResolvedTenant $tenant, MenuTheme $theme, ThemeSettings $settings): ThemeSettings
    {
        if (! $this->isShowcase($tenant)) {
            return $settings;
        }

        $input = $request->query(self::PARAMETER);
        $input = is_array($input) ? $input : [];
        $defaults = $theme->defaults()['layout'];
        $choices = $theme->layoutChoices();
        $fontPairs = array_map(fn (MenuFontPair $pair): string => $pair->value, $theme->fontPairs());

        $layout = $settings->layout;
        $fontPair = $settings->fontPair?->value ?? $theme->defaults()['font_pair'];
        $applied = [];

        foreach ($defaults as $name => $default) {
            $value = $input[$name] ?? null;

            if (! is_string($value)) {
                continue;
            }

            if (is_bool($default) && in_array($value, ['0', '1'], true)) {
                $layout[$name] = $value === '1';
                $applied[$name] = $value;
            } elseif (! is_bool($default) && in_array($value, $choices[$name] ?? [], true)) {
                $layout[$name] = $value;
                $applied[$name] = $value;
            }
        }

        if (is_string($input['font_pair'] ?? null) && in_array($input['font_pair'], $fontPairs, true)) {
            $fontPair = $input['font_pair'];
            $applied['font_pair'] = $fontPair;
        }

        $result = $applied === []
            ? $settings
            : ThemeSettings::fromStored($theme, ['colors' => $settings->colors, 'font_pair' => $fontPair, 'layout' => $layout]);

        return $result->withDemo(new ThemeDemo(
            action: $request->url(),
            controls: $this->controls($theme, $result),
            hidden: $this->hidden($request),
            applied: $applied,
        ));
    }

    /**
     * Category layout first (the option most visitors look for), then the
     * font pair, the theme's own choices and the on/off options.
     *
     * @return list<array{name: string, label: string, value: string, choices: array<string, string>}>
     */
    private function controls(MenuTheme $theme, ThemeSettings $settings): array
    {
        $defaults = $theme->defaults()['layout'];
        $choices = $theme->layoutChoices();
        $onOff = ['1' => __('menu.demo.on'), '0' => __('menu.demo.off')];

        $controls = [[
            'name' => 'category_layout',
            'label' => __('panels.app.theme.layout.category_layout'),
            'value' => (string) $settings->option('category_layout'),
            'choices' => array_combine($choices['category_layout'], array_map(
                fn (string $choice): string => __("menu.demo.category_layout.{$choice}"),
                $choices['category_layout'],
            )),
        ]];

        if (count($theme->fontPairs()) > 1) {
            $controls[] = [
                'name' => 'font_pair',
                'label' => __('menu.demo.font_pair'),
                'value' => (string) $settings->fontPair?->value,
                'choices' => collect($theme->fontPairs())->mapWithKeys(fn (MenuFontPair $pair): array => [$pair->value => $pair->label()])->all(),
            ];
        }

        foreach ($choices as $name => $values) {
            if ($name !== 'category_layout') {
                $controls[] = [
                    'name' => $name,
                    'label' => __("panels.app.theme.layout.{$name}"),
                    'value' => (string) $settings->option($name),
                    'choices' => array_combine($values, array_map(fn (string $value): string => __("panels.app.theme.layout_choices.{$name}.{$value}"), $values)),
                ];
            }
        }

        foreach ($defaults as $name => $default) {
            if (is_bool($default)) {
                $controls[] = [
                    'name' => $name,
                    'label' => __("panels.app.theme.layout.{$name}"),
                    'value' => $settings->option($name) === true ? '1' : '0',
                    'choices' => $onOff,
                ];
            }
        }

        return $controls;
    }

    /**
     * The language the visitor chose is kept when the form is submitted
     * (already validated against the tenant's locales by ResolveMenuLocale).
     *
     * @return array<string, string>
     */
    private function hidden(Request $request): array
    {
        $locale = $request->attributes->get(ResolveMenuLocale::ATTRIBUTE);

        return $request->query('lang') !== null && is_string($locale) && $locale !== '' ? ['lang' => $locale] : [];
    }
}
