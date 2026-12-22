<?php

declare(strict_types=1);

use App\Core\BlockRenderer;

/*
 * «Карточки»: раскладки, меняющие композицию секции, — «Ведущая карточка»,
 * «Указатель», «Знак на фоне» и «Панель». Поля у них те же, что у «Иконки и
 * текста», поэтому переключение варианта ничего не теряет.
 */

function cards_layout_render(string $variant, array $items): array
{
    return BlockRenderer::render(['id' => 431, 'type' => 'cards_grid', 'custom_css' => null, 'data' => json_encode([
        'title' => 'Направления', 'variant' => $variant, 'items' => $items,
    ])]);
}

test('Карточки: четыре раскладки выводят каждый пункт целиком', function (): void {
    $items = [
        ['icon_svg' => 'target', 'title' => 'Мониторинг целей', 'text' => 'Контроль исполнения', 'url' => '/goals'],
        ['icon_svg' => 'users', 'title' => 'Экспертная сеть', 'text' => 'Эксперты', 'url' => 'javascript:alert(1)'],
    ];
    foreach (['lead', 'index', 'mark', 'panel'] as $variant) {
        $r = cards_layout_render($variant, $items);
        $html = $r['html'];
        assert_contains('class="cards-' . $variant . '"', $html, $variant);
        assert_contains('<h3 class="cards-' . $variant . ($variant === 'lead' ? '__headline' : '__title') . '">Мониторинг целей</h3>', $html, $variant);
        assert_contains('<h3 class="cards-' . $variant . '__title">Экспертная сеть</h3>', $html, $variant);
        assert_contains('<p class="cards-' . $variant . '__text">Контроль исполнения</p>', $html, $variant);
        assert_contains('href="/goals"', $html, $variant);
        assert_contains('tabler-agency-mini-target', $html, $variant);
        assert_not_contains('javascript:', $html, 'ссылка проверяется на выводе: ' . $variant);
        assert_contains('<div class="cards-' . $variant . '__item">', $html, 'пункт без ссылки — не ссылка: ' . $variant);
        assert_not_contains(' style="', $html, $variant);
    }

    assert_contains('cards-panel-box', cards_layout_render('panel', $items)['html'], 'шапка панели внутри тёмной подложки');
    assert_contains('cards-index__go', cards_layout_render('index', $items)['html'], 'у строки-ссылки есть стрелка');
    assert_contains('--cards-emblem:url(', cards_layout_render('lead', $items)['css'], 'эмблема — абсолютным адресом');
});

test('Карточки: общий размер H3 из «Дизайна» не уравнивает заголовок ведущей карточки', function (): void {
    \App\Models\Setting::overrideInMemory('design_fs_h3', '24px');
    $css = \App\Core\Design\Typography::typographyCss();
    assert_same(1, preg_match('~:root body h3\\[class\\]:not\\(([^)]*)\\)~', $css, $m), 'правило H3 выведено');
    foreach (['headline', 'title'] as $part) {
        assert_contains('.cards-lead__' . $part, $m[1] ?? '', $part);
    }
});

test('Ведущая карточка: своё фото на фоне выводится только у первой и только по настройке', function (): void {
    $items = [['icon_svg' => 'target', 'title' => 'Первая'], ['icon_svg' => 'users', 'title' => 'Вторая']];
    $html = static fn (array $data): string => BlockRenderer::render(['id' => 431, 'type' => 'cards_grid', 'custom_css' => null, 'data' => json_encode(
        $data + ['items' => $items],
        JSON_THROW_ON_ERROR
    )])['html'];
    $photo = '/uploads/public/lead.jpg';
    assert_not_contains('cards-lead__photo', $html(['variant' => 'lead']));
    $with = $html(['variant' => 'lead', 'lead_image' => $photo]);
    assert_same(1, substr_count($with, 'class="cards-lead__photo"'));
    assert_contains('lead.jpg', $with);
    assert_true(strpos($with, 'cards-lead__photo') < strpos($with, 'Первая'));
    assert_not_contains('lead.jpg', $html(['variant' => 'panel', 'lead_image' => $photo]));
});

test('Карточки: у раскладок есть рисунок и пояснение в форме, стили подключаются по типу', function (): void {
    $html = \App\Core\BlockData\BlockFieldSchema::formHtml('cards_grid', ['variant' => 'lead']);
    foreach (['Ведущая карточка', 'Указатель', 'Знак на фоне', 'Панель'] as $label) {
        assert_contains($label, $html);
    }
    $css = (string) file_get_contents(APP_ROOT . '/public/assets/css/blocks/cards-layouts.css');
    foreach (['.cards-lead', '.cards-index', '.cards-mark', '.cards-panel'] as $selector) {
        assert_contains($selector . ' {', $css, $selector);
    }
});

test('Карточки: размер и положение иконок раскладки задаёт редактор, старые значения вид не меняют', function (): void {
    $render = static fn (array $data): array => BlockRenderer::render(['id' => 431, 'type' => 'cards_grid', 'custom_css' => null, 'data' => json_encode(
        $data + ['items' => [['icon_svg' => 'target', 'title' => 'Цели', 'text' => 'Контроль']]],
        JSON_THROW_ON_ERROR
    )]);

    // icon_size и icon_position остались от «Иконки и текста» — раскладка их не читает.
    $old = $render(['variant' => 'lead', 'icon_size' => 60, 'icon_position' => 'right']);
    assert_contains('class="cards-lead"', $old['html']);
    assert_not_contains('--cards-icon', $old['css']);

    foreach (['lead', 'index', 'mark', 'panel'] as $variant) {
        assert_contains('.cards-' . $variant . '{--cards-icon:48px;', $render(['variant' => $variant, 'layout_icon_size' => 48])['css'], $variant);
    }
    $lead = $render(['variant' => 'lead', 'lead_icon_size' => 80, 'layout_icon_position' => 'near']);
    assert_contains('--cards-icon-first:80px', $lead['css']);
    assert_contains('class="cards-lead cards-lead--icon-near"', $lead['html']);

    // У каждого положения есть правило, иначе настройка ничего не меняет.
    $css = (string) file_get_contents(APP_ROOT . '/public/assets/css/blocks/cards-layouts.css');
    $field = \App\Core\BlockData\BlockFieldSchema::fields('cards_grid')['layout_icon_position'];
    foreach (array_diff(array_keys($field->options), ['top']) as $position) {
        assert_contains('.cards-lead--icon-' . $position, $css, (string) $position);
    }
});

test('«Эмблема-водяной знак: скрыть» гасит знак у каждого блока, который рисует его своей маской', function (): void {
    $css = '';
    foreach (array_merge(glob(APP_ROOT . '/public/assets/css/blocks/*.css') ?: [], [APP_ROOT . '/public/assets/css/public-layout-polish.css']) as $file) {
        $css .= str_ends_with($file, '.min.css') ? '' : (string) preg_replace('~/\*.*?\*/~s', '', (string) file_get_contents($file));
    }
    preg_match_all('~([^{}]+)\{[^{}]*mask:\s*var\(--[a-z]+-emblem\)~', $css, $rules);
    preg_match_all('~\.design-emblem-off([^{}]+)\{~', $css, $off);
    $hidden = implode(' ', $off[1]);
    $checked = 0;
    foreach (array_unique(array_map('trim', $rules[1])) as $selector) {
        if (str_contains($selector, 'design-secmark-emblem')) {
            continue; // метка заголовка — своя настройка
        }
        $checked++;
        assert_contains((string) preg_replace('~::(before|after)$~', '', $selector), $hidden, $selector);
    }
    assert_true($checked >= 4, 'правила со знаком найдены');
});
