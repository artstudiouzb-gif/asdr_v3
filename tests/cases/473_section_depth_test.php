<?php

declare(strict_types=1);

use App\Core\AccentContrast;

/*
 * Светлые секции и тёмные поверхности получили переход тона вместо ровной
 * заливки. Цвета смешиваются из акцента и navy «Дизайна», поэтому долю
 * акцента держит контраст текста, а не глаз.
 */

test('Переход тона секций и подвала не отнимает контраст у текста', function () {
    $css = theme_css();
    $share = static function (string $token) use ($css): float {
        assert_true(preg_match('/' . $token . ':\s*([^;]+);/', $css, $rule) === 1, 'нет токена ' . $token);
        assert_true(preg_match_all('/var\(--gov-teal\) (\d+)%/', $rule[1], $found) > 0, $token . ' не от акцента');
        assert_not_contains('url(', $rule[1], 'узоров на фоне нет');

        return max(array_map('intval', $found[1])) / 100;
    };
    $mix = static function (string $over, string $under, float $part): string {
        [$a, $b] = [AccentContrast::toRgb($over), AccentContrast::toRgb($under)];

        return AccentContrast::toHex([
            (int) round($a[0] * $part + $b[0] * (1 - $part)),
            (int) round($a[1] * $part + $b[1] * (1 - $part)),
            (int) round($a[2] * $part + $b[2] * (1 - $part)),
        ]);
    };

    // Палитра сайта: акцент, его вариант для текста, фон страницы, navy.
    [$accent, $link, $page, $navy] = ['#1796cb', '#12749e', '#f8fafc', '#052140'];
    foreach (['--section-tint' => $page, '--section-light' => '#ffffff'] as $token => $base) {
        $ratio = AccentContrast::ratio($link, $mix($accent, $base, $share($token)));
        assert_true($ratio >= AccentContrast::AA_NORMAL, $token . ': ссылка ' . round($ratio, 2) . ':1');
    }

    // Текст на тёмном — белый с прозрачностью .82 (ссылки подвала, карточка).
    $lit = $mix($accent, $navy, $share('--navy-depth'));
    $ratio = AccentContrast::ratio($mix('#ffffff', $lit, 0.82), $lit);
    assert_true($ratio >= AccentContrast::AA_NORMAL, '--navy-depth: текст ' . round($ratio, 2) . ':1');
});
