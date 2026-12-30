<?php

declare(strict_types=1);

/*
 * Шапка и подвал публичной страницы — по готовой разметке.
 *
 * Прежде эти же требования проверялись поиском строк в исходниках
 * `_header.php` и `_footer.php` из трёх десятков тестов: переименование
 * переменной роняло набор, а ошибка в выводе проходила мимо.
 */

use App\Core\FooterConfig;
use App\Core\HeaderConfig;
use App\Core\Locale;
use App\Models\MenuItem;
use App\Models\Setting;

/** Шапка с чистым состоянием языка, пути и ассетов вокруг вызова. */
function chrome_header(array $vars = [], string $lang = 'ru', ?callable $prepare = null): string
{
    $lastPath = Locale::path();
    $lastLang = Locale::current();
    try {
        Locale::set($lang);
        Locale::setPath('/');
        if ($prepare !== null) {
            $prepare();
        }

        return render_site_header($vars);
    } finally {
        Locale::set($lastLang);
        Locale::setPath($lastPath);
        Locale::setAlternatePaths([]);
        Locale::setContentLangs(null);
        \App\Core\AssetCollector::reset();
    }
}

/** Подвал на указанном языке. */
function chrome_footer(array $vars = [], string $lang = 'ru'): string
{
    $lastLang = Locale::current();
    try {
        Locale::set($lang);

        return render_view('app/Views/site/_footer.php', $vars);
    } finally {
        Locale::set($lastLang);
        \App\Core\AssetCollector::reset();
    }
}

/** Пункт меню с подпунктом, развёрнутый в три колонки, — в нижней полосе шапки. */
function chrome_menu(string $lang = 'ru'): void
{
    $config = HeaderConfig::get();
    $config['bottombar']['zones'] = ['left' => ['menu'], 'center' => [], 'right' => []];
    $config['menu_position'] = 'right';
    HeaderConfig::save($config);
    $base = ['lang' => $lang, 'url_type' => 'custom', 'is_active' => 1];
    $parent = MenuItem::create($base + ['title' => 'Проба-раздел', 'url_value' => '/proba', 'mega_columns' => 3]);
    MenuItem::create($base + ['title' => 'Проба-подпункт', 'url_value' => '/proba/vnutri', 'parent_id' => $parent]);
}

/** Одно тело тега по куску разметки: `<a class="…">` вокруг подписи. */
function chrome_tag_with(string $html, string $pattern): string
{
    assert_same(1, preg_match($pattern, $html, $m), 'в разметке есть ' . $pattern);

    return $m[0];
}

test('Шапка: кодировка первой, адреса, превью и предзагрузка — в <head>', function (): void {
    ensure_test_db();
    $html = chrome_header(
        ['preloadImages' => ['/uploads/public/probe-lcp.jpg'], 'pagerPrev' => '/news?page=1', 'pagerNext' => '/news?page=3']
    );
    $head = substr($html, (int) strpos($html, '<head>'), (int) strpos($html, '</head>') - (int) strpos($html, '<head>'));

    assert_same(1, preg_match('/^<head>\s*<meta charset="utf-8">/', $head), 'charset раньше всех meta');
    assert_contains('max-image-preview:large', $head);
    assert_same(1, preg_match('#<link rel="preload" as="image" href="/uploads/public/probe-lcp\.jpg"[^>]*fetchpriority="high"#', $head));
    assert_same(1, preg_match('#<link rel="prev" href="[^"]*/news\?page=1">#', $head));
    assert_same(1, preg_match('#<link rel="next" href="[^"]*/news\?page=3">#', $head));
    assert_same(1, preg_match_all('/"@type":"GovernmentOrganization"/', $html), 'организация описана один раз');
    assert_not_contains('csrf-token', $html, 'токен в шапке поднял бы сессию каждому посетителю');
});

test('Шапка: canonical сохраняет значащие параметры адреса', function (): void {
    ensure_test_db();
    $last = $_SERVER['REQUEST_URI'] ?? null;
    try {
        $_SERVER['REQUEST_URI'] = '/news?page=2&utm_source=probe';
        $html = chrome_header([], 'ru', static fn () => Locale::setPath('/news'));
    } finally {
        if ($last === null) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $last;
        }
    }
    $canonical = chrome_tag_with($html, '/<link rel="canonical"[^>]*>/');
    assert_contains('/news?page=2"', $canonical);
    assert_not_contains('utm_source', $canonical);
});

