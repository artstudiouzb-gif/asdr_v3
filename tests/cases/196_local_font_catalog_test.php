<?php

declare(strict_types=1);

use App\Core\DesignSettings;
use App\Core\LocalGoogleFonts;
use App\Models\Setting;

test('в поставке ровно четыре семейства, все со всеми узбекскими подмножествами', function (): void {
    $root = dirname(__DIR__, 2);

    // Поставка намеренно узкая: каждое семейство — около 90 КБ в репозитории,
    // и лишнее там лежит мёртвым грузом. Остальной каталог скачивается на
    // сервер по выбору в «Дизайне».
    $bundled = ['medeo-sans' => 'Medeo Sans', 'medeo-serif' => 'Medeo Serif', 'noto-sans' => 'Noto Sans', 'noto-serif' => 'Noto Serif'];
    $present = glob($root . '/public/assets/fonts/*', GLOB_ONLYDIR) ?: [];
    assert_same(
        array_keys($bundled),
        array_map('basename', $present),
        'набор шрифтов в поставке изменился'
    );

    foreach ($bundled as $slug => $family) {
        $css = (string) file_get_contents($root . '/public/assets/css/' . $slug . '.css');
        assert_not_contains('https://', $css);
        foreach (['cyrillic-ext', 'cyrillic', 'latin'] as $subset) {
            // У Medeo Serif одно начертание — 400, жирного файла нет вовсе.
            foreach ($slug === 'medeo-serif' ? [400] : [400, 600, 700] as $weight) {
                $pattern = '/\/\*\s*' . preg_quote($subset, '/') . '\s*\*\/\s*'
                    . '@font-face\s*\{(?=[^}]*font-family:\s*\'' . preg_quote($family, '/') . '\';)'
                    // Файл переменный: лицо объявляет диапазон «400 700», а не
                    // одно число, и одна woff2 покрывает все нужные веса.
                    . '(?=[^}]*font-weight:\s*(?:' . $weight . '|\d+\s+\d+);)[^}]*'
                    . "url\\('\\.\\.\\/fonts\\/" . preg_quote($slug, '/') . "\\/([^']+\\.woff2)'\\)[^}]*}/s";
                assert_true((bool) preg_match($pattern, $css, $match), "нет {$family} {$weight} {$subset}");
                $file = $root . '/public/assets/fonts/' . $slug . '/' . $match[1];
                assert_true(is_file($file), "нет {$file}");
                assert_same('wOF2', (string) file_get_contents($file, false, null, 0, 4));
            }
        }
    }
});

test('узбекские Ğ и Ş приходят из шрифта, а не с устройства посетителя', function (): void {
    foreach (['medeo-sans', 'medeo-serif', 'noto-sans', 'noto-serif'] as $slug) {
        $css = (string) file_get_contents(APP_ROOT . '/public/assets/css/' . $slug . '.css');
        preg_match_all('/unicode-range:\s*([^;]+);/', $css, $ranges);
        foreach ([0x011E, 0x011F, 0x015E, 0x015F] as $code) {
            $covered = false;
            foreach (explode(',', implode(',', $ranges[1])) as $range) {
                $ends = explode('-', str_replace('U+', '', trim($range)));
                $covered = $covered || (hexdec($ends[0]) <= $code && $code <= hexdec($ends[1] ?? $ends[0]));
            }
            assert_true($covered, sprintf('%s: буква U+%04X не объявлена ни одним файлом', $slug, $code));
        }
    }

    // Скачанные семейства: latin-ext попадает в копию, но не обязателен.
    $face = static fn (string $subset): string => "/* {$subset} */\n@font-face {\n font-family: 'X';\n font-style: normal;\n"
        . " font-weight: 400;\n src: url(https://fonts.gstatic.com/{$subset}.woff2) format('woff2');\n unicode-range: U+0100;\n}\n";
    $parse = new ReflectionMethod(LocalGoogleFonts::class, 'parseFaces');
    $faces = $parse->invoke(null, $face('vietnamese') . $face('latin-ext') . $face('latin'));
    assert_same(['latin-ext', 'latin'], array_column($faces, 'subset'));
});

test('выбранный каталог подключается только локально и без повторов', function (): void {
    $installed = LocalGoogleFonts::installSelected(['noto-sans', 'noto-sans']);
    assert_true($installed['ok'], $installed['error']);

    Setting::overrideInMemory('design_font_google_body', 'noto-sans');
    Setting::overrideInMemory('design_font_google_heading', 'noto-sans');
    $stylesheets = LocalGoogleFonts::stylesheetsForSelected();
    assert_same(1, count($stylesheets));
    assert_contains('/assets/css/noto-sans.css', $stylesheets[0]);
    assert_not_contains('googleapis.com', $stylesheets[0]);
    assert_not_contains('gstatic.com', $stylesheets[0]);
});

test('неполные для узбекского семейства не предлагаются, остальные ставятся по выбору', function (): void {
    assert_false(isset(DesignSettings::GOOGLE_FONTS['playfair']), 'Playfair Display не содержит cyrillic-ext');
    assert_false(isset(DesignSettings::GOOGLE_FONTS['jost']), 'Jost не содержит cyrillic-ext');

    $installer = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Core/LocalGoogleFonts.php');
    $controller = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Controllers/Admin/DesignController.php');
    assert_contains("'host'] ?? '') !== 'fonts.gstatic.com'", $installer, 'установщик принимает файлы только Google Fonts');
    assert_true(substr_count($controller, 'LocalGoogleFonts::installSelected') >= 2, 'шрифты импортируются перед сохранением и применением конфигурации');
});
