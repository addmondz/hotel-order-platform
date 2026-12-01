<?php

namespace Database\Seeders;

use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Indonesian sample data: hotel supply products priced in whole rupiah,
 * hotel customers across Indonesia and 70+ orders in every state.
 * Business currency IDR, default language Bahasa Indonesia.
 */
class DemoSeeder extends Seeder
{
    public const MARKER = 'demo_seeded';

    /** [sku, name, [[unit, price in rupiah], ...]] */
    public const PRODUCTS = [
        ['HDK-MANDI-70', 'Handuk Mandi 70×140 cm', [['pcs', 65000], ['lusin', 720000]]],
        ['HDK-TANGAN-40', 'Handuk Tangan 40×70 cm', [['pcs', 25000], ['lusin', 270000]]],
        ['HDK-KOLAM-90', 'Handuk Kolam Renang 90×180 cm', [['pcs', 85000]]],
        ['HDK-KESET', 'Keset Kaki Handuk 50×70 cm', [['pcs', 32000]]],
        ['SPR-KING', 'Sprei King 180×200 cm', [['pcs', 285000]]],
        ['SPR-SINGLE', 'Sprei Single 120×200 cm', [['pcs', 185000]]],
        ['SRB-BANTAL', 'Sarung Bantal Katun', [['pcs', 35000], ['lusin', 390000]]],
        ['BTL-DACRON', 'Bantal Hotel Dacron', [['pcs', 125000]]],
        ['BDC-DUVET', 'Bed Cover Duvet Putih', [['pcs', 425000]]],
        ['AMN-KOTAK-STD', 'Kotak Amenitas Standar', [['pak 50', 150000]]],
        ['AMN-KOTAK-PRM', 'Kotak Amenitas Premium', [['pak 50', 450000]]],
        ['AMN-SIKAT', 'Sikat Gigi & Pasta Sachet', [['pak 100', 175000]]],
        ['SBN-BATANG', 'Sabun Batang 25 g', [['karton 500', 425000]]],
        ['SBN-CAIR-5L', 'Sabun Cair Dispenser 5 L', [['jeriken', 165000]]],
        ['SMP-30ML', 'Sampo Botol 30 ml', [['karton 200', 380000]]],
        ['TSU-TOILET', 'Tisu Toilet 2 Ply', [['pak 10', 48000], ['karton 100', 450000]]],
        ['TSU-WAJAH', 'Tisu Wajah 250 Lembar', [['pak', 18000]]],
        ['SDL-HOTEL', 'Sandal Hotel Putih', [['pak 100', 350000]]],
        ['AIR-600ML', 'Air Mineral 600 ml', [['karton 24', 52000]]],
        ['AIR-GALON', 'Air Galon 19 L', [['galon', 22000]]],
        ['KPI-SACHET', 'Kopi Sachet', [['pak 50', 95000]]],
        ['TEH-CELUP', 'Teh Celup', [['pak 100', 45000]]],
        ['GLA-STIK', 'Gula Stik 8 g', [['pak 100', 38000]]],
        ['DTG-5KG', 'Deterjen Bubuk 5 kg', [['sak', 135000]]],
        ['PBR-LANTAI-4L', 'Pembersih Lantai 4 L', [['jeriken', 78000]]],
        ['PBR-KACA', 'Pembersih Kaca 500 ml', [['botol', 22000]]],
        ['KTG-SAMPAH', 'Kantong Sampah 60×100 cm', [['pak 50', 42000]]],
        ['PWG-RUANG', 'Pewangi Ruangan Semprot', [['botol', 35000]]],
    ];

