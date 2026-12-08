<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\SetupDeviceRole;
use App\Enums\ShopProductKind;
use App\Enums\ShopStockStatus;
use App\Models\ShopProduct;
use App\Models\Translations\ShopProductTranslation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Starter device catalogue for the shop and the setup wizard
 * (docs/architecture/setup-wizard.md § S2). Run on demand:
 *
 *   php artisan db:seed --class=ShopDeviceSeeder
 *
 * Products are created inactive with a placeholder price: a super admin sets
 * the real price and images in /admin and activates them. A product whose
 * Turkish name already exists is skipped, so running it again never
 * duplicates or overwrites what was edited in /admin.
 */
class ShopDeviceSeeder extends Seeder
{
    /** Placeholder (₺1); products stay inactive until the real price is set. */
    private const int PLACEHOLDER_PRICE = 100;

    private const int SUPPLY_DAYS = 5;

    private const int MAX_PER_ORDER = 10;

    /**
     * In display order: within a role the first active product is the one the
     * wizard recommends (reorderable in /admin).
     *
     * @var list<array{role: ?SetupDeviceRole, tr: array{name: string, description: string}, en: array{name: string, description: string}}>
     */
    private const array PRODUCTS = [
        [
            'role' => SetupDeviceRole::PosPc,
            'tr' => [
                'name' => 'POSBANK Dokunmatik Kasa Bilgisayarı',
                'description' => <<<'MD'
                    Kasada sipariş almak, adisyon açmak ve ödeme almak için dokunmatik ekranlı, tek parça POS terminali.

                    - Windows ile çalışır, Menitra Kasa uygulaması **yüklü ve test edilmiş** olarak gelir
                    - Dokunmatik ekran sayesinde fare ve klavye gerekmez
                    - Fiş yazıcısı USB veya ağ üzerinden bağlanır
                    - İnternet kesildiğinde çalışmaya devam eder, bağlantı gelince eşitler

                    Sipariş verildiğinde tedarik edilir; dilersen işletmene eşleştirilmiş olarak gönderilir.
                    MD,
            ],
            'en' => [
                'name' => 'POSBANK Touchscreen POS Terminal',
                'description' => <<<'MD'
                    All-in-one touchscreen POS terminal for taking orders, opening tabs and taking payments at the till.

                    - Runs Windows; ships with the Menitra Till app **installed and tested**
                    - Touchscreen, no mouse or keyboard needed
                    - The receipt printer connects over USB or the network
                    - Keeps working offline and syncs when the connection is back

                    Supplied on order; it can be shipped already paired with your business.
                    MD,
            ],
        ],
        [
            'role' => SetupDeviceRole::ReceiptPrinter,
            'tr' => [
                'name' => 'Xprinter XP-Q805K Fiş Yazıcısı',
                'description' => <<<'MD'
                    Kasada fiş ve adisyon basmak için ekonomik 80 mm termal yazıcı.

                    - 80 mm termal kâğıt, mürekkep veya şerit gerekmez
                    - Otomatik kâğıt kesici
                    - Kasa bilgisayarına bağlanır ve Windows'a tanıtılmış olarak kurulur

                    Sipariş verildiğinde tedarik edilir.
                    MD,
            ],
            'en' => [
                'name' => 'Xprinter XP-Q805K Receipt Printer',
                'description' => <<<'MD'
                    Affordable 80 mm thermal printer for receipts and bills at the till.

                    - 80 mm thermal paper, no ink or ribbon
                    - Automatic paper cutter
                    - Connects to the till computer and is set up in Windows

                    Supplied on order.
                    MD,
            ],
        ],
        [
            'role' => SetupDeviceRole::ReceiptPrinter,
            'tr' => [
                'name' => 'Epson TM-T20III Fiş Yazıcısı',
                'description' => <<<'MD'
                    Yoğun kasalar için dayanıklı, hızlı 80 mm termal fiş yazıcısı.

                    - 80 mm termal kâğıt, mürekkep veya şerit gerekmez
                    - Otomatik kâğıt kesici
                    - Windows sürücüsüyle sorunsuz çalışır; kasa bilgisayarına tanıtılmış olarak kurulur

                    Sipariş verildiğinde tedarik edilir.
                    MD,
            ],
            'en' => [
                'name' => 'Epson TM-T20III Receipt Printer',
                'description' => <<<'MD'
                    Durable, fast 80 mm thermal receipt printer for busy tills.

                    - 80 mm thermal paper, no ink or ribbon
                    - Automatic paper cutter
                    - Reliable Windows driver; set up on the till computer

                    Supplied on order.
                    MD,
            ],
        ],
        [
            'role' => SetupDeviceRole::KitchenDisplay,
            'tr' => [
                'name' => 'NiPoGi Mini PC (Mutfak Ekranı)',
                'description' => <<<'MD'
                    Mutfak ekranı için küçük ve sessiz bilgisayar. Bir monitöre bağlanır, siparişleri mutfakta anlık gösterir.

                    - Windows ile çalışır, Menitra Kasa uygulaması mutfak modunda **yüklü ve test edilmiş** olarak gelir
                    - Monitörün arkasına veya duvara monte edilebilir
                    - Ekran ayrıca gerekir (ASUS monitörle birlikte alınabilir)

                    Sipariş verildiğinde tedarik edilir; dilersen işletmene eşleştirilmiş olarak gönderilir.
                    MD,
            ],
            'en' => [
                'name' => 'NiPoGi Mini PC (Kitchen Display)',
                'description' => <<<'MD'
                    Small, quiet computer for the kitchen display. Connects to a monitor and shows orders in the kitchen as they come in.

                    - Runs Windows; ships with the Menitra Till app in kitchen mode **installed and tested**
                    - Mounts behind the monitor or on the wall
                    - Needs a screen (available with the ASUS monitor)

                    Supplied on order; it can be shipped already paired with your business.
                    MD,
            ],
        ],
        [
            'role' => null,
            'tr' => [
                'name' => 'ASUS Monitör',
                'description' => <<<'MD'
                    Mutfak ekranı için monitör. Mini PC'ye HDMI ile bağlanır.

                    - Siparişleri mutfakta herkesin görebileceği boyutta gösterir
                    - NiPoGi Mini PC ile birlikte mutfak ekranı olarak kullanılır

                    Sipariş verildiğinde tedarik edilir.
                    MD,
            ],
            'en' => [
                'name' => 'ASUS Monitor',
                'description' => <<<'MD'
                    Monitor for the kitchen display. Connects to the mini PC over HDMI.

                    - Shows orders at a size the whole kitchen can read
                    - Used with the NiPoGi Mini PC as the kitchen display

                    Supplied on order.
                    MD,
            ],
        ],
        [
            'role' => SetupDeviceRole::KitchenPrinter,
            'tr' => [
                'name' => 'Epson TM-T20III Mutfak Yazıcısı',
                'description' => <<<'MD'
                    Siparişleri mutfağa fiş olarak basan dayanıklı 80 mm termal yazıcı.

                    - Ağ (Ethernet) bağlantısıyla mutfağa kurulur, kasadan gelen siparişleri basar
                    - 80 mm termal kâğıt, otomatik kâğıt kesici
                    - Mutfak ekranı yerine veya onunla birlikte kullanılabilir

                    Sipariş verildiğinde tedarik edilir.
                    MD,
            ],
            'en' => [
                'name' => 'Epson TM-T20III Kitchen Printer',
                'description' => <<<'MD'
                    Durable 80 mm thermal printer that prints orders as tickets in the kitchen.

                    - Installed in the kitchen over the network (Ethernet), prints the orders sent from the till
                    - 80 mm thermal paper, automatic paper cutter
                    - Use it instead of, or together with, a kitchen display

                    Supplied on order.
                    MD,
            ],
        ],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            $sort = (int) ShopProduct::query()->max('sort_order');

            foreach (self::PRODUCTS as $entry) {
                $exists = ShopProductTranslation::query()
                    ->where('locale', 'tr')
                    ->where('name', $entry['tr']['name'])
                    ->exists();

                if ($exists) {
                    continue;
                }

                $product = ShopProduct::query()->create([
                    'kind' => ShopProductKind::Device,
                    'setup_role' => $entry['role'],
                    'stock_status' => ShopStockStatus::OnOrder,
                    'supply_days' => self::SUPPLY_DAYS,
                    'price_amount' => self::PLACEHOLDER_PRICE,
                    'is_personalized' => false,
                    'max_per_order' => self::MAX_PER_ORDER,
                    'is_active' => false,
                    'sort_order' => ++$sort,
                ]);

                foreach (['tr', 'en'] as $locale) {
                    $product->translations()->create([
                        'locale' => $locale,
                        'name' => $entry[$locale]['name'],
                        'description' => $entry[$locale]['description'],
                    ]);
                }
            }
        });
    }
}
