<?php

declare(strict_types=1);

use App\Core\Icon;

test('Icon: валидирует ключи и рендерит локальный Tabler-спрайт', function (): void {
    assert_same('home', Icon::cleanName(' tabler-home '));
    assert_same('', Icon::cleanName('<svg><path/></svg>'));
    assert_same('', Icon::cleanName('home" onclick="alert(1)'));
    assert_same('', Icon::cleanName('definitely-not-a-tabler-icon'));
    assert_same('device-floppy', Icon::resolvedName('save'));

    $html = Icon::render('home', 20, 'test-icon', 1.8);
    assert_contains('class="icon icon-tabler test-icon"', $html);
    assert_contains('#tabler-home', $html);
    assert_contains('stroke-width="1.8"', $html);
    assert_not_contains('<path', $html, 'геометрия иконки должна находиться только в спрайте');
});

test('Локальный каталог Tabler синхронизирован и пригоден для пикера', function (): void {
    $catalogPath = APP_ROOT . '/public/assets/vendor/tabler/tabler-icons.json';
    $spritePath = APP_ROOT . '/public/assets/vendor/tabler/tabler-sprite.svg';

    assert_true(is_file($catalogPath), 'каталог иконок существует');
    assert_true(is_file($spritePath), 'SVG-спрайт существует');
    assert_true(is_file(APP_ROOT . '/public/assets/vendor/tabler/LICENSE'), 'лицензия пакета сохранена');

    $catalog = json_decode((string) file_get_contents($catalogPath), true);
    assert_true(is_array($catalog));
    assert_same('@tabler/icons-sprite', $catalog['source'] ?? '');
    assert_true(count($catalog['icons'] ?? []) > 5000, 'каталог содержит полный набор Tabler');
    assert_true(in_array('home', $catalog['icons'] ?? [], true));
    assert_true(in_array('brand-telegram', $catalog['icons'] ?? [], true));

    $adminJs = (string) file_get_contents(APP_ROOT . '/public/assets/js/admin.js');
    assert_contains('asdr-icon-catalog', $adminJs);
    assert_contains('window.asdrTablerIcon', $adminJs);
    assert_contains('data-icon-picker-open', $adminJs);
});

test('UI-шаблоны не содержат собственную геометрию иконок и emoji', function (): void {
    $roots = [
        APP_ROOT . '/app/Views/install',
        APP_ROOT . '/app/Views/site',
        APP_ROOT . '/templates/blocks',
        APP_ROOT . '/templates/widgets',
    ];

    foreach ($roots as $root) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            assert_not_contains('<svg', $source, $file->getPathname() . ': используйте Icon::render');
            assert_true(
                preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $source) !== 1,
                $file->getPathname() . ': emoji не должны заменять UI-иконки'
            );
        }
    }

    $demo = (string) file_get_contents(APP_ROOT . '/database/demo_assets/home_blocks.json');
    $demoUz = (string) file_get_contents(APP_ROOT . '/database/demo_assets/home_blocks_uz.json');
    assert_not_contains('"icon_svg": "<svg', $demo);
    assert_contains('"icon_svg": "building"', $demo);
    assert_not_contains('"icon_svg": "<svg', $demoUz);
    assert_contains('"icon_svg": "building"', $demoUz);
});

test('Свои иконки агентства доступны в пикере и выводятся с геометрией и акцентом', function (): void {
    $source = (string) file_get_contents(APP_ROOT . '/scripts/icons/agency.svg');
    preg_match_all('~<symbol id="tabler-(agency-[a-z-]+)"~', $source, $m);
    assert_true(count($m[1]) >= 15, 'набор не пуст');
    foreach (['/^agency-mini-/' => 'viewBox="2 2 44 44" fill="none" stroke="currentColor" stroke-width="2"', '/^agency-(?!mini-)/' => 'viewBox="0 0 96 96" fill="none" stroke="currentColor" stroke-width="3"'] as $kind => $frame) {
        assert_same(count(preg_grep($kind, $m[1]) ?: []), substr_count($source, $frame), 'поле и толщина линии у набора одни: ' . $kind);
    }
    preg_match_all('~<mask id="([^"]+)"~', $source, $masks);
    preg_match_all('~url\(#([^)]+)\)~', $source, $used);
    assert_same($masks[1], array_values(array_unique($masks[1])), 'имена масок не повторяются');
    sort($masks[1]);
    sort($used[1]);
    assert_same($masks[1], $used[1], 'каждая маска используется, и каждая ссылка ведёт на маску');
    $catalog = json_decode((string) file_get_contents(APP_ROOT . '/public' . Icon::CATALOG_PATH), true);
    assert_same($m[1], array_slice($catalog['icons'], 0, count($m[1])), 'в пикере свои иконки первые');

    foreach ($m[1] as $name) {
        assert_same($name, Icon::cleanName($name));
        $page = Icon::injectSprite('<html><body>' . Icon::render($name, 44) . '</body></html>');
        assert_contains('icon-agency', $page, $name);
        assert_contains('<symbol id="tabler-' . $name . '"', $page, $name);
        assert_contains('class="icon-accent"', $page, $name);
    }
    assert_not_contains('icon-agency', Icon::render('home', 44));
    assert_contains('tabler-icons.json?v=', Icon::browserConfigHtml(), 'каталог не залипает в кэше браузера');
});

