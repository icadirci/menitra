<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\MediaType;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Tenant;
use App\Services\Media\MediaCleaner;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Sample photos for the theme showcase businesses (ShowcaseSeeder). Safe for
 * production and for showcase businesses that already exist:
 *
 *   php artisan db:seed --class=ShowcaseImageSeeder --force
 *
 * - Fills only categories and items without an image, matched by their
 *   Turkish name inside each showcase business (own TenantContext); an image
 *   set in the panel is never replaced. Running it again changes nothing.
 * - Files go through MediaCleaner::store() like a panel upload (re-encoded,
 *   EXIF removed, scaled, stored under the tenant's own media directory) and
 *   are removed again if the business's transaction rolls back.
 * - Images live in database/seeders/showcase-images/{slug}/; all are CC0 or
 *   Public Domain Mark (sources in CREDITS.md there). A few items have no
 *   photo on purpose, as on a real menu.
 *
 * Not called by ShowcaseSeeder (tests seed it often); DatabaseSeeder runs it
 * locally after DemoSeeder.
 */
class ShowcaseImageSeeder extends Seeder
{
    public const string DIRECTORY = 'showcase-images';

    /**
     * Business slug => categories / items (Turkish name) => file.
     *
     * @var array<string, array{categories: array<string, string>, items: array<string, string>}>
     */
    public const array IMAGES = [
        'kahve-konagi' => [
            'categories' => [
                'Kahveler' => 'kahveler.jpg',
                'Çaylar' => 'caylar.webp',
                'Tatlılar' => 'tatlilar.jpg',
                'Soğuk içecekler' => 'soguk-icecekler.webp',
                'Kahvaltı tabakları' => 'kahvalti-tabaklari.jpg',
                'Çorbalar' => 'corbalar.jpg',
            ],
            'items' => [
                'Türk Kahvesi' => 'turk-kahvesi.jpg',
                'Menengiç Kahvesi' => 'menengic-kahvesi.jpg',
                'Dibek Kahvesi' => 'dibek-kahvesi.jpg',
                'Latte' => 'latte.jpg',
                'Demleme Çay' => 'demleme-cay.jpg',
                'Ihlamur' => 'ihlamur.webp',
                'Fıstıklı Baklava' => 'fistikli-baklava.jpg',
                'Ev Yapımı Limonata' => 'ev-yapimi-limonata.jpg',
                'Ayran' => 'ayran.jpg',
                'Simit & Peynir Tabağı' => 'simit-peynir-tabagi.jpg',
                'Serpme Kahvaltı (2 kişilik)' => 'serpme-kahvalti-2-kisilik.webp',
                'Mercimek Çorbası' => 'mercimek-corbasi.webp',
            ],
        ],
        'noon' => [
            'categories' => [
                'Kahve' => 'kahve.jpg',
                'Kahvaltı' => 'kahvalti.webp',
                'Öğle' => 'ogle.webp',
            ],
            'items' => [
                'Filtre kahve' => 'filtre-kahve.jpg',
                'Latte' => 'latte.jpg',
                'Buzlu latte' => 'buzlu-latte.jpg',
                'Avokadolu tost' => 'avokadolu-tost.jpg',
                'Tereyağlı kruvasan' => 'tereyagli-kruvasan.jpg',
                'Granola kase' => 'granola-kase.jpg',
                'Yeşil kase' => 'yesil-kase.webp',
                'Domates çorbası' => 'domates-corbasi.webp',
            ],
        ],
        'maison-ardoise' => [
            'categories' => [
                'Başlangıçlar' => 'baslangiclar.jpg',
                'Ana yemekler' => 'ana-yemekler.jpg',
                'Tatlılar' => 'tatlilar.webp',
            ],
            'items' => [
                'Dana tartar' => 'dana-tartar.jpg',
                'Karabiberli dana bonfile' => 'karabiberli-dana-bonfile.jpg',
                'Levrek' => 'levrek.webp',
                'Çikolatalı sufle' => 'cikolatali-sufle.jpg',
                'Peynir tabağı' => 'peynir-tabagi.jpg',
            ],
        ],
        'kiln-coffee' => [
            'categories' => [
                'Espresso' => 'espresso.webp',
                'Fırından' => 'firindan.jpg',
                'Çekirdekler' => 'cekirdekler.webp',
            ],
            'items' => [
                'Flat white' => 'flat-white.webp',
                'Cortado' => 'cortado.jpg',
                'Cold brew' => 'cold-brew.webp',
                'Kruvasan' => 'kruvasan.jpg',
                'Muzlu kek' => 'muzlu-kek.webp',
                'Ember ev harmanı, 250 g' => 'ember-ev-harmani-250-g.jpg',
            ],
        ],
        'petal-bakehouse' => [
            'categories' => [
                'Kekler' => 'kekler.jpg',
                'Kurabiyeler ve makaronlar' => 'kurabiyeler-ve-makaronlar.jpg',
            ],
            'items' => [
                'Ahududulu katlı kek' => 'ahududulu-katli-kek.jpg',
                'Böğürtlenli defne keki' => 'bogurtlenli-defne-keki.webp',
                'Limonlu kek' => 'limonlu-kek.webp',
                'Makaron kutusu (6 adet)' => 'makaron-kutusu-6-adet.webp',
                'Çilekli cupcake' => 'cilekli-cupcake.webp',
            ],
        ],
        'kori-omakase' => [
            'categories' => [
                'Zensai' => 'zensai.webp',
                'Nigiri' => 'nigiri.jpg',
                'Shime' => 'shime.jpg',
                'Kanmi' => 'kanmi.jpg',
            ],
            'items' => [
                'Sakizuke' => 'sakizuke.jpg',
                'Chawanmushi' => 'chawanmushi.jpg',
                'Günün sashimisi' => 'gunun-sashimisi.jpg',
                'Kinmedai' => 'kinmedai.webp',
                'Akami zuke' => 'akami-zuke.webp',
                'Otoro' => 'otoro.jpg',
                'Hotate' => 'hotate.jpg',
                'Uni gunkan' => 'uni-gunkan.webp',
                'Negitoro temaki' => 'negitoro-temaki.jpg',
                'Akadashi' => 'akadashi.jpg',
            ],
        ],
        'lodos-balik' => [
            'categories' => [
                'Soğuk mezeler' => 'soguk-mezeler.webp',
                'Günün balıkları' => 'gunun-baliklari.webp',
                'Sıcak mezeler' => 'sicak-mezeler.jpg',
                'Rakı & şarap' => 'raki-sarap.jpg',
            ],
            'items' => [
                'Haydari' => 'haydari.webp',
                'Acılı ezme' => 'acili-ezme.webp',
                'Fava' => 'fava.webp',
                'Lodos meze tabağı (2–4 kişilik)' => 'lodos-meze-tabagi-24-kisilik.webp',
                'Lüfer (kg)' => 'lufer-kg.jpg',
                'Levrek (kg)' => 'levrek-kg.webp',
                'Çupra (kg)' => 'cupra-kg.jpg',
                'Barbun (kg)' => 'barbun-kg.jpg',
                'Ahtapot ızgara' => 'ahtapot-izgara.webp',
                'Kalamar tava' => 'kalamar-tava.jpg',
                'Kadeh beyaz şarap' => 'kadeh-beyaz-sarap.jpg',
            ],
        ],
        'lumen-rooftop' => [
            'categories' => [
                'İmza kokteyller' => 'imza-kokteyller.webp',
                'Klasikler' => 'klasikler.webp',
                'Alkolsüz' => 'alkolsuz.webp',
                'Atıştırmalıklar' => 'atistirmaliklar.webp',
            ],
            'items' => [
                'Safranlı Negroni' => 'safranli-negroni.jpg',
                'Boğaz Spritz' => 'bogaz-spritz.jpg',
                'Füme İncirli Old Fashioned' => 'fume-incirli-old-fashioned.jpg',
                'Galata Sour' => 'galata-sour.jpg',
                'Gül & Sumak Gimlet' => 'gul-sumak-gimlet.jpg',
                'Mezcal Paloma' => 'mezcal-paloma.webp',
                'Espresso Martini' => 'espresso-martini.jpg',
                'Margarita' => 'margarita.webp',
                'Bahçe Toniği' => 'bahce-tonigi.webp',
                'Dut Şurubu' => 'dut-surubu.jpg',
                'Levrek ceviche' => 'levrek-ceviche.jpg',
                'Trüflü patates' => 'truflu-patates.webp',
            ],
        ],
    ];

    public function run(): void
    {
        $context = app(TenantContext::class);

        foreach (self::IMAGES as $slug => $images) {
            $tenant = Tenant::query()->where('slug', $slug)->first();

            if ($tenant === null) {
                $this->command?->warn("{$slug} does not exist; images skipped.");

                continue;
            }

            $context->set($tenant);

            try {
                DB::transaction(function () use ($tenant, $slug, $images): void {
                    foreach ($images['categories'] as $name => $file) {
                        $this->attach($tenant, MenuCategory::query(), $name, $slug.'/'.$file, MediaType::Category);
                    }

                    foreach ($images['items'] as $name => $file) {
                        $this->attach($tenant, MenuItem::query(), $name, $slug.'/'.$file, MediaType::Item);
                    }
                });
            } finally {
                $context->clear();
            }
        }
    }

    public static function path(string $file): string
    {
        return database_path('seeders/'.self::DIRECTORY.'/'.$file);
    }

    /**
     * @param  Builder<MenuCategory>|Builder<MenuItem>  $query
     */
    private function attach(Tenant $tenant, Builder $query, string $name, string $file, MediaType $type): void
    {
        $models = $query
            ->whereNull('image_path')
            ->whereHas('translations', fn (Builder $translation) => $translation->where('locale', 'tr')->where('name', $name))
            ->get();

        foreach ($models as $model) {
            /** @var Model $model */
            $model->forceFill(['image_path' => $this->store($tenant, $file, $type)])->save();
        }
    }

    /**
     * Stores a copy: the normalizer rewrites the file it is given in place.
     */
    private function store(Tenant $tenant, string $file, MediaType $type): string
    {
        $copy = tempnam(sys_get_temp_dir(), 'showcase');

        if ($copy === false || ! copy(self::path($file), $copy)) {
            throw new \RuntimeException("Showcase image [{$file}] could not be copied.");
        }

        try {
            return app(MediaCleaner::class)->store($tenant, new UploadedFile($copy, basename($file), null, null, true), $type);
        } finally {
            @unlink($copy);
        }
    }
}
