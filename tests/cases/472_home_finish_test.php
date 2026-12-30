<?php

declare(strict_types=1);

/*
 * Отделка главной: размер заголовка секции остаётся за настройкой «Дизайна»,
 * а капслока у кнопок обложки и заголовков подвала больше нет.
 */

test('Заголовок секции главной — ровно настройка «Дизайна», без множителя', function () {
    $css = (string) file_get_contents(APP_ROOT . '/public/assets/css/public.min.css');
    assert_not_contains('--home-section-title', $css, 'множитель размера заголовка вернулся');
});

test('Кнопка обложки и заголовок колонки подвала — без капслока', function () {
    foreach ([
        '/public/assets/css/blocks/hero.css' => '/\.hero__cta\s*\{([^}]*)\}/',
        '/public/assets/css/frontend.css' => '/\.site-footer__heading\s*\{([^}]*)\}/',
    ] as $file => $pattern) {
        $css = (string) file_get_contents(APP_ROOT . $file);
        assert_true(preg_match_all($pattern, $css, $found) > 0, 'нет правила в ' . $file);
        assert_not_contains('uppercase', implode("\n", $found[1]), 'капслок вернулся: ' . $file);
    }
});