test('Знаки соцсетей и кнопка видео сплошные, у даты новости нет значка', function (): void {
    foreach (['telegram', 'facebook', 'instagram', 'youtube', 'x', 'linkedin'] as $network) {
        $page = \App\Core\Icon::injectSprite('<body>' . \App\Core\SocialIcons::glyph($network) . '</body>');
        assert_contains('<use href="#tabler-brand-' . $network . '-filled"', $page, $network . ' сплошной');
        assert_contains('<symbol id="tabler-brand-' . $network . '-filled"', $page, 'рисунок ' . $network . ' есть в спрайте');
    }
    assert_contains('#tabler-player-play-filled', \App\Core\Icon::solid('player-play', 24), 'треугольник сплошной');
    assert_contains('#tabler-brand-vk"', \App\Core\SocialIcons::glyph('vk'), 'без сплошного рисунка остаётся контурный');

    $feed = render_view('app/Views/site/_news_rhythm_card.php', [
        'card' => ['url' => '#', 'title' => 'Проба', 'published_at' => '2026-07-19 10:00:00'],
        'slot' => \App\Core\NewsFeedRhythm::SLOT_COMPACT, 'cardEager' => false,
        'cardDate' => static fn (string $date): string => $date,
    ]);
    assert_contains('relnews-card__date', $feed, 'дата на месте');
    assert_true(!str_contains($feed, '#tabler-calendar'), 'значка календаря нет');
});

test('Каталог иконок в панели открывается со своими иконками', function (): void {
    // Само окно — пустой поиск и порядок групп — проверяет admin-visual.spec.js.
    assert_true(
        preg_match('~asdr-icon-catalog" content="[^"]+\?v=\d{6,}"~', \App\Core\Icon::browserConfigHtml()) === 1,
        'адрес каталога с отпечатком'
    );
    $catalog = json_decode((string) file_get_contents(APP_ROOT . '/public' . \App\Core\Icon::CATALOG_PATH), true);
    $own = array_values(array_filter($catalog['icons'], static fn (string $name): bool => str_starts_with($name, 'agency-')));
    assert_same($own, array_slice($catalog['icons'], 0, count($own)), 'свои иконки первые');
    $labelled = array_keys(\App\Core\OwnIcons::labels());
    assert_same([], array_values(array_diff($own, $labelled)), 'у каждой своей иконки есть русская подпись');
});

test('Иконки содержимого: своим набором на выводе, настройка возвращает стандартные', function (): void {
    $saved = \App\Models\Setting::get('design_own_icons', '');
    \App\Models\Setting::set('design_own_icons', 'on');
    try {
        $name = static fn (string $icon, int $size): string => \App\Core\OwnIcons::nameFor($icon, $size);
        assert_same('agency-mini-region', $name('map-2', 26), 'в плитке — простой рисунок');
        assert_same('agency-region', $name('map-2', 64), 'крупно — подробный');
        assert_same('agency-mini-region', $name('agency-region', 26), 'выбранный подробный в плитке упрощается');
        assert_same('agency-mini-time', $name('clock', 64), 'нет подробного — остаётся простой');
        assert_same('accessible', $name('accessible', 26), 'без своего рисунка — прежняя иконка');
        assert_same('', $name('нет-такой', 26));

        // Каждое соответствие ведёт на существующий рисунок и взято у настоящей иконки.
        $map = (new ReflectionClassConstant(\App\Core\OwnIcons::class, 'SAME_MEANING'))->getValue();
        $seen = [];
        foreach ($map as $key => $names) {
            assert_true(isset(\App\Core\OwnIcons::LABELS[$key]), $key . ' подписан');
            assert_true(\App\Core\Icon::isAvailable('agency-mini-' . $key), 'рисунок ' . $key . ' есть');
            foreach ($names as $tabler) {
                assert_true(\App\Core\Icon::isAvailable($tabler), $tabler . ' есть в Tabler');
                assert_true(!isset($seen[$tabler]), $tabler . ' назван один раз');
                $seen[$tabler] = true;
            }
        }

        $block = ['id' => 7301, 'type' => 'counters', 'custom_css' => '', 'data' => json_encode([
            'items' => [['value' => '14', 'label' => 'регионов', 'icon_svg' => 'map-2']],
        ])];
        assert_contains('#tabler-agency-mini-region', (string) \App\Core\BlockRenderer::render($block)['html']);
        \App\Models\Setting::set('design_own_icons', 'off');
        assert_contains('#tabler-map-2', (string) \App\Core\BlockRenderer::render($block)['html'], 'стандартные возвращаются');
    } finally {
        \App\Models\Setting::set('design_own_icons', $saved);
    }
});
