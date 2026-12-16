<a class="back" href="<?= site_url('tech') ?>">الرجوع للمنتجات</a>
<?php [$photo, $illustration] = $picture($product); ?>
<div class="columns product-columns">
    <section class="panel">
        <div class="product-art">
            <img src="<?= esc($photo, 'attr') ?>"
                 alt="<?= esc($illustration ? 'صورة توضيحية لفئة المنتج' : $product['name'], 'attr') ?>">
        </div>
        <div class="product-image-labels">
            <p class="category"><?= esc($categories[$product['category']] ?? '') ?></p>
            <?php if ($illustration): ?><small class="image-caption">صورة توضيحية</small><?php endif ?>
        </div>
        <h1><?= esc($product['name']) ?></h1>
        <p><?= esc($product['description']) ?></p>
        <p><strong><?= esc($product['store_name']) ?></strong><br><?= esc($product['city']) ?> · <?= esc($product['address']) ?></p>
        <p class="muted" dir="ltr">SKU <?= esc($product['sku']) ?></p>
    </section>
    <section class="panel">
        <h2>احجز قطعة للاستلام</h2>
        <dl class="amounts">
            <div><dt>السعر</dt><dd><?= $money($product['price_egp']) ?></dd></div>
            <div><dt>المقدم للمحل</dt><dd><?= $money($product['deposit_egp']) ?></dd></div>
            <div><dt>الباقي عند الاستلام</dt><dd><?= $money($product['price_egp'] - $product['deposit_egp']) ?></dd></div>
        </dl>
        <?php if ($product['available'] > 0): ?>
            <p class="muted">متاح <?= (int) $product['available'] ?>. هنحجز لك القطعة لمدة ساعة عشان تبعت مرجع التحويل للمحل.</p>
            <form method="post" action="<?= site_url('tech/product/' . $product['id'] . '/reserve') ?>">
                <?= csrf_field() ?>
                <label for="name">الاسم</label>
                <input id="name" name="name" autocomplete="name" minlength="2" maxlength="120" required>
                <label for="phone">رقم موبايل مصري</label>
                <input id="phone" name="phone" autocomplete="tel" dir="ltr" type="tel" maxlength="24" placeholder="01XXXXXXXXX" required>
                <button>احجز بمقدم</button>
            </form>
        <?php else: ?>
            <p class="alert">القطعة غير متاحة حاليًا.</p>
        <?php endif ?>
    </section>
</div>
