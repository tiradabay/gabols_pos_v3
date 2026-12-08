<?php
$publicIcon = require APP_ROOT . '/app/Views/components/admin_icon.php';
$home = app_url('') . '/';
$logo = app_url('assets/images/gabols-sidebar-logo.png');
// Hero uses the supplied local asset; About retains its existing photograph.
$heroImagePath = 'assets/images/hero-gabols-coffee.png';
$hasHeroPhoto = is_file(APP_ROOT . '/public/' . $heroImagePath);
$heroPhoto = app_url($heroImagePath) . ($hasHeroPhoto ? '?v=' . filemtime(APP_ROOT . '/public/' . $heroImagePath) : '');
$aboutPhoto = app_url('uploads/products/3461a10ec9f4f1a1be66fbfac58e8c05.jpg');
$hasAboutPhoto = is_file(APP_ROOT . '/public/uploads/products/3461a10ec9f4f1a1be66fbfac58e8c05.jpg');
$assetVersion = static fn(string $path): string => e(app_url($path) . '?v=' . filemtime(APP_ROOT . '/public/' . $path));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Gabol’s Coffee &amp; More — Your daily coffee moment</title>
    <meta name="description" content="Welcome to Gabol’s Coffee &amp; More. Explore our current menu, find your next coffee moment, and order in store.">
    <link rel="stylesheet" href="<?= $assetVersion('assets/css/landing.css') ?>">
    <script src="<?= $assetVersion('assets/js/landing.js') ?>" defer></script>
</head>
<body class="public-site">
<a class="skip-link" href="#main">Skip to content</a>
<header class="site-header">
    <div class="site-nav page-width">
        <a href="<?= e($home) ?>" class="site-brand" aria-label="Gabol’s Coffee & More home"><img src="<?= e($logo) ?>" alt="Gabol’s Coffee & More" width="866" height="288"><span>COFFEE &amp; MORE</span></a>
        <button class="nav-toggle" type="button" aria-controls="public-nav" aria-expanded="false" hidden>Menu <span aria-hidden="true">☰</span></button>
        <nav id="public-nav" class="public-nav" aria-label="Main navigation">
            <a href="#home" aria-current="location">Home</a><a href="#about">About</a><a href="#menu">Menu</a><a href="#contact">Contact</a>
        </nav>
    </div>
