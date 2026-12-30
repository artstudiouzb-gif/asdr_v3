<?php

declare(strict_types=1);

/**
 * Карточки и токены сетки. Дефекты видны на любом наполнении, поэтому
 * проверяем их по стилям, а не по демо-контенту.
 */

test('Карточки: у заголовка нет стрелки «→»', function () {
    $css = theme_css() . (string) file_get_contents(APP_ROOT . '/public/assets/css/public-home.css');

    // Стрелка рисовалась у заголовка любой карточки — и у ссылки, где она
    // повторяет очевидное, и у карточки без ссылки, где обещает переход,
    // которого нет (DESIGN_PLAN 4.4). Снята целиком, вместе с отменой на главной.
    assert_false(
        (bool) preg_match('/\.feature-card__title::after\s*\{[^}]*content:\s*"[^"]*→/u', $css),
        'у заголовка карточки не должно быть стрелки'
    );
});

test('Карточки: номер не спорит с заголовком', function () {
    $css = theme_css();

    // Номер направления был 2.6rem при заголовке 1.12rem. После перевода
    // типографики на шкалу проверяем ступень, а не число.
    assert_true(
        (bool) preg_match('/\.feature-card::after \{.*?font-size: var\((--step-{1,2}\d+)\)/s', $css, $m),
        'размер номера карточки должен браться из шкалы'
    );
    assert_true(
        in_array($m[1], ['--step--4', '--step--3', '--step--2', '--step--1', '--step-0', '--step-1', '--step-2', '--step-3'], true),
        'номер карточки должен быть не крупнее --step-3 (1.4rem), сейчас ' . $m[1]
    );
});

test('Карточки новостей: ровные интервалы вместо растянутого промежутка', function () {
    $css = theme_css();

    // margin-top: auto прижимал анонс к низу, и расстояние «заголовок → анонс»
    // у соседей по ряду отличалось вдвое.
    assert_not_contains('.relnews-card__excerpt { margin-top: auto; }', $css);
    assert_contains('.relnews-card__excerpt { margin-top: 0; }', $css);
    assert_contains('-webkit-line-clamp: 3;', $css);
});

test('Карточки с фото: изображение не окружено внутренней рамкой', function () {
    $css = theme_css();

    assert_true(
        (bool) preg_match('/\.relnews-card\s*\{[^}]*padding:\s*0 0 14px;[^}]*overflow:\s*hidden;/s', $css),
        'фото похожей новости должно начинаться от внешнего контура карточки'
    );
    assert_contains('.relnews-card__media { border-radius: 0; }', $css);
    assert_contains('.album-card__body { padding: 14px; }', $css);
    assert_contains('.catcard--with-image { padding: 0 24px 24px; }', $css);
    assert_contains('margin-inline: -24px;', $css);
});

test('Карточки: материал без изображения получает фирменную подложку', function () {
    $css = theme_css();

    assert_contains('span.imgcard__media', $css);
    assert_contains('mask: var(--gov-emblem) center / 58% no-repeat;', $css);
    assert_contains('mask: var(--gov-emblem) center / 44% no-repeat;', $css);
});

test('Карточки: подпись читается и на светлом фото', function () {
    $css = theme_css();

    // Прежний градиент начинал затемнение только на 30% высоты и оставлял
    // белый заголовок на светлом небе почти без контраста.
    // Считаем худший случай: белая подпись, чисто белый кадр, верх подписи
    // из двух строк — 58% высоты.
    assert_true(preg_match('/\.imgcard__overlay\s*\{[^}]*linear-gradient\(180deg,([^;]+)\);/', $css, $rule) === 1, 'нет затемнения');
    preg_match_all('/rgba\((\d+),(\d+),(\d+),([\d.]+)\)\s*(\d+)%/', $rule[1], $stops, PREG_SET_ORDER);
    $alpha = 0.0;
    foreach ($stops as $i => $stop) {
        $next = $stops[$i + 1] ?? null;
        if ($next !== null && (int) $stop[5] <= 58 && (int) $next[5] >= 58) {
            $share = (58 - (int) $stop[5]) / ((int) $next[5] - (int) $stop[5]);
            $alpha = (float) $stop[4] + ((float) $next[4] - (float) $stop[4]) * $share;
        }
    }
    $light = 0.0;
    foreach ([1 => 0.2126, 2 => 0.7152, 3 => 0.0722] as $channel => $weight) {
        $value = (255 * (1 - $alpha) + (int) $stops[0][$channel] * $alpha) / 255;
        $light += $weight * ($value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4);
    }
    assert_true(1.05 / ($light + 0.05) >= 4.5, 'подпись на белом кадре: ' . round(1.05 / ($light + 0.05), 2) . ':1');
});

test('Токены: один радиус и подвал по числу колонок', function () {
    $base = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/frontend.css');
    $theme = theme_css();

    // Радиус объявляется один раз — в tokens.css (тест 309); вторая копия в
    // базе или теме совпадала бы с первой только до первой правки.
    $tokens = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/tokens.css');
    assert_same(0, preg_match('/--radius:\s*\d/', $base), 'база не объявляет свой --radius');
    assert_same(0, preg_match('/--radius:\s*\d/', $theme), 'тема не объявляет свой --radius');
    assert_same(1, preg_match('/--radius:\s*\d+px/', $tokens), 'радиус объявлен в токенах');

    // Жёсткие три колонки оставляли пустую треть, когда настроены две.
    assert_contains('grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr));', $base);
});
