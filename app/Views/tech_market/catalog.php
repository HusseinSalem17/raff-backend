<section class="hero">
    <p class="eyebrow">متاجر إلكترونيات في مصر</p>
    <h1>احجز جهازك.<br>واستلمه من المحل.</h1>
    <p>حوّل المقدم للمحل وادفع باقي السعر عند الاستلام.</p>
    <form class="search" method="get" action="<?= site_url('tech') ?>" aria-label="البحث في السوق">
        <input type="hidden" name="category" value="<?= esc($category, 'attr') ?>">
        <input id="q" type="search" name="q" value="<?= esc($search, 'attr') ?>" maxlength="120"
               aria-label="ابحث بالمنتج أو المحل أو المدينة" placeholder="ابحث عن منتج أو مدينة">
        <button>بحث</button>
    </form>
</section>

<nav class="category-filters" aria-label="أقسام المنتجات">
    <?php foreach (['' => 'الكل'] + $categories as $key => $label): ?>
        <?php $filter = site_url('tech') . '?' . http_build_query(['category' => $key, 'q' => $search]); ?>
        <a href="<?= esc($filter, 'attr') ?>" <?= $category === $key ? 'aria-current="page"' : '' ?>><?= esc($label) ?></a>
    <?php endforeach ?>
</nav>

<section class="catalog" aria-labelledby="products">
    <h2 id="products">المنتجات</h2>
    <?php if (!$products): ?><p>مفيش منتجات مطابقة للبحث.</p><?php endif ?>
    <div class="cards">
        <?php foreach ($products as $item): ?>
            <?php [$photo, $illustration] = $picture($item); ?>
            <article class="card">
                <a class="category-art" href="<?= site_url('tech/product/' . $item['id']) ?>" aria-label="<?= esc($item['name'], 'attr') ?>">
                    <img src="<?= esc($photo, 'attr') ?>" alt="">
                </a>
                <div class="product-image-labels">
                    <p class="category"><?= esc($categories[$item['category']] ?? '') ?></p>
                    <?php if ($illustration): ?><small class="image-caption">صورة توضيحية</small><?php endif ?>
                </div>
                <h3><a href="<?= site_url('tech/product/' . $item['id']) ?>"><?= esc($item['name']) ?></a></h3>
                <p class="muted"><?= esc($item['store_name']) ?> · <?= esc($item['city']) ?></p>
                <p class="card-description"><?= esc($item['description']) ?></p>
                <div class="prices">
                    <div><span>السعر</span><strong><?= $money($item['price_egp']) ?></strong></div>
                    <div><span>مقدم الحجز</span><strong><?= $money($item['deposit_egp']) ?></strong></div>
                </div>
                <a class="outline" href="<?= site_url('tech/product/' . $item['id']) ?>"><?= $item['available'] > 0 ? 'التفاصيل والحجز' : 'غير متاح حاليًا' ?></a>
            </article>
        <?php endforeach ?>
    </div>
    <?php if ($page > 1 || $hasNext): ?>
        <?php $pageLink = static fn (int $number) => site_url('tech') . '?' . http_build_query([
            'category' => $category, 'q' => $search, 'page' => $number,
        ]); ?>
        <nav class="actions section" aria-label="صفحات المنتجات">
            <?php if ($page > 1): ?><a class="outline" href="<?= esc($pageLink($page - 1), 'attr') ?>">السابق</a><?php endif ?>
            <?php if ($hasNext): ?><a class="outline" href="<?= esc($pageLink($page + 1), 'attr') ?>">التالي</a><?php endif ?>
        </nav>
    <?php endif ?>
</section>
