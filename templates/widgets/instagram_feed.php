<?php
/**
 * Виджет «Лента Instagram»: кадры последних публикаций одной мозаикой и строка
 * профиля под ней: имя аккаунта и «Подписаться». Разметка сетки общая с блоком страницы (partials/instagram_grid).
 * Пустая лента не выводит ничего — и виджет пропадает целиком.
 *
 * @var array $data
 * @var string $lang
 */
$posts = is_array($data['posts'] ?? null) ? $data['posts'] : [];
if ($posts === []) {
    return;
}
// Сайдбар собирается до шапки страницы, поэтому стили ещё можно попросить.
\App\Core\AssetCollector::requireThemePart('instagram_feed');
$igCaptions = false;
$igSizes = '120px';
$profileUrl = (string) ($data['profile_url'] ?? '');
?>
<div class="widget-instagram">
    <div class="ig-feed">
        <?php require dirname(__DIR__) . '/blocks/partials/instagram_grid.php'; ?>
    </div>
    <?php $igHandle = trim((string) parse_url($profileUrl, PHP_URL_PATH), '/'); ?>
    <?php if ($igHandle !== ''): ?>
        <a class="ig-profile" href="<?= htmlspecialchars($profileUrl, ENT_QUOTES) ?>" target="_blank" rel="noopener noreferrer">
            <span class="ig-profile__icon" aria-hidden="true"><?= \App\Core\Icon::solid('brand-instagram', 22) ?></span>
            <span class="ig-profile__name" translate="no">@<?= htmlspecialchars(rawurldecode($igHandle), ENT_QUOTES) ?></span>
            <span class="ig-profile__cta"><?= htmlspecialchars(t('Подписаться'), ENT_QUOTES) ?></span>
            <span class="visually-hidden"> — <?= htmlspecialchars(t('откроется в Instagram'), ENT_QUOTES) ?></span>
        </a>
    <?php endif; ?>
</div>
