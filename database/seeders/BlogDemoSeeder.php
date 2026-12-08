<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\BlogCtaStyle;
use App\Enums\BlogCtaTarget;
use App\Enums\BlogPostStatus;
use App\Models\BlogCategory;
use App\Models\BlogCta;
use App\Models\Translations\BlogPostTranslation;
use App\Services\Blog\BlogCategoryService;
use App\Services\Blog\BlogPostService;
use Illuminate\Database\Seeder;

/**
 * Local sample content for the blog (docs/architecture/blog.md): three CTAs,
 * two categories and three posts that use every block type and every CTA
 * placement. Idempotent; never runs in production (DatabaseSeeder).
 */
class BlogDemoSeeder extends Seeder
{
    public function run(BlogPostService $posts, BlogCategoryService $categories): void
    {
        $trial = $this->cta('Deneme — bant', BlogCtaStyle::Banner, BlogCtaTarget::Register, [
            'tr' => ['eyebrow' => '14 gün ücretsiz', 'heading' => 'QR menünüzü bugün yayına alın', 'body' => 'Kredi kartı gerekmez. Menünüzü yükleyin, QR kodunuzu masaya koyun.', 'button_label' => 'Ücretsiz başla'],
            'en' => ['eyebrow' => '14 days free', 'heading' => 'Put your QR menu live today', 'body' => 'No credit card needed. Upload your menu, put the QR code on the table.', 'button_label' => 'Start free'],
        ]);
        $app = $this->cta('Restoran uygulaması — kart', BlogCtaStyle::Card, BlogCtaTarget::ProductsApp, [
            'tr' => ['eyebrow' => 'Kasa · Garson · Mutfak', 'heading' => 'Siparişten mutfağa tek akış', 'body' => 'Garson telefondan sipariş alır, mutfak ekranına düşer, kasada kapanır.', 'button_label' => 'Restoran uygulamasını incele'],
            'en' => ['eyebrow' => 'Till · Waiter · Kitchen', 'heading' => 'One flow from order to kitchen', 'body' => 'Waiters take orders on their phones, the kitchen sees them on screen, the till closes them.', 'button_label' => 'Explore the restaurant app'],
        ]);
        $setup = $this->cta('Kurulum — metin içi', BlogCtaStyle::Inline, BlogCtaTarget::Setup, [
            'tr' => ['heading' => 'Hangi paket ve cihazlar size uygun?', 'body' => 'İki dakikalık kurulum sihirbazı işletmenize göre önerir.', 'button_label' => 'Kurulum sihirbazını aç'],
            'en' => ['heading' => 'Which plan and devices fit you?', 'body' => 'The two-minute setup wizard recommends them for your venue.', 'button_label' => 'Open the setup wizard'],
        ]);

        $guides = $this->category($categories, ['tr' => ['name' => 'Rehberler', 'slug' => 'rehberler'], 'en' => ['name' => 'Guides', 'slug' => 'guides']]);
        $operations = $this->category($categories, ['tr' => ['name' => 'İşletme yönetimi', 'slug' => 'isletme-yonetimi']]);

        $this->post($posts, 'qr-menu-nedir', [
            'status' => BlogPostStatus::Published, 'published_at' => now()->subDays(2), 'is_featured' => true,
            'blog_category_id' => $guides->id, 'right_cta_id' => $trial->id, 'left_cta_id' => $setup->id, 'end_cta_id' => $app->id,
            'translations' => [
                'tr' => [
                    'title' => 'QR menü nedir, kafenize neler kazandırır?',
                    'slug' => 'qr-menu-nedir',
                    'excerpt' => 'Basılı menünün maliyetinden fiyat güncellemelerine, QR menünün kafe ve restoranlara sağladığı somut faydalar.',
                    'body' => [
                        ['type' => 'text', 'data' => ['markdown' => "Misafir masaya oturur, telefonunu QR koda tutar ve menünüz saniyeler içinde açılır. Basit görünse de bu küçük adım işletmenizde birçok şeyi değiştirir.\n\n## Basılı menünün gizli maliyetleri\n\nHer fiyat değişikliği yeni bir baskı demektir. Yıpranan, lekelenen ve kaybolan menüler de cabası.\n\n- Baskı ve tasarım maliyeti\n- Güncel olmayan fiyatlar\n- Tükenen ürünler için **özür dileyen garsonlar**"]],
                        ['type' => 'cta', 'data' => ['cta_id' => $trial->id, 'style' => BlogCtaStyle::Inline->value]],
                        ['type' => 'text', 'data' => ['markdown' => "## Fiyatları saniyeler içinde güncelleyin\n\nPanelden yaptığınız değişiklik bütün masalarda anında görünür. Şube bazında tükendi işaretlemek de bir dokunuş.\n\n### Birden fazla dil\n\nTurist yoğun bölgelerde menünüzü İngilizce ve Arapça da sunabilirsiniz."]],
                        ['type' => 'callout', 'data' => ['tone' => 'tip', 'title' => 'Küçük bir ipucu', 'markdown' => 'QR kodu masanın **oturan kişiye bakan** tarafına koyun; tarama oranı belirgin şekilde artar.']],
                        ['type' => 'quote', 'data' => ['text' => 'Menüyü her ay yeniden bastırmaktan kurtulduk, fiyatı akşam değiştirip sabah unutmuyoruz.', 'cite' => 'Bir kafe sahibi']],
                        ['type' => 'text', 'data' => ['markdown' => "## Garson çağırma ve hesap isteme\n\nMasa QR kodlarıyla misafir tek dokunuşla garson çağırabilir ya da hesabı isteyebilir. Çağrı, o masanın garsonunun telefonuna düşer."]],
                        ['type' => 'cta', 'data' => ['cta_id' => $app->id, 'style' => null]],
                        ['type' => 'faq', 'data' => ['items' => [
                            ['question' => 'QR menü için uygulama indirmek gerekir mi?', 'answer' => 'Hayır. Misafir telefon kamerasıyla kodu okutur, menü tarayıcıda açılır.'],
                            ['question' => 'İnternet kesilirse ne olur?', 'answer' => 'Menü misafirin kendi mobil bağlantısıyla açılır; işletmenizin Wi-Fi\'ı gerekmez.'],
                        ]]],
                    ],
                    'meta_description' => 'QR menünün kafe ve restoranlara sağladığı faydalar: maliyet, anlık fiyat güncelleme, çok dil ve garson çağırma.',
                ],
                'en' => [
                    'title' => 'What is a QR menu and what does it bring your cafe?',
                    'slug' => 'what-is-a-qr-menu',
                    'excerpt' => 'From printing costs to price updates: the concrete benefits of a QR menu for cafes and restaurants.',
                    'body' => [
                        ['type' => 'text', 'data' => ['markdown' => "A guest sits down, points their phone at the QR code and your menu opens in seconds.\n\n## The hidden cost of printed menus\n\nEvery price change means a new print run."]],
                        ['type' => 'cta', 'data' => ['cta_id' => $trial->id, 'style' => null]],
                        ['type' => 'text', 'data' => ['markdown' => "## Update prices in seconds\n\nA change in the panel shows on every table at once."]],
                    ],
                ],
            ],
        ]);

        $this->post($posts, 'garson-cagirma-sistemi', [
            'status' => BlogPostStatus::Published, 'published_at' => now()->subDays(5),
            'blog_category_id' => $operations->id, 'right_cta_id' => $app->id, 'end_cta_id' => $trial->id,
            'translations' => ['tr' => [
                'title' => 'Garson çağırma sistemi ile servis hızını artırmanın 5 yolu',
                'slug' => 'garson-cagirma-sistemi',
                'excerpt' => 'Masadan tek dokunuşla gelen çağrılar, yoğun saatlerde servisinizi nasıl hızlandırır?',
                'body' => [
                    ['type' => 'text', 'data' => ['markdown' => "Yoğun bir cumartesi akşamı el kaldıran misafiri fark etmek her zaman kolay değildir.\n\n## 1. Çağrıyı doğru kişiye iletin\n\nMasanın garsonu varsa çağrı ona gider, yoksa şubedeki tüm garsonlara.\n\n## 2. Hesap isteğini ayrı görün\n\nHesap isteyen masa beklemeye en az tahammül eden masadır."]],
                    ['type' => 'cta', 'data' => ['cta_id' => $setup->id, 'style' => null]],
                    ['type' => 'text', 'data' => ['markdown' => "## 3. Mutfak hazır olduğunda haber alın\n\nMutfak ekranında hazır işaretlenen sipariş, garsonun telefonuna bildirim olarak düşer."]],
                ],
            ]],
        ]);

        $this->post($posts, 'menu-fiyatlandirma', [
            'status' => BlogPostStatus::Published, 'published_at' => now()->subDays(9),
            'blog_category_id' => $guides->id, 'end_cta_id' => $setup->id, 'mobile_bar' => false,
            'translations' => ['tr' => [
                'title' => 'Menü fiyatlandırması: kâr marjını korurken misafiri kaçırmamak',
                'slug' => 'menu-fiyatlandirma',
                'excerpt' => 'Maliyet artışlarını menüye yansıtırken dikkat edilmesi gereken noktalar.',
                'body' => [
                    ['type' => 'text', 'data' => ['markdown' => "## Maliyeti doğru hesaplayın\n\n| Kalem | Pay |\n|---|---|\n| Hammadde | %30 |\n| Personel | %25 |\n| Kira ve giderler | %20 |\n\nBu oranlar işletmeden işletmeye değişir."]],
                    ['type' => 'callout', 'data' => ['tone' => 'warning', 'title' => null, 'markdown' => 'Fiyatı artırdığınız ürünleri menüde öne çıkarmayın; misafir ilk önce onları fark eder.']],
                ],
            ]],
        ]);
    }

    /**
     * @param  array<string, array<string, string>>  $translations
     */
    private function cta(string $name, BlogCtaStyle $style, BlogCtaTarget $target, array $translations): BlogCta
    {
        $cta = BlogCta::query()->firstOrCreate(['name' => $name], ['style' => $style, 'target' => $target, 'is_active' => true]);

        foreach ($translations as $locale => $fields) {
            $cta->translations()->updateOrCreate(['locale' => $locale], $fields);
        }

        return $cta;
    }

    /**
     * @param  array<string, array<string, string>>  $translations
     */
    private function category(BlogCategoryService $categories, array $translations): BlogCategory
    {
        $existing = BlogCategory::query()
            ->whereHas('translations', fn ($query) => $query->where('locale', 'tr')->where('slug', $translations['tr']['slug']))
            ->first();

        return $categories->save($existing, ['is_active' => true, 'translations' => $translations]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function post(BlogPostService $posts, string $slug, array $data): void
    {
        $existing = BlogPostTranslation::query()->where('locale', 'tr')->where('slug', $slug)->first()?->post;

        $posts->save($existing, $data);
    }
}
