<?php

declare(strict_types=1);

namespace App\Controllers\Site;

use App\Core\BlockRenderer;
use App\Core\ContentLanguageNotice;
use App\Core\Locale;
use App\Core\Redirect;
use App\Core\Slug;
use App\Core\View;
use App\Models\Block;
use App\Models\Page;

final class PageController
{
    public function home(): void
    {
        $lang = Locale::current();
        $page = Page::findHome($lang);

        if (!$page) {
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        // Языки страницы — три запроса; считаем один раз и отдаём дальше.
        $langs = Page::availableLangs((int) $page['id']);
        if (ContentLanguageNotice::renderIfMissing($langs, '/')) {
            return;
        }

        $this->renderPage($page, $lang, true, $langs);
    }

    /** @param array<string, string> $params */
    public function show(array $params): void
    {
        $lang = Locale::current();
        $slug = $params['slug'] ?? '';
        $page = Page::findBySlug($slug, $lang);

        if (!$page) {
            // Раздел каталога, вынесенный в корень («Документы» на /documenty,
            // а не /catalog/documenty). Страница проверяется первой: этот
            // маршрут её и обслуживает, а перенос типа в корень запрещён,
            // пока адрес занят страницей (ContentType::rootUrlConflict).
            if ((new ContentController())->tryRootIndex((string) $slug)) {
                return;
            }
            http_response_code(404);
            View::render('errors/404');
            return;
        }

        $canonicalSlug = (string) ($page['slug'] ?? '');
        if (($page['lang'] ?? '') === $lang && $canonicalSlug !== '' && !Slug::same($slug, $canonicalSlug)) {
            Redirect::to(Locale::url($canonicalSlug, $lang), 301);
        }

        // Главная доступна по «/», а не «/{slug}» — со slug'ом это дубль
        // контента. Постоянный редирект на канонический корневой URL.
        if (!empty($page['is_home'])) {
            Redirect::to(Locale::url('/'), 301);
        }

        // Шапка раздела — тот же случай: заголовок, лид и блоки этой страницы
        // выводятся на /news или /projects, и со своим slug'ом получалось два
        // адреса с одинаковым содержимым и canonical на самих себя.
        $pageSection = Page::sectionOf($page, $lang);
        if ($pageSection !== '') {
            Redirect::to(Page::sectionUrl($pageSection, $lang), 301);
        }

        $langs = Page::availableLangs((int) $page['id']);
        if (ContentLanguageNotice::renderIfMissing($langs, '/' . $slug)) {
            return;
        }

        $this->renderPage($page, $lang, false, $langs);
    }

    /** @param list<string>|null $langs уже посчитанные языки страницы */
    private function renderPage(array $page, string $lang, bool $isHome = false, ?array $langs = null): void
    {
        // Переключатель языков и hreflang показывают только языки, на которых
        // страница реально наполнена (перевод или собственный стек блоков).
        $langs ??= Page::availableLangs((int) $page['id']);
        Locale::setContentLangs($langs);
        // У главной адрес всегда корневой («/» и «/uz»). Пути из группы
        // переводов дали бы «/uz/home»: адрес рабочий, но отвечает редиректом
        // на корень — и переключатель, и hreflang вели бы через лишний шаг.
        // Признак берём от маршрута: у языковой версии-записи `is_home` своего
        // флага может не быть, а живёт она всё равно в корне своего языка.
        Locale::setAlternatePaths(
            $isHome || !empty($page['is_home'])
                ? array_fill_keys($langs, '/')
                : \App\Core\TranslationGroupHelper::publishedPaths('pages', (int) $page['id'])
        );

        // Сборка блоков (кэш, свежий CSRF, nonce, ассеты) общая со страницей
        // проекта — она живёт в App\Core\PageBlocks.
        $rendered = \App\Core\PageBlocks::compile((int) $page['id'], $lang);

        $layoutType = $page['layout_type'] ?? 'no_sidebar';
        // Виджеты собираются вне кэша блоков: правка виджета видна сразу.
        $sidebar = \App\Core\WidgetRenderer::sidebarFor($layoutType, $lang);

        View::render('site/page', [
            'page' => $page,
            'content' => $rendered['html'],
            'blockCss' => $rendered['css'],
            'preloadImages' => $rendered['preload_images'] ?? [],
            'preloadMobile' => $rendered['preload_mobile'] ?? null,
            'layoutType' => $layoutType,
            'sidebar' => $sidebar,
        ]);
    }
}