test('Шапка: порядок стилей — бандл, часть темы, «Дизайн», блоки', function (): void {
    ensure_test_db();
    $html = chrome_header([], 'ru', static function (): void {
        \App\Core\AssetCollector::requireThemePart('news_detail');
        \App\Core\AssetCollector::requireCss('probe', '/assets/css/probe-block.css');
    });
    $at = static function (string $needle) use ($html): int {
        $pos = strpos($html, $needle);
        assert_true($pos !== false, 'в <head> есть ' . $needle);

        return (int) $pos;
    };
    // Уедет часть темы после «Дизайна» — его настройки перестанут действовать.
    assert_true($at('/assets/css/public.min.css') < $at('data-theme-part'), 'часть темы после бандла');
    assert_true($at('data-theme-part') < $at('data-generated-site-css'), 'часть темы до «Дизайна»');
    assert_true($at('data-generated-site-css') < $at('/assets/css/probe-block.css'), 'стили блоков последними');
});

test('Шапка и подвал: ни встроенных стилей, ни исполняемых встроенных скриптов', function (): void {
    ensure_test_db();
    chrome_menu();
    Setting::set('webpush_enabled', '1');
    Setting::set('cookie_consent_enabled', '1');
    Setting::set('analytics_ga_id', 'G-PROBE12345');
    $header = chrome_header();
    $footer = chrome_footer();

    foreach (['шапка' => $header, 'подвал' => $footer] as $where => $html) {
        assert_not_contains(' style="', $html, $where);
        assert_not_contains('<style', $html, $where);
        preg_match_all('/<script\b([^>]*)>/', $html, $scripts);
        foreach ($scripts[1] as $attrs) {
            assert_true(
                str_contains($attrs, ' src="') || preg_match('#type="(application/(ld\+)?json|speculationrules|text/plain)"#', $attrs) === 1,
                $where . ': встроенный исполняемый скрипт <script' . $attrs . '>'
            );
        }
        assert_not_contains('fonts.googleapis.com', $html, $where);
        assert_not_contains('fonts.gstatic.com', $html, $where);
    }
    assert_contains('/assets/js/theme-init.js', $header);
    assert_same(1, preg_match('#<script src="/assets/js/public\.min\.js[^"]*" defer>#', $footer), 'общий скрипт не держит первый экран');
    assert_contains('id="consent-config"', $footer);
    assert_contains('/assets/js/consent.js', $footer);
    assert_contains('<script type="speculationrules">', $footer);
    assert_not_contains('GovernmentOrganization', $footer, 'организация описана в шапке');

    assert_same(1, preg_match('#<script type="application/json" id="frontend-labels">(.*?)</script>#s', $footer, $m));
    $labels = json_decode($m[1], true);
    assert_same('Всего голосов:', $labels['totalVotes'] ?? null);
});

test('Шапка: предзагружаются только шрифты, которыми набран текст', function (): void {
    ensure_test_db();
    reset_design_state();
    preg_match_all('#<link rel="preload" href="([^"]+)" as="font"#', chrome_header(), $m);
    assert_same(\App\Core\FrontendAssets::bundledFontPreloads(), $m[1]);
});

test('Шапка: меню на десктопе и в выдвижной панели, мега-подменю и активный пункт', function (): void {
    ensure_test_db();
    chrome_menu();
    $last = $_SERVER['REQUEST_URI'] ?? null;
    try {
        $_SERVER['REQUEST_URI'] = '/proba/vnutri';
        $html = chrome_header([], 'ru', static fn () => Locale::setPath('/proba/vnutri'));
    } finally {
        if ($last === null) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $last;
        }
    }
    $drawerAt = strpos($html, 'id="site-drawer"');
    assert_true($drawerAt !== false);
    [$bar, $drawer] = [substr($html, 0, (int) $drawerAt), substr($html, (int) $drawerAt)];

    assert_contains('data-header-menu-adaptive', $bar);
    assert_contains('data-mobile-menu-toggle', $bar);
    // «Ещё» нужно строке меню; в панели пункты и так идут столбцом.
    foreach (['data-priority-menu', 'data-priority-overflow-toggle', 'data-priority-overflow-panel'] as $hook) {
        assert_contains($hook, $bar);
        assert_not_contains($hook, $drawer, 'панель показывает меню целиком');
    }
    assert_contains('site-menu--align-right', $bar);
    foreach ([$bar, $drawer] as $part) {
        assert_contains('Проба-подпункт', $part);
        assert_contains('site-menu--submenu-', $part);
        assert_contains('site-menu--submenu-transform-', $part);
    }
    assert_contains('site-menu__item--mega', $bar);
    assert_same(1, preg_match('/class="[^"]*site-submenu--mega[^"]*site-submenu--cols-3|class="[^"]*site-submenu--cols-3[^"]*site-submenu--mega/', $bar));
    assert_same(1, preg_match('/<a class="site-menu__link is-active[^"]*"[^>]*>(?:(?!<\/a>).)*Проба-раздел/s', $bar), 'раздел открытой страницы подсвечен');
});

