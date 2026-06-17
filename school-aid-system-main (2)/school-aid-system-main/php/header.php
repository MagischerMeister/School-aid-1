<?php
require_once __DIR__ . "/core/core.php";

if (!is_logged_in()) {
    header("Location: " . BASE_URL . "/login/index.php");
    exit();
}

$role = (int)($_SESSION['role'] ?? 0);
$currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';

if (!function_exists('app_nav_class')) {
    function app_nav_class(string $path, string $currentPath): string
    {
        $basePath = rtrim((string)(parse_url(BASE_URL, PHP_URL_PATH) ?: ''), '/');
        return strpos($currentPath, $basePath . $path) === 0 ? ' class="active"' : '';
    }
}

if (empty($GLOBALS['APP_STYLES_LOADED'])):
    $GLOBALS['APP_STYLES_LOADED'] = true;
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/css/app.css">
<?php endif; ?>

<nav class="app-nav" aria-label="Hauptnavigation">
    <a class="app-brand" href="<?= BASE_URL ?>/dashboard/">
        <img src="<?= BASE_URL ?>/img/schoolaid.svg" alt="" class="app-logo">
        <span>School Aid</span>
    </a>
    <button class="app-nav-toggle" aria-label="Menü öffnen">
        <svg width="18" height="18" viewBox="0 0 18 18" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
            <line class="burger-l1" x1="2" y1="4.5" x2="16" y2="4.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
            <line class="burger-l2" x1="2" y1="9"   x2="16" y2="9"   stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
            <line class="burger-l3" x1="2" y1="13.5" x2="16" y2="13.5" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
        </svg>
    </button>
    <button class="app-nav-backdrop" type="button" aria-label="Navigation schließen" hidden></button>
    <div class="app-nav-links" id="app-nav-links">
        <a<?= app_nav_class('/dashboard/', $currentPath) ?> href="<?= BASE_URL ?>/dashboard/">Dashboard</a>
        <a<?= app_nav_class('/alarm/', $currentPath) ?> href="<?= BASE_URL ?>/alarm/">Alarm</a>
        <a<?= app_nav_class('/calendar/', $currentPath) ?> href="<?= BASE_URL ?>/calendar/">Kalender</a>

        <?php if ($role >= 1): ?>
            <a<?= app_nav_class('/absence/', $currentPath) ?> href="<?= BASE_URL ?>/absence/">Absenzen</a>
        <?php endif; ?>

        <?php if ($role >= 2): ?>
            <a<?= app_nav_class('/users/', $currentPath) ?> href="<?= BASE_URL ?>/users/">Benutzer</a>
            <a<?= app_nav_class('/statistics/', $currentPath) ?> href="<?= BASE_URL ?>/statistics/">Statistik</a>
        <?php endif; ?>

        <a<?= app_nav_class('/account/', $currentPath) ?> href="<?= BASE_URL ?>/account/">Konto</a>
        <a href="<?= BASE_URL ?>/php/logout.php">Logout</a>
    </div>
</nav>
<script>
(() => {
    const toggle = document.querySelector('.app-nav-toggle');
    const backdrop = document.querySelector('.app-nav-backdrop');
    const links = document.getElementById('app-nav-links');
    if (!toggle || !backdrop || !links) return;

    const setOpen = (open) => {
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggle.setAttribute('aria-label', open ? 'Navigation schließen' : 'Navigation öffnen');
        toggle.classList.toggle('is-open', open);
        links.classList.toggle('is-open', open);
        backdrop.hidden = !open;
        document.body.classList.toggle('nav-overlay-open', open);
    };

    toggle.addEventListener('click', () => {
        setOpen(toggle.getAttribute('aria-expanded') !== 'true');
    });

    backdrop.addEventListener('click', () => setOpen(false));
    links.querySelectorAll('a').forEach((link) => {
        link.addEventListener('click', () => setOpen(false));
    });
})();
</script>