</header>
<main id="main">
    <section class="hero" id="home" aria-labelledby="hero-title">
        <div class="hero-inner page-width">
            <div class="hero-copy">
                <p class="eyebrow">GABOL’S COFFEE &amp; MORE <span></span></p>
                <h1 id="hero-title">Welcome to<span class="hero-name">Gabol’s Coffee &amp; More</span></h1>
                <p class="hero-description">Where every cup feels like home. Enjoy premium coffee, refreshing drinks, and more — crafted for your daily comfort.</p>
                <div class="hero-actions"><a class="button" href="#best-sellers">View Best Sellers</a><a class="button button-outline" href="#menu">View Menu</a></div>
                <ul class="hero-benefits"><li><?= $publicIcon('cup', 'public-icon') ?><span>Premium<br>Coffee</span></li><li><?= $publicIcon('star', 'public-icon') ?><span>Refreshing<br>Drinks</span></li><li><?= $publicIcon('store', 'public-icon') ?><span>A Cozy<br>Local Café</span></li></ul>
            </div>
            <div class="hero-photo <?= !$hasHeroPhoto ? 'photo-unavailable' : '' ?>">
                <?php if ($hasHeroPhoto): ?><img src="<?= e($heroPhoto) ?>" alt="Gabol's iced coffee" width="1254" height="1254" class="hero-drink-image" fetchpriority="high"><?php else: ?><p>Good coffee.<br>Better company.</p><?php endif; ?>
            </div>
        </div>
    </section>
    <section id="about" class="about-section section-space" aria-labelledby="about-title">
        <div class="page-width about-grid">
            <div class="about-photo">
                <?php if ($hasAboutPhoto): ?><img src="<?= e($aboutPhoto) ?>" alt="A closer look at a freshly poured espresso" width="1500" height="1000" loading="lazy" decoding="async"><?php else: ?><span>Good coffee.<br>Better company.</span><?php endif; ?>
            </div>
            <div class="about-copy"><p class="eyebrow">ABOUT US <span></span></p><h2 id="about-title">Our Coffee Story</h2>
                <p class="story-intro">Hola, Zamboanga! We are GABOLS!</p>
                <p>Welcome to our small café. We serve premium coffee, creamy matcha, refreshing lemonades, and other drinks made for every kind of day. Whether you’re studying, catching up with friends, or simply taking a break, Gabol’s Coffee &amp; More is here for you.</p>
                <a class="button about-button" href="#contact">Learn More</a>
            </div>
        </div>
    </section>
    <section id="best-sellers" class="featured-section section-space" aria-labelledby="featured-title">
        <div class="page-width"><div class="section-heading"><div><p class="eyebrow">FEATURED MENU <span></span></p><h2 id="featured-title"><?= $catalog['best_sellers'] ? 'Our Best-Selling Drinks' : 'Find Your Next Favorite' ?></h2></div><a class="text-link" href="#menu">View Full Menu <span aria-hidden="true">→</span></a></div>
            <?php if ($catalog['featured']): ?><div class="featured-grid"><?php $featuredCard = true; foreach ($catalog['featured'] as $product) { require __DIR__ . '/product_card.php'; } ?></div>
            <?php else: ?><div class="menu-empty"><?= $catalogError ? 'Our menu is temporarily unavailable. Please ask us in store.' : 'Our featured drinks will be back soon. Explore the current menu below.' ?></div><?php endif; ?>
            <details id="menu" class="public-menu" <?= isset($_GET['search']) || isset($_GET['category']) ? 'open' : '' ?>>
                <summary class="menu-disclosure"><span>Explore the Full Menu <small>Search drinks and browse categories</small></span><?= $publicIcon('chevron', 'public-icon') ?></summary>
                <div class="menu-panel"><div class="section-heading"><div><p class="eyebrow">FRESH FROM OUR COUNTER <span></span></p><h2 id="menu-title">The Gabol’s Menu</h2></div><p class="section-note">Browse here. Order in store.<br>Current prices · availability may change</p></div>
            <form class="menu-controls" action="<?= e($home) ?>#menu" method="get" role="search" id="menu-filter">
                <label class="menu-search" for="menu-search"><span>Find your drink</span><input type="search" id="menu-search" name="search" value="<?= e($search) ?>" placeholder="Search the menu…" maxlength="100" autocomplete="off"></label>
                <input type="hidden" name="category" value="<?= e((string) $category) ?>" data-category-value>
                <div class="category-controls" aria-label="Menu categories"><button type="submit" name="category" value="0" class="category-button <?= $category === 0 ? 'is-active' : '' ?>" aria-pressed="<?= $category === 0 ? 'true' : 'false' ?>">All</button><?php foreach ($catalog['categories'] as $c): ?><button type="submit" name="category" value="<?= e((string) $c['id']) ?>" class="category-button <?= $category === (int) $c['id'] ? 'is-active' : '' ?>" aria-pressed="<?= $category === (int) $c['id'] ? 'true' : 'false' ?>"><?= e($c['name']) ?></button><?php endforeach; ?></div>
                <button class="button search-submit" type="submit">Search</button>
            </form>
            <p id="menu-results" class="menu-results" role="status" aria-live="polite"><?= count(array_filter($catalog['products'], $matches)) ?> menu <?= count(array_filter($catalog['products'], $matches)) === 1 ? 'item' : 'items' ?></p>
            <div class="menu-grid"><?php $featuredCard = false; foreach ($catalog['products'] as $product) { require __DIR__ . '/product_card.php'; } ?></div>
            <p class="menu-empty" id="menu-empty" <?= count(array_filter($catalog['products'], $matches)) > 0 ? 'hidden' : '' ?>><?= $catalogError ? 'Our menu is temporarily unavailable. Please ask us in store.' : (!$catalog['products'] ? 'No menu items are available to display just yet. Please ask us in store.' : 'No drinks match your search. Try another name or category.') ?></p>
            <p class="availability-note">Menu availability may change. Please confirm your selection at the counter.</p>

                </div>
            </details>
        </div>
    </section>
    <section class="why-section section-space" aria-labelledby="why-title">
        <div class="page-width">
            <p class="eyebrow">WHY CHOOSE GABOL’S <span></span></p><h2 id="why-title">More Than Just Great Coffee</h2>
            <div class="benefit-grid">
                <article><span class="benefit-icon"><?= $publicIcon('cup', 'public-icon') ?></span><div><h3>Fast Service</h3><p>Quick and convenient ordering at the store.</p></div></article>
                <article><span class="benefit-icon"><?= $publicIcon('inventory', 'public-icon') ?></span><div><h3>Inventory-Aware</h3><p>See current drink availability before visiting.</p></div></article>
                <article><span class="benefit-icon"><?= $publicIcon('security', 'public-icon') ?></span><div><h3>Reliable Experience</h3><p>A smooth and simple café experience.</p></div></article>
            </div>
        </div>
    </section>
</main>
<?php $hasPublicContact = $store['address'] !== '' || $store['contact_number'] !== '' || ($store['email'] !== '' && filter_var($store['email'], FILTER_VALIDATE_EMAIL)); ?>
<footer id="contact" class="site-footer"><div class="page-width">
    <div class="footer-top <?= !$hasPublicContact ? 'without-contact' : '' ?>">
        <div class="footer-brand"><a href="#home" class="site-brand" aria-label="Gabol’s home"><img src="<?= e($logo) ?>" alt="Gabol’s" width="866" height="288" loading="lazy"><span>COFFEE &amp; MORE</span></a><p>Your local café for premium coffee,<br>refreshing drinks, and more.</p></div>
        <nav class="footer-links" aria-label="Footer navigation"><h2>Quick Links</h2><a href="#home">Home</a><a href="#about">About</a><a href="#menu">Menu</a><a href="#contact">Contact</a></nav>
        <?php if ($hasPublicContact): ?><div class="footer-contact"><h2>Visit &amp; Contact</h2>
            <?php if ($store['address'] !== ''): ?><p><?= nl2br(e($store['address'])) ?></p><?php endif; ?>
            <?php if ($store['contact_number'] !== ''): ?><p><?= e($store['contact_number']) ?></p><?php endif; ?>
            <?php if ($store['email'] !== '' && filter_var($store['email'], FILTER_VALIDATE_EMAIL)): ?><a href="mailto:<?= e($store['email']) ?>"><?= e($store['email']) ?></a><?php endif; ?>
        </div><?php endif; ?>
    </div>
    <div class="footer-bottom"><small>© <?= date('Y') ?> Gabol’s Coffee &amp; More. All rights reserved.</small><a href="<?= e(app_url('login')) ?>">Login</a></div>
</div></footer>
</body>
</html>
