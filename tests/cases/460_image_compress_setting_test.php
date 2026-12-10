<?php

declare(strict_types=1);

use App\Core\Config;
use App\Core\Media;
use App\Core\Uploader;
use App\Models\Setting;

// «Сжимать фотографии»: выключенная настройка оставляет загрузку как есть и
// показывает оригиналы вместо WebP-копий — и у снимков, загруженных раньше.

test('Сжатие выключено: загрузка хранит оригинал, сайт отдаёт его вместо копий (БД)', function () {
    ensure_test_db();
    if (!extension_loaded('gd') || !function_exists('imagewebp')) {
        skip_test('GD/webp недоступны');
    }
    $diskBase = rtrim((string) Config::get('paths.public_uploads', ''), '/');
    $urlPrefix = rtrim((string) Config::get('paths.public_uploads_url', '/uploads/public'), '/');
    if ($diskBase === '' || !is_dir($diskBase) || !is_writable($diskBase)) {
        skip_test('каталог загрузок недоступен');
    }

    // Старый снимок с готовой копией: при сжатии карточка берёт копию.
    $name = 'compress-test-' . bin2hex(random_bytes(4));
    $img = imagecreatetruecolor(1200, 600);
    imagejpeg($img, $diskBase . '/' . $name . '.jpg', 90);
    imagewebp($img, $diskBase . '/' . $name . '-400.webp', 80);
    $url = $urlPrefix . '/' . $name . '.jpg';

    // Новая загрузка: шире предела оригинала, при сжатии её бы уменьшили.
    $source = tempnam(sys_get_temp_dir(), 'cmp');
    $wide = imagecreatetruecolor(Uploader::originalMaxWidth() + 400, 300);
    imagejpeg($wide, $source, 90);
    $stored = null;

    try {
        Setting::set(Uploader::COMPRESS_SETTING, '1');
        assert_true(Uploader::compressionEnabled(), 'по умолчанию сжатие включено');
        assert_same($urlPrefix . '/' . $name . '-400.webp', Media::thumbUrl($url), 'при сжатии миниатюра — копия');

        Setting::set(Uploader::COMPRESS_SETTING, '0');
        assert_false(Uploader::compressionEnabled());
        assert_same($url, Media::thumbUrl($url), 'без сжатия миниатюра — оригинал');
        assert_not_contains('.webp', Media::picture($url, 'Снимок'), 'без сжатия в picture нет копий');

        $stored = Uploader::storeFromPath($source, 'wide.jpg', (int) filesize($source), 'public', null, false);
        $path = $diskBase . '/' . (string) $stored['stored_name'];
        [$w] = getimagesize($path) ?: [0];
        assert_same(Uploader::originalMaxWidth() + 400, $w, 'оригинал не уменьшен');
        $base = preg_replace('/\.[^.]+$/', '', $path);
        assert_false(is_file($base . '-800.webp'), 'копии не созданы');
    } finally {
        foreach (glob($diskBase . '/' . $name . '*') ?: [] as $f) {
            @unlink($f);
        }
        if (is_array($stored)) {
            $path = $diskBase . '/' . (string) $stored['stored_name'];
            foreach (glob(preg_replace('/\.[^.]+$/', '', $path) . '*') ?: [] as $f) {
                @unlink($f);
            }
        }
        @unlink($source);
    }
});
