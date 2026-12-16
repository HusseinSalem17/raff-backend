<?php
$titles = [
    'catalog' => 'سوق التكنولوجيا',
    'product' => $product['name'] ?? '',
    'reservation' => 'متابعة الحجز',
    'vendor' => 'إدارة المحل',
];
$statusLabels = [
    'awaiting_transfer' => 'في انتظار التحويل',
    'under_review' => 'المحل بيراجع التحويل',
    'confirmed' => 'المحل أكد المقدم',
    'rejected' => 'التحويل مرفوض',
    'collected' => 'تم الاستلام',
];
$money = static fn ($amount) => number_format((int) $amount) . ' ج.م';
$picture = static function (array $item) use ($categories): array {
    $file = $item['image_file'] ?? '';
    $path = 'public/uploads/tech-products/' . $file;
    if (preg_match('/^[a-f0-9]{32}\\.(jpg|png|webp)$/D', $file) && is_file(FCPATH . $path)) {
        return [base_url($path), false];
    }

    $category = isset($categories[$item['category'] ?? '']) ? $item['category'] : 'accessories';
    $path = 'public/tech-market/categories/' . $category;
    return [base_url(is_file(FCPATH . $path . '.webp') ? $path . '.webp' : $path . '.png'), true];
};

?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title><?= esc($titles[$screen]) ?> | Raff</title>
    <link rel="stylesheet" href="<?= esc(base_url('public/tech-market/market.css') . '?v=' . filemtime(FCPATH . 'public/tech-market/market.css'), 'attr') ?>">
</head>
<body>
<?php if (!$embedded): ?>
<header class="top">
    <nav class="wrap" aria-label="التنقل">
        <a class="brand" href="<?= site_url('tech') ?>"><img src="<?= base_url('public/uploads/site/raff-logo.svg') ?>" alt="Raff"><img class="owner" src="<?= base_url('public/tech-market/ctrl-owner.png') ?>" alt="by CTRL"></a>
        <div class="links">
            <a href="<?= site_url('tech') ?>">المنتجات</a>
            <a href="<?= site_url('partner/tech-market') ?>">إدارة المحل</a>
            <a class="outline" href="<?= site_url('auth/create_user') ?>">سجّل محلك</a>
        </div>
    </nav>
</header>
<?php endif ?>
<main class="wrap layout">
    <?php if ($error): ?><p class="alert error" role="alert"><?= esc($error) ?></p><?php endif ?>
    <?php if ($notice): ?><p class="alert" role="status"><?= esc($notice) ?></p><?php endif ?>
    <?php require __DIR__ . '/' . $screen . '.php'; ?>
</main>
<footer class="wrap footer">
    <span>© <?= date('Y') ?> Raff</span>
    <a class="footer-credit" href="https://ctrl-combo-website.onrender.com/" aria-label="من تطوير CTRL">
        <span>من تطوير</span>
        <img src="<?= base_url('public/tech-market/ctrl-owner.png') ?>" alt="CTRL" width="76">
    </a>
</footer>
</body>
</html>
