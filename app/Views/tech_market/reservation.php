<a class="back" href="<?= site_url('tech') ?>">الرجوع للمنتجات</a>
<section class="panel narrow reservation-panel">
    <?php [$photo] = $picture($reservation); ?>
    <header class="reservation-product">
        <div>
            <p class="category">متابعة الحجز</p>
            <h1><?= esc($reservation['product_name']) ?></h1>
            <p class="muted"><?= esc($reservation['store_name']) ?> · <?= esc($reservation['city']) ?></p>
        </div>
        <img class="inventory-thumb" src="<?= esc($photo, 'attr') ?>" width="70" height="70" alt="">
    </header>
    <p class="alert" role="status"><?= esc($reservation['expired'] ? 'مهلة التحويل انتهت' : $statusLabels[$reservation['status']]) ?></p>
    <dl class="amounts">
        <div><dt>مقدم الحجز</dt><dd><?= $money($reservation['deposit_egp']) ?></dd></div>
        <?php if ($reservation['status'] === 'collected'): ?>
            <div><dt>إجمالي سعر المنتج</dt><dd><?= $money($reservation['price_egp']) ?></dd></div>
        <?php else: ?>
            <div><dt>الباقي عند الاستلام</dt><dd><?= $money($reservation['price_egp'] - $reservation['deposit_egp']) ?></dd></div>
        <?php endif ?>
    </dl>
    <?php if ($reservation['status'] === 'awaiting_transfer' && !$reservation['expired']): ?>
        <h2>بيانات التحويل للمحل</h2>
        <p class="instructions" dir="auto"><?= esc($reservation['transfer_instructions']) ?></p>
        <p>المهلة لحد <bdi><?= esc((new DateTimeImmutable($reservation['expires_at'], new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('Africa/Cairo'))->format('d/m/Y H:i')) ?></bdi> بتوقيت مصر.</p>
        <form method="post" action="<?= site_url('tech/reservation/' . $reservation['reference'] . '/transfer') ?>">
            <?= csrf_field() ?>
            <label for="transfer_reference">مرجع التحويل من الإيصال</label>
            <input id="transfer_reference" name="transfer_reference" minlength="3" maxlength="100" required>
            <button>إرسال للمحل للمراجعة</button>
        </form>
    <?php elseif ($reservation['status'] === 'confirmed'): ?>
        <p>عنوان الاستلام: <?= esc($reservation['address']) ?></p>
    <?php elseif ($reservation['status'] === 'collected'): ?>
        <p>تم تسجيل استلام المنتج من المحل.</p>
    <?php elseif ($reservation['expired']): ?>
        <p>لو حوّلت المبلغ، تواصل مع المحل واحتفظ بمرجع التحويل.</p>
    <?php endif ?>
    <p class="muted">احتفظ برابط الصفحة عشان تتابع حالة الحجز.</p>
</section>