    /** [name, phone, notes] — fictional businesses. */
    public const CUSTOMERS = [
        ['Hotel Kenanga Jakarta', '+62 21 3192 4410', 'Jl. Cikini Raya, Jakarta Pusat. Antar sebelum pukul 10.00.'],
        ['Wisma Cempaka Menteng', '+62 812-8834-2201', 'Jakarta Pusat. Tagihan ke bagian keuangan.'],
        ['Villa Kemuning Seminyak', '+62 361 473 9902', 'Seminyak, Bali. Terima barang di pintu belakang.'],
        ['Hotel Bougenville Ubud', '+62 813-3790-5512', 'Ubud, Gianyar, Bali.'],
        ['Penginapan Lembang Asri', '+62 22 278 6610', 'Lembang, Bandung Barat.'],
        ['Hotel Braga Heritage', '+62 811-2204-7781', 'Jl. Braga, Bandung.'],
        ['Griya Malioboro Inn', '+62 274 512 330', 'Dekat Malioboro, Yogyakarta.'],
        ['Hostel Prawirotaman', '+62 856-4321-9087', 'Prawirotaman, Yogyakarta. Bayar transfer BCA.'],
        ['Hotel Tunjungan Suites', '+62 31 534 8820', 'Jl. Tunjungan, Surabaya.'],
        ['Hotel Kota Lama Semarang', '+62 24 354 1172', 'Kawasan Kota Lama, Semarang.'],
        ['Homestay Tuktuk Samosir', '+62 852-7612-4430', 'Tuktuk Siadong, Danau Toba.'],
        ['Losmen Senggigi Indah', '+62 819-0745-3318', 'Senggigi, Lombok Barat.'],
        ['QA Test Hotel A', '+62 812-0000-0001', 'Akun uji QA (qa.hotel.a). Aman untuk diubah.'],
        ['QA Test Hotel B', '+62 812-0000-0002', 'Akun uji QA (qa.hotel.b). Aman untuk diubah.'],
    ];

    public const ORDER_COUNT = 72;

    public function run(): void
    {
        DB::transaction(function () {
            $this->call(OwnerSeeder::class);
            $owner = User::where('username', OwnerSeeder::EMAIL)->lockForUpdate()->firstOrFail();
            if ($owner->isHotel()) {
                throw new RuntimeException('The demo orders require a staff admin account.');
            }

            // The audit marker survives edits to sample names, SKUs, notes and statuses.
            if (DB::table('order_events')->where('action', self::MARKER)->exists()) {
                return;
            }
            $currency = DB::table('settings')->where('key', 'currency')->value('value');
            if ($currency !== null && $currency !== 'IDR' && (DB::table('product_units')->exists() || DB::table('orders')->exists())) {
                throw new RuntimeException('The demo data is priced in rupiah. Switch the business currency to IDR before seeding it.');
            }
            DB::table('settings')->updateOrInsert(['key' => 'currency'], ['value' => 'IDR']);
            DB::table('settings')->updateOrInsert(['key' => 'language'], ['value' => 'id']);

            mt_srand(20261201);
            $products = [];
            foreach (self::PRODUCTS as [$sku, $name, $units]) {
                $id = DB::table('products')->insertGetId(['sku' => $sku, 'name' => $name, 'active' => true]);
                foreach ($units as [$unit, $price]) {
                    $unitId = DB::table('product_units')->insertGetId(['product_id' => $id, 'unit' => $unit, 'price' => $price * Money::SCALE]);
                    $products[] = ['id' => $id, 'unit_id' => $unitId, 'name' => $name, 'unit' => $unit, 'price' => $price];
                }
            }
            $customers = [];
            foreach (self::CUSTOMERS as [$name, $phone, $notes]) {
                $customers[] = ['id' => DB::table('customers')->insertGetId(['name' => $name, 'phone' => $phone, 'notes' => $notes]), 'name' => $name, 'phone' => $phone];
            }

            // Agreed rates: 5–10% off a few products for regular customers, rounded to Rp 500.
            $prices = [];
            foreach (array_slice($customers, 0, 8) as $i => $customer) {
                foreach ([($i * 3) % count($products), ($i * 5 + 2) % count($products), ($i * 7 + 4) % count($products)] as $k) {
                    $p = $products[$k];
                    $price = (int) (round($p['price'] * (100 - 5 - ($i % 6)) / 100 / 500) * 500);
                    $prices[$customer['id']][$p['unit_id']] = $price;
                    DB::table('customer_prices')->insertOrIgnore(['customer_id' => $customer['id'], 'product_unit_id' => $p['unit_id'], 'price' => $price * Money::SCALE]);
                }
            }

            $qa = $this->qaAccounts($customers);

            // Orders over the last ~4 months, oldest first so ids follow dates.
            $now = CarbonImmutable::now('UTC');
            $firstOrder = null;
            $plan = $this->statusPlan();
            $qaSeen = [];
            for ($n = 0; $n < self::ORDER_COUNT; $n++) {
                $state = $plan[$n];
                $daysAgo = (int) round((self::ORDER_COUNT - 1 - $n) * 118 / (self::ORDER_COUNT - 1));
                $at = $now->subDays($daysAgo)->setTime(1 + ($n * 7) % 10, ($n * 13) % 60)->min($now);
                $customer = $customers[($n * 5 + intdiv($n, 7)) % count($customers)];
                $isQa = str_starts_with($customer['name'], 'QA Test Hotel');
                $portal = $qa !== [] && $isQa && $n % 2 === 0;
                // QA hotels get one of every state so testers always have open, unpaid, part-paid and paid orders.
                if ($isQa && $state !== 'cancelled') {
                    $qaSeen[$customer['name']] = ($qaSeen[$customer['name']] ?? -1) + 1;
                    $state = ['paid', 'unpaid', 'partial', 'open'][$qaSeen[$customer['name']] % 4];
                }
                $lines = [];
                $picked = [];
                $count = 1 + ($n * 3) % 5;
                for ($l = 0; $l < $count; $l++) {
                    $k = ($n * 11 + $l * 7) % count($products);
                    if (isset($picked[$k])) {
                        continue;
                    }
                    $picked[$k] = true;
                    $p = $products[$k];
                    $qty = $this->quantityFor($p['unit'], $n + $l);
                    $price = $prices[$customer['id']][$p['unit_id']] ?? $p['price'];
                    $lines[] = [
                        'position' => count($lines), 'product_id' => $p['id'], 'product_name' => $p['name'],
                        'unit' => $p['unit'], 'quantity' => $qty * 1000, 'unit_price' => $price * Money::SCALE,
                        'line_total' => $qty * $price * Money::SCALE,
                    ];
                }
                $id = $this->createOrder($owner->id, $portal ? ($qa[$customer['name']] ?? $owner->id) : $owner->id, $customer, $state, $lines, $at, $portal, $n);
                $firstOrder ??= $id;
            }

            DB::table('order_events')->insert([
                'order_id' => $firstOrder, 'user_id' => $owner->id, 'action' => self::MARKER, 'happened_at' => $now->toDateTimeString(),
            ]);
        });
    }

