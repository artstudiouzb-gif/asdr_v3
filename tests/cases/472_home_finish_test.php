<?php

declare(strict_types=1);

/*
 * Отделка главной: размер заголовка секции остаётся за настройкой «Дизайна»,
 * а капслока у кнопок обложки и заголовков подвала больше нет.
 */

test('Заголовок секции главной считается от настройки «Дизайна», а не числом', function () {
    $css = (string) file_get_contents(APP_ROOT . '/public/assets/css/public.min.css');
    // Множитель обязан стоять на корне: на самом заголовке переменная
    // ссылалась бы на себя, и размер молча обнулялся бы до унаследованного.
    assert_true(
        preg_match('/:root\{[^}]*--home-section-title:clamp\(var\(--font-size-h2,[^;}]*calc\(var\(--font-size-h2,\s*1\.75rem\)\s*\*\s*1\.28\)/', $css) === 1,
        'размер заголовка секции главной не связан с --font-size-h2'
    );
    assert_true(
        preg_match('/\.site-home \.section-head__title\{--font-size-h2:var\(--home-section-title\)/', $css) === 1,
        'у --home-section-title нет потребителя'
    );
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
