<?php

use App\Core\DateFormatter;
use App\Core\Locale;
use App\Models\News;

/**
 * Область результатов списка новостей: крупная новость, сетка и пагинация.
 * Подключается и целой страницей (news_index.php), и отдельно — как фрагмент
 * для AJAX-фильтрации (NewsController::index). Поэтому всё, что нужно для
 * вывода, считается здесь, а не в родительском шаблоне.
 *
 * @var array $items
 * @var int $page
 * @var int $pages
 * @var string $category slug выбранной рубрики ('' — все)
 */
$page = $page ?? 1;
$pages = $pages ?? 1;
$category = $category ?? '';
$year = (int) ($year ?? 0);
$month = (int) ($month ?? 0);

$lang = Locale::current();
// Дата — единым числовым форматом на всех языках: 19.07.2026.
$fmt = static fn (string $d): string => DateFormatter::short($d);
$pageUrl = static fn (int $p): string => \App\Core\NewsArchive::url($category, $year, $month, $p);

// Названия рубрик для всех карточек одним запросом.
$categoryNames = \App\Models\NewsCategory::namesForIds(
    array_map(static fn (array $item): int => (int) ($item['category_id'] ?? 0), $items),
    $lang
);
$categoryOf = static function (array $item) use ($categoryNames): string {
    $id = (int) ($item['category_id'] ?? 0);

    return $id > 0 ? (string) ($categoryNames[$id] ?? '') : '';
};
?>
<?php if (empty($items)): ?>
    <?php // Из отобранной ленты выход — вся лента, из пустой — главная. ?>
    <?= $year > 0 || $category !== ''
        ? \App\Core\EmptyState::section($year > 0 ? t('За этот период новостей нет.') : t('В этой рубрике новостей пока нет.'), t('Все новости'), Locale::url('news'))
        : \App\Core\EmptyState::section(t('Пока нет опубликованных новостей.'), t('На главную'), Locale::url('/')) ?>
<?php else: ?>
    <h2 class="visually-hidden"><?= htmlspecialchars(t('Новости'), ENT_QUOTES) ?></h2>
    <div class="newslist-grid">
        <?php foreach (array_values($items) as $index => $item): ?>
            <?php
            // Ритм ленты: четыре ряда — «обложка плюс две компактные» → ряд из
            // четырёх компактных → «две компактные плюс широкая» → ряд из
            // четырёх компактных. Ряд одинаковых карточек читался бы как
            // таблица (App\Core\NewsFeedRhythm).
            $slot = \App\Core\NewsFeedRhythm::slot($index);
            // Разметка карточки — общая с мозаикой блока подборки.
            $card = [
                'url' => Locale::url('news/' . $item['slug']),
                'title' => (string) $item['title'],
                'published_at' => (string) ($item['published_at'] ?? ''),
                'excerpt' => (string) ($item['excerpt'] ?? ''),
                'badge' => (string) ($item['badge'] ?? ''),
                'badge_color' => $item['badge_color'] ?? null,
                'category' => $categoryOf($item),
                'cover' => News::getCoverImage($item),
            ];
            $cardDate = $fmt;
            // Первый ряд ленты стоит в первом экране: обложка занимает две
            // ячейки, рядом с ней две компактные. Ленивыми они быть не должны
            // — иначе браузер берётся за них после раскладки и верх страницы
            // дорисовывается последним. Остальные одиннадцать остаются
            // ленивыми: до них ещё нужно долистать.
            $cardEager = $index < 3;
            require __DIR__ . '/_news_rhythm_card.php';
            ?>
        <?php endforeach; ?>
    </div>

    <?php require __DIR__ . '/_pager.php'; ?>
<?php endif; ?>