    /** States in creation order: older orders are settled, the newest are still open. */
    private function statusPlan(): array
    {
        $plan = [];
        for ($n = 0; $n < self::ORDER_COUNT; $n++) {
            $age = 1 - $n / (self::ORDER_COUNT - 1); // 1 = oldest
            $plan[] = match (true) {
                $n % 12 === 5 => 'cancelled',
                $n >= self::ORDER_COUNT - 12 => 'open',
                $age > 0.55 => ($n % 5 === 1 ? 'partial' : 'paid'),
                $age > 0.25 => ['paid', 'partial', 'unpaid', 'partial', 'paid'][$n % 5],
                default => ['unpaid', 'partial', 'unpaid', 'open'][$n % 4],
            };
        }

        return $plan;
    }

    private function quantityFor(string $unit, int $seed): int
    {
        return match (true) {
            $unit === 'pcs' => [6, 10, 12, 20, 24, 30][$seed % 6],
            $unit === 'lusin', str_starts_with($unit, 'karton'), str_starts_with($unit, 'pak') => [1, 2, 3, 4, 5][$seed % 5],
            $unit === 'galon' => [10, 15, 20, 30][$seed % 4],
            default => [2, 3, 4, 6][$seed % 4],
        };
    }

    private function createOrder(int $ownerId, int $creatorId, array $customer, string $state, array $lines, CarbonImmutable $at, bool $portal, int $n): int
    {
        $status = in_array($state, ['paid', 'partial', 'unpaid'], true) ? 'invoiced' : $state;
        $total = array_sum(array_column($lines, 'line_total'));
        $created = $at->toDateTimeString();
        $notes = $portal ? 'Mohon kirim bersama faktur.' : ['', 'Antar ke bagian housekeeping.', 'Konfirmasi via WhatsApp sebelum kirim.', ''][$n % 4];
        $id = DB::table('orders')->insertGetId([
            'customer_id' => $customer['id'], 'customer_name' => $customer['name'], 'customer_phone' => $customer['phone'],
            'status' => $status, 'source' => $portal ? 'portal' : 'staff', 'notes' => $notes, 'portal_notes' => $portal ? $notes : null,
            'total' => $total, 'created_at' => $created, 'updated_at' => $created,
            'created_by' => $creatorId, 'updated_by' => $ownerId, 'revision' => $status === 'open' ? 1 : 2,
        ]);
        DB::table('order_items')->insert(array_map(fn ($line) => $line + ['order_id' => $id], $lines));
        DB::table('order_events')->insert(['order_id' => $id, 'user_id' => $creatorId, 'action' => 'created', 'happened_at' => $created]);

        if ($status === 'open') {
            return $id;
        }
        $issuedAt = $at->addHours(20 + $n % 30)->min(CarbonImmutable::now('UTC'));
        $issued = $issuedAt->toDateTimeString();
        DB::table('order_events')->insert(['order_id' => $id, 'user_id' => $ownerId, 'action' => $status, 'happened_at' => $issued]);
        if ($status === 'cancelled') {
            DB::table('orders')->where('id', $id)->update(['updated_at' => $issued]);

            return $id;
        }
        DB::table('orders')->where('id', $id)->update([
            'invoice_number' => sprintf('INV-%06d', $id), 'issued_at' => $issued, 'issued_by' => $ownerId, 'updated_at' => $issued,
        ]);

        $total = intdiv($total, Money::SCALE); // payment amounts below are worked out in whole rupiah
        $payments = match ($state) {
            'paid' => $n % 3 === 0 ? [intdiv($total, 2000) * 1000, $total - intdiv($total, 2000) * 1000] : [$total],
            'partial' => [max(1000, intdiv($total * (30 + ($n * 7) % 41), 100_000) * 1000)],
            default => [],
        };
        $banks = ['BCA', 'Mandiri', 'BNI', 'BRI'];
        $paidOn = $issuedAt->setTimezone('Asia/Kuala_Lumpur');
        $today = CarbonImmutable::now('Asia/Kuala_Lumpur')->toDateString();
        foreach ($payments as $i => $amount) {
            if ($amount <= 0) {
                continue;
            }
            $day = $paidOn->addDays(3 + $i * 9 + $n % 5)->toDateString();
            DB::table('invoice_payments')->insert([
                'order_id' => $id, 'amount' => $amount * Money::SCALE, 'paid_on' => min($day, $today),
                'reference' => 'TRF '.$banks[($n + $i) % 4].' '.str_pad((string) ((104729 * ($n + 3) + $i) % 1000000), 6, '0', STR_PAD_LEFT),
                'recorded_by' => $ownerId, 'created_at' => $issued,
            ]);
        }

        return $id;
    }

    /**
     * QA logins for testers, created only when QA_PASSWORD is set (12–72 characters).
     * qa.staff is a staff account; qa.hotel.a / qa.hotel.b open the hotel portal
     * for "QA Test Hotel A" / "QA Test Hotel B". Existing passwords are never reset.
     *
     * @return array<string,int> customer name => portal user id
     */
    private function qaAccounts(array $customers): array
    {
        $password = env('QA_PASSWORD');
        if (! is_string($password) || mb_strlen($password) < 12 || strlen($password) > 72) {
            return [];
        }
        $hash = Hash::make($password);
        User::firstOrCreate(['username' => 'qa.staff'], ['password' => $hash]);
        $ids = [];
        foreach (['qa.hotel.a' => 'QA Test Hotel A', 'qa.hotel.b' => 'QA Test Hotel B'] as $username => $hotel) {
            $customerId = collect($customers)->firstWhere('name', $hotel)['id'];
            $user = User::where('username', $username)->first();
            if (! $user) {
                $user = new User;
                $user->username = $username;
                $user->password = $hash;
                $user->customer_id = $customerId;
                $user->save();
            }
            $ids[$hotel] = $user->id;
        }

        return $ids;
    }
}
