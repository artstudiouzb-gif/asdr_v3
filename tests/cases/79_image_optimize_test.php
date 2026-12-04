<?php

declare(strict_types=1);

use App\Core\Uploader;

// Оптимизация изображений: даунскейл слишком большого оригинала + webp-варианты.

test('optimizeImage уменьшает слишком широкий оригинал и создаёт webp', function () {
    if (!extension_loaded('gd') || !function_exists('imagewebp')) {
        skip_test('GD/webp недоступны');
    }
    $dir = sys_get_temp_dir() . '/imgopt_' . bin2hex(random_bytes(3));
    @mkdir($dir);
    $path = $dir . '/big.jpg';
    $img = imagecreatetruecolor(3200, 1800);
    imagefilledrectangle($img, 0, 0, 3200, 1800, imagecolorallocate($img, 30, 80, 140));
    imagejpeg($img, $path, 90);

    Uploader::optimizeImage($path);

    [$w] = getimagesize($path);
    assert_true($w <= Uploader::originalMaxWidth(), "оригинал уменьшен до <= максимума (стал {$w}px)");
    assert_true(is_file($dir . '/big.webp'), 'создан webp полного размера');
    assert_true(is_file($dir . '/big-800.webp'), 'создан webp 800px');

    // Уборка.
    foreach (glob($dir . '/*') ?: [] as $f) { @unlink($f); }
    @rmdir($dir);
});

test('originalMaxWidth в разумных пределах', function () {
    $w = Uploader::originalMaxWidth();
    assert_true($w >= 1200 && $w <= 4000, 'ширина ограничена диапазоном 1200..4000');
});

/** Снимок с шумом, уже сжатый как следует: пересжатие в WebP его не облегчает. */
function optimized_noisy_jpeg(string $path, int $w, int $h): void
{
    $img = imagecreatetruecolor($w, $h);
    mt_srand(7);
    for ($y = 0; $y < $h; $y += 2) {
        for ($x = 0; $x < $w; $x += 2) {
            imagefilledrectangle($img, $x, $y, $x + 1, $y + 1, imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
        }
    }
    imagejpeg($img, $path, 40);
}

test('уже оптимизированный JPEG показывается сам: полная WebP-копия не остаётся', function () {
    if (!extension_loaded('gd') || !function_exists('imagewebp')) {
        skip_test('GD/webp недоступны');
    }
    $dir = sys_get_temp_dir() . '/imgopt_' . bin2hex(random_bytes(3));
    @mkdir($dir);
    $path = $dir . '/ready.jpg';
    optimized_noisy_jpeg($path, 1000, 600);
    $before = hash_file('sha256', $path);

    try {
        Uploader::optimizeImage($path);
        assert_false(is_file($dir . '/ready.webp'), 'копия не легче оригинала — браузер получает сам оригинал');
        assert_true(is_file($dir . '/ready-800.webp'), 'уменьшенная копия для узких экранов остаётся');
        assert_same($before, hash_file('sha256', $path), 'оригинал не тронут');

        // Пакетная обработка считает такой снимок готовым, а не пересжимает его по кругу.
        $batch = \App\Core\ImageBatchOptimizer::run($dir);
        assert_same(1, $batch['skipped'], 'снимок без полной копии считается обработанным');

        // Полная копия, оставшаяся от прежнего правила, обрабатывается заново и уходит.
        copy($dir . '/ready-800.webp', $dir . '/ready.webp');
        file_put_contents($dir . '/ready.webp', str_repeat('x', (int) filesize($path)));
        $batch = \App\Core\ImageBatchOptimizer::run($dir);
        assert_same(1, $batch['optimized'], 'старая тяжёлая копия ведёт к повторной обработке');
        assert_false(is_file($dir . '/ready.webp'), 'старая копия удалена');
    } finally {
        foreach (glob($dir . '/*') ?: [] as $f) { @unlink($f); }
        @rmdir($dir);
    }
});

test('без полной WebP-копии крупнейшим кандидатом srcset идёт сам оригинал', function () {
    if (!extension_loaded('gd') || !function_exists('imagewebp')) {
        skip_test('GD/webp недоступны');
    }
    $dir = APP_ROOT . '/public/uploads/public';
    $name = 'srcset-orig-' . bin2hex(random_bytes(3));
    $path = $dir . '/' . $name . '.jpg';
    optimized_noisy_jpeg($path, 1280, 720);

    try {
        Uploader::optimizeImage($path);
        assert_false(is_file($dir . '/' . $name . '.webp'), 'полной копии у оптимизированного снимка нет');

        $html = \App\Core\Media::picture('/uploads/public/' . $name . '.jpg', 'Лицо', null, null, '', true, '100vw');
        assert_true(!str_contains($html, 'type="image/webp"'), 'источник только с копиями не перекрывает оригинал');
        assert_contains($name . '-800.webp 800w', $html);
        assert_contains('/uploads/public/' . $name . '.jpg 1280w', $html, 'оригинал 1280px доступен браузеру');
    } finally {
        foreach (glob($dir . '/' . $name . '*') ?: [] as $f) { @unlink($f); }
    }
});
