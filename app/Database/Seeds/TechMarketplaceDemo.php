<?php

namespace App\Database\Seeds;

use CodeIgniter\Database\Seeder;

class TechMarketplaceDemo extends Seeder
{
    public function run()
    {
        if (!is_cli() || !env('LOCAL_DEVELOPMENT', false) || $this->db->getDatabase() !== 'edemand_local') {
            throw new \RuntimeException('This seeder requires the local demo database.');
        }

        $shops = [
            3 => ['تك ستور القاهرة (تجريبي)', 'القاهرة', 'وسط البلد'],
            100 => ['ديجيتال إسكندرية (تجريبي)', 'الإسكندرية', 'سموحة'],
            101 => ['جيزة إلكترونكس (تجريبي)', 'الجيزة', 'الدقي'],
        ];
        $listings = [
            [3, 'IPH15-128-BK', 'Apple iPhone 15 128 GB', 'phones', 'لون أسود، نسخة 128 جيجابايت.', 36900, 1000, 4],
            [3, 'A55-256', 'Samsung Galaxy A55 256 GB', 'phones', 'شاشة AMOLED، ذاكرة 8 جيجابايت.', 17600, 600, 7],
            [3, 'IPAD10-64-WIFI', 'Apple iPad 10 64 GB Wi‑Fi', 'tablets', 'شاشة 10.9 بوصة، لون فضي.', 19800, 600, 2],
            [3, 'ANK-20W-C', 'Anker USB‑C 20 W', 'accessories', 'شاحن حائط USB‑C بتقنية Power Delivery.', 750, 100, 16],
            [3, 'UG-HUB-6', 'UGREEN USB‑C Hub 6‑in‑1', 'accessories', 'موزع USB‑C يدعم HDMI وUSB وقراءة كروت الذاكرة.', 1700, 150, 1],
            [3, 'PS5-SLIM-DISC', 'PlayStation 5 Slim Disc', 'gaming', 'نسخة قارئ الأقراص مع وحدة تحكم DualSense.', 29800, 1000, 1],
            [100, 'MBA-M2-8-256', 'MacBook Air M2 13″', 'laptops', 'ذاكرة 8 جيجابايت وتخزين SSD بسعة 256 جيجابايت.', 43900, 1500, 3],
            [100, 'V15-I5-8-512', 'Lenovo V15 Core i5', 'laptops', 'شاشة 15.6 بوصة، ذاكرة 8 جيجابايت وتخزين 512 جيجابايت.', 21800, 750, 6],
            [100, 'TAB-A9-64', 'Samsung Galaxy Tab A9 64 GB', 'tablets', 'شاشة 8.7 بوصة وذاكرة 4 جيجابايت.', 6900, 300, 5],
            [100, 'G305-BK', 'Logitech G305 LIGHTSPEED', 'accessories', 'ماوس لاسلكي للألعاب باللون الأسود.', 1950, 150, 10],
            [100, 'SN770-1TB', 'WD Black SN770 1 TB', 'components', 'وحدة تخزين M.2 NVMe PCIe 4.0.', 4100, 250, 8],
            [101, 'RN13-256', 'Xiaomi Redmi Note 13 256 GB', 'phones', 'ذاكرة 8 جيجابايت وشاشة AMOLED.', 9600, 350, 8],
            [101, 'HP15-R5-16-512', 'HP 15 Ryzen 5', 'laptops', 'ذاكرة 16 جيجابايت وتخزين SSD بسعة 512 جيجابايت.', 23900, 900, 4],
            [101, 'HYP-DDR4-16', 'Kingston FURY DDR4 16 GB', 'components', 'ذاكرة مكتبية بسرعة 3200 MT/s.', 1850, 150, 12],
            [101, 'XBOX-CTRL', 'Xbox Wireless Controller', 'gaming', 'وحدة تحكم لاسلكية باللون الأسود.', 3150, 200, 5],
            [101, 'JBL-T520BT', 'JBL Tune 520BT', 'accessories', 'سماعة Bluetooth على الأذن.', 1990, 150, 0],
            [3, 'S24-256', 'Samsung Galaxy S24 256 GB', 'phones', 'نسخة 256 جيجابايت باللون الأسود.', 31800, 1000, 5],
            [3, 'XIA-PAD6-128', 'Xiaomi Pad 6 128 GB', 'tablets', 'تابلت للاستخدام اليومي مع شاشة 11 بوصة.', 13900, 450, 4],
            [3, 'SSD-T7-1TB', 'Samsung T7 Portable SSD 1 TB', 'components', 'وحدة تخزين محمولة بتوصيل USB‑C.', 5150, 250, 9],
            [100, 'DELL-3520-512', 'Dell Inspiron 15 512 GB', 'laptops', 'لابتوب بشاشة 15.6 بوصة وتخزين SSD.', 25200, 800, 5],
            [100, 'DUALSENSE-W', 'Sony DualSense Controller', 'gaming', 'وحدة تحكم لاسلكية باللون الأبيض.', 3750, 220, 7],
            [100, 'CABLE-USB-C-2M', 'Belkin USB‑C Cable 2 m', 'accessories', 'كابل شحن USB‑C بطول مترين.', 650, 80, 18],
            [101, 'IPH13-128', 'Apple iPhone 13 128 GB', 'phones', 'نسخة 128 جيجابايت باللون الأزرق.', 24500, 750, 4],
            [101, 'ASUS-VIVO-16', 'ASUS Vivobook 16', 'laptops', 'لابتوب بشاشة 16 بوصة للعمل والدراسة.', 26600, 850, 3],
        ];

        $this->db->transException(true)->transStart();
        foreach ($shops as $vendor => [$name, $city, $address]) {
            if (!$this->db->table('partner_details')->where(['partner_id' => $vendor, 'is_approved' => 1])->countAllResults()) {
                throw new \RuntimeException("Missing approved demo vendor $vendor.");
            }
            $this->db->table('tech_stores')->ignore(true)->insert([
                'vendor_id' => $vendor,
                'name' => $name,
                'city' => $city,
                'address' => $address,
                'transfer_instructions' => 'حجز تجريبي. استخدم مرجع تحويل مثل DEMO-12345 للتجربة. متحوّلش فلوس حقيقية.',
            ]);
        }
        foreach ($listings as [$vendor, $sku, $name, $category, $description, $price, $deposit, $stock]) {
            $this->db->table('tech_products')->ignore(true)->insert([
                'vendor_id' => $vendor, 'sku' => $sku, 'name' => $name, 'category' => $category,
                'description' => $description, 'price_egp' => $price, 'deposit_egp' => $deposit, 'stock' => $stock,
            ]);
        }
        $this->db->transComplete();
    }
}