test('Шапка: вид поиска задаёт конструктор шапки', function (): void {
    ensure_test_db();
    foreach (['inline' => 'inline', 'modal' => 'overlay'] as $style => $type) {
        $config = HeaderConfig::get();
        $config['search'] = ['style' => $style] + (array) ($config['search'] ?? []);
        HeaderConfig::save($config);
        $html = chrome_header();
        assert_same(1, preg_match('/<body class="[^"]*\bdesign-search-' . $type . '\b/', $html), $style);
        assert_contains('minlength="2" required', $html);
        assert_same($type === 'overlay', str_contains($html, 'id="site-search-popover"'), $style . ': всплывающее окно');
    }
    // Прочитав «esc», диктор принял бы подсказку за текст поля.
    assert_contains('aria-hidden="true">ESC</span>', $html);
});

test('Шапка: переключатель языков ведёт на существующую версию материала', function (): void {
    ensure_test_db();
    $render = static fn (?array $langs, array $paths): string => chrome_header([], 'ru', static function () use ($langs, $paths): void {
        Locale::setPath('/news/ru-slug');
        Locale::setAlternatePaths($paths);
        Locale::setContentLangs($langs);
    });
    $switcher = static function (string $html): string {
        return chrome_tag_with($html, '/<[a-z]+[^>]*(?:data-lang-dropdown|site-lang-switcher)[^>]*data-no-translit.*?<\/details>/s');
    };

    $both = $render(['ru', 'uz'], ['ru' => 'news/ru-slug', 'uz' => 'news/uz-slug']);
    assert_same(1, preg_match('#hreflang="uz" href="[^"]*/uz/news/uz-slug"#', $both), 'hreflang — адрес версии, а не свой путь под чужим префиксом');
    $query = '?' . \App\Core\LocalePreference::QUERY . '=uz';
    // Выбор языка идёт явным параметром, а на латиницу возвращает переключатель письма.
    assert_contains('/script/latn?to=' . rawurlencode('/uz/news/uz-slug' . $query), $switcher($both));
    assert_contains('Рус', $switcher($both), 'короткое название, а не код');
    assert_contains('/script/cyrl?to=' . rawurlencode('/uz/news/uz-slug' . $query), $switcher($both));
    assert_contains('Ўзбекча', $switcher($both));

    // Перевода нет: язык остаётся в списке, но ведёт на свою главную, а не на 404.
    $only = $switcher($render(['ru'], ['ru' => 'news/ru-slug']));
    assert_contains('/script/latn?to=' . rawurlencode('/uz' . $query), $only);
    assert_contains('/script/cyrl?to=' . rawurlencode('/uz' . $query), $only);
    assert_not_contains(rawurlencode('/uz/news/'), $only);
});

test('Шапка: подписи переведены, уведомление об ошибке перебивает диктора', function (): void {
    ensure_test_db();
    $uz = require APP_ROOT . '/app/Core/lang/uz.php';
    chrome_menu('uz');
    $html = chrome_header([], 'uz');
    foreach (['Перейти к содержимому', 'Меню', 'Закрыть меню'] as $label) {
        assert_contains(htmlspecialchars((string) $uz[$label], ENT_QUOTES), $html);
    }
    assert_same(0, preg_match('/(?:aria-label|placeholder|title)="[^"]*(?:Меню|Закрыть|Открыть|Поиск|Для слабовидящих)[^"]*"/u', $html), 'русских подписей на узбекской странице нет');

    foreach (['error' => 'assertive', 'success' => 'polite'] as $type => $live) {
        // Без открытой сессии уведомление ждёт под меткой в cookie — как после редиректа.
        \App\Core\Flash::set($type, 'Проверочное уведомление');
        $lastCookies = $_COOKIE;
        $_COOKIE += [(string) \App\Core\Config::get('session.name', 'asc_session') => 'probe', \App\Core\Flash::MARKER_COOKIE => '1'];
        $shown = chrome_header();
        $_COOKIE = $lastCookies;
        assert_same(1, preg_match('/aria-live="' . $live . '"[^>]*>(?:(?!aria-live).)*Проверочное уведомление/s', $shown), $type);
    }
});

