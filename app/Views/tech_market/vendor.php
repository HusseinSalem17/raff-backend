<a class="back" href="<?= site_url('partner/dashboard') ?>">لوحة الحساب</a>
<h1>إدارة المحل</h1>

<?php if (!$approved): ?>
    <div class="panel narrow">
        <p>بعد ما الإدارة تعتمد حسابك، هتقدر تضيف بيانات المحل وتنشر المنتجات.</p>
        <a class="outline" href="<?= site_url('partner/profile') ?>">ملف مقدم الخدمة</a>
    </div>
<?php else: ?>
    <?php if ($store): ?>
        <?php $underReview = count(array_filter($reservations, static fn ($item) => $item['status'] === 'under_review')); ?>
        <section class="vendor-summary">
            <div><p class="eyebrow">لوحة التاجر</p><h2><?= esc($store['name']) ?></h2></div>
            <a href="#inventory"><strong><?= count($products) ?></strong><span>المنتجات</span></a>
            <a href="#transfer-queue"><strong><?= $underReview ?></strong><span>تحويلات للمراجعة</span></a>
        </section>
    <?php endif ?>
    <div class="columns">
        <section class="panel">
            <h2>بيانات المحل</h2>
            <form method="post" action="<?= site_url('partner/tech-market/store') ?>">
                <?= csrf_field() ?>
                <?php foreach (['name' => ['اسم المحل', 140], 'city' => ['المدينة', 100], 'address' => ['عنوان الاستلام', 255]] as $field => [$label, $limit]): ?>
                    <label for="store-<?= $field ?>"><?= $label ?></label>
                    <input id="store-<?= $field ?>" name="<?= $field ?>" value="<?= esc($store[$field] ?? '', 'attr') ?>"
                           maxlength="<?= $limit ?>" required>
                <?php endforeach ?>
                <label for="instructions">تعليمات التحويل للعملاء</label>
                <textarea id="instructions" name="transfer_instructions" maxlength="500" required><?= esc($store['transfer_instructions'] ?? '') ?></textarea>
                <button>احفظ بيانات المحل</button>
            </form>
        </section>

        <?php if ($store): ?>
        <section class="panel">
            <h2><?= $selected ? 'تعديل المنتج' : 'إضافة منتج' ?></h2>
            <form method="post" enctype="multipart/form-data" action="<?= site_url('partner/tech-market/product') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) ($selected['id'] ?? 0) ?>">
                <label for="product-name">اسم المنتج والموديل</label>
                <input id="product-name" name="name" value="<?= esc($selected['name'] ?? '', 'attr') ?>" maxlength="150" required>
                <label for="sku">كود المنتج (SKU)</label>
                <input id="sku" name="sku" value="<?= esc($selected['sku'] ?? '', 'attr') ?>" maxlength="64" required>
                <label for="category">القسم</label>
                <select id="category" name="category" required>
                    <option value="">اختار القسم</option>
                    <?php foreach ($categories as $key => $label): ?>
                        <option value="<?= esc($key, 'attr') ?>" <?= ($selected['category'] ?? '') === $key ? 'selected' : '' ?>><?= esc($label) ?></option>
                    <?php endforeach ?>
                </select>
                <label for="description">المواصفات</label>
                <textarea id="description" name="description" maxlength="500" required><?= esc($selected['description'] ?? '') ?></textarea>
                <label for="product-image">صورة المنتج</label>
                <?php if (!empty($selected['image_file'])): ?>
                    <?php [$photo] = $picture($selected); ?>
                    <img class="inventory-thumb" src="<?= esc($photo, 'attr') ?>" alt="">
                <?php endif ?>
                <input id="product-image" type="file" name="image" accept="image/jpeg,image/png,image/webp"
                       aria-describedby="image-help">
                <small id="image-help">JPEG أو PNG أو WebP، حتى ٢ ميجابايت.</small>
                <div class="fields">
                    <?php foreach (['price_egp' => ['السعر بالجنيه', 2], 'deposit_egp' => ['المقدم بالجنيه', 1], 'stock' => ['الكمية في المحل', 0]] as $field => [$label, $min]): ?>
                        <div>
                            <label for="<?= $field ?>"><?= $label ?></label>
                            <input id="<?= $field ?>" name="<?= $field ?>" type="number" min="<?= $min ?>"
                                   value="<?= esc((string) ($selected[$field] ?? ''), 'attr') ?>" required>
                        </div>
                    <?php endforeach ?>
                </div>
                <label class="check"><input name="active" type="checkbox" value="1" <?= ($selected['active'] ?? 1) ? 'checked' : '' ?>> اعرض المنتج في السوق</label>
                <div class="actions">
                    <button>احفظ المنتج</button>
                    <?php if ($selected): ?><a class="outline" href="<?= site_url('partner/tech-market') ?>">إلغاء التعديل</a><?php endif ?>
                </div>
            </form>
        </section>
        <?php endif ?>
    </div>
    <?php if ($store): ?>
        <section class="panel section" id="inventory">
            <h2>المخزون</h2>
            <?php if (!$products): ?><p>أضف أول منتج عشان يظهر هنا.</p><?php else: ?>
            <div class="table-scroll">
                <table>
                    <thead><tr><th>المنتج</th><th>السعر</th><th>المقدم</th><th>متاح / الكمية</th><th>العرض</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($products as $item): ?>
                        <tr>
                            <?php [$photo] = $picture($item); ?>
                            <td class="inventory-product">
                                <img class="inventory-thumb" src="<?= esc($photo, 'attr') ?>" width="56" height="56" alt="">
                                <span><?= esc($item['name']) ?> <small><?= esc($item['sku']) ?></small></span>
                            </td>
                            <td><?= $money($item['price_egp']) ?></td>
                            <td><?= $money($item['deposit_egp']) ?></td>
                            <td><?= (int) ($item['stock'] - $item['held']) ?> / <?= (int) $item['stock'] ?></td>
                            <td><?= $item['active'] ? 'معروض' : 'مخفي' ?></td>
                            <td><a href="<?= site_url('partner/tech-market') ?>?edit=<?= (int) $item['id'] ?>">تعديل</a></td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            <?php endif ?>
        </section>
        <section class="panel section" id="transfer-queue">
            <h2>الحجوزات والتحويلات</h2>
            <?php if (!$reservations): ?><p>الحجوزات الجديدة هتظهر هنا.</p><?php else: ?>
            <div class="table-scroll">
                <table>
                    <thead><tr><th>المنتج</th><th>العميل</th><th>المقدم</th><th>مرجع التحويل</th><th>الحالة</th><th>الإجراء</th></tr></thead>
                    <tbody>
                    <?php foreach ($reservations as $item): ?>
                        <tr>
                            <td><?= esc($item['product_name']) ?></td>
                            <td><?= esc($item['customer_name']) ?><br><bdi><?= esc($item['customer_phone']) ?></bdi></td>
                            <td><?= $money($item['deposit_egp']) ?></td>
                            <td><bdi><?= esc($item['transfer_reference'] ?? '—') ?></bdi></td>
                            <td><?= esc($item['expired'] ? 'المهلة انتهت' : $statusLabels[$item['status']]) ?></td>
                            <td>
                                <?php if (in_array($item['status'], ['under_review', 'confirmed'], true)): ?>
                                    <form class="actions" method="post" action="<?= site_url('partner/tech-market/reservation/' . $item['reference']) ?>">
                                        <?= csrf_field() ?>
                                        <?php if ($item['status'] === 'under_review'): ?>
                                            <button name="action" value="confirm">تأكيد استلام المقدم</button>
                                            <button class="outline" name="action" value="reject">رفض التحويل</button>
                                        <?php else: ?>
                                            <button name="action" value="collect">تسجيل استلام المنتج</button>
                                        <?php endif ?>
                                    </form>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                    </tbody>
                </table>
            </div>
            <?php endif ?>
        </section>
    <?php endif ?>
<?php endif ?>