test('Шапка и подвал: область стилей, панель отображения и версия для печати', function (): void {
    ensure_test_db();
    $header = chrome_header();
    $footer = chrome_footer();
    assert_same(1, preg_match('/<main[^>]*id="main-content"[^>]*data-visual-system/', $header));
    assert_not_contains('is-home', chrome_tag_with($header, '/<body[^>]*>/'), 'главная не исключение из общей системы');
    assert_contains('<header class="print-only print-header">', $header);
    assert_contains('<footer class="print-only print-footer">', $footer);
    assert_same(1, preg_match('/<button[^>]*(?:data-a11y-open[^>]*aria-controls="a11y-panel"|aria-controls="a11y-panel"[^>]*data-a11y-open)/', $header));
    assert_contains('id="a11y-panel"', $footer);
    assert_not_contains('site-header--layout-', $header);
});

test('Шапка: внешние ассеты страницы попадают в CSP', function (): void {
    ensure_test_db();
    $page = ['id' => 1, 'custom_css' => 'https://cdn.probe-css.example/a.css', 'custom_js' => 'https://cdn.probe-js.example/a.js'];
    chrome_header(['page' => $page]);
    chrome_footer(['page' => $page]);
    $csp = \App\Core\SecurityHeaders::currentPublicCsp();
    // Разрешения живут до конца запроса — соседним тестам они не нужны.
    foreach (['pageStyleOrigins', 'pageScriptOrigins'] as $property) {
        (new ReflectionProperty(\App\Core\SecurityHeaders::class, $property))->setValue(null, []);
    }
    assert_contains('https://cdn.probe-css.example', $csp);
    assert_contains('https://cdn.probe-js.example', $csp);
});

test('Подвал: контакты один раз и с иконками, ссылки нижней строки в обеих раскладках', function (): void {
    ensure_test_db();
    Setting::set('contact_phone', '+998 71 000-00-01');
    Setting::set('contact_email', 'probe@example.test');
    $config = ['bottom_links' => [['label' => 'Документы', 'url' => '/documents']]] + FooterConfig::DEFAULTS;
    $uz = require APP_ROOT . '/app/Core/lang/uz.php';

    assert_contains('.site-footer__bottom-links', (string) file_get_contents(APP_ROOT . '/public/assets/css/frontend.css'));
    foreach (['columns', 'minimal'] as $style) {
        FooterConfig::save(['style' => $style] + $config);
        $html = chrome_footer([], 'uz');
        assert_same($style === 'columns', str_contains($html, 'site-footer--columns'), 'раскладка ' . $style);
        assert_same(1, preg_match('#class="site-footer__bottom-links".*?>' . preg_quote((string) $uz['Документы'], '#') . '</a>#s', $html), $style . ': ссылка выведена и переведена');
        if ($style === 'columns') {
            assert_same(1, substr_count(strip_tags($html), 'probe@example.test'), 'почта напечатана один раз');
            $contacts = chrome_tag_with($html, '/<ul class="[^"]*footer-contacts.*?<\/ul>/s');
            assert_same(2, substr_count($contacts, '<svg'), 'у телефона и почты есть иконки');
            assert_contains('+998 71 000-00-01', $contacts);
        }
    }
});

test('Подвал: правая часть нижней полосы стоит рядом с копирайтом, пустая не печатается', function (): void {
    $config = \App\Core\FooterConfig::get();
    assert_not_contains('site-footer__bottom-text', chrome_footer(), 'по умолчанию полоса прежняя');

    foreach (['columns', 'minimal'] as $style) {
        \App\Core\FooterConfig::save(['style' => $style, 'bottom_text' => 'Общая плашка', 'bottom_text_by_lang' => ['uz' => 'Sinov rejimi']] + $config);
        $html = chrome_footer([], 'uz');
        assert_contains('<div class="site-footer__bottom-text">Sinov rejimi</div>', $html, $style);
        assert_true(strpos($html, 'site-footer__bottom-col--left') < strpos($html, 'Sinov rejimi'), 'копирайт идёт первым');
        assert_contains('Общая плашка', chrome_footer([], 'ru'), 'без перевода — общий текст');
    }
});
