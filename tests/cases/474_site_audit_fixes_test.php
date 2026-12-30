<?php

declare(strict_types=1);

use App\Controllers\Site\SecurityTxtController;
use App\Core\Database;
use App\Core\LocalePreference;
use App\Core\Uploader;
use App\Models\PhotoAlbum;

test('Альбомы без перевода не попадают в списки другого языка (БД)', function () {
    ensure_albums_tables();
    $pdo = Database::pdo();
    $pdo->exec('DELETE FROM photo_albums');
    $translated = (int) PhotoAlbum::create('Birinçi');
    $only = (int) PhotoAlbum::create('Ikkinçi');
    $blank = (int) PhotoAlbum::create('Uçinçi');
    $add = $pdo->prepare('INSERT INTO photo_album_translations (album_id, lang, title, description) VALUES (?, ?, ?, ?)');
    // Основной язык базы бывает разным — берём заведомо другой.
    $default = App\Models\Language::defaultCode();
    $lang = $default === 'en' ? 'ru' : 'en';
    $add->execute([$translated, $lang, 'First', '']);
    $add->execute([$blank, $lang, ' ', '']);

    foreach ([PhotoAlbum::all(true, $lang), PhotoAlbum::forHome(8, $lang), PhotoAlbum::publishedSlice(8, 0, $lang)] as $rows) {
        assert_same(['First'], array_column($rows, 'title'));
    }
    assert_same(1, PhotoAlbum::publishedTotal($lang), 'полоса страниц считает те же альбомы');
    assert_same(3, count(PhotoAlbum::all(true, $default)));
    assert_same(3, PhotoAlbum::publishedTotal());
    assert_true($only > 0);
});

test('Кадр ленты ужимается до предела, меньший не трогается', function () {
    $file = tempnam(sys_get_temp_dir(), 'lim_');
    imagejpeg(imagecreatetruecolor(2000, 1000), $file, 95);
    assert_true(Uploader::limitWidth($file, 800));
    assert_same([800, 400], array_slice((array) getimagesize($file), 0, 2));
    $before = hash_file('sha256', $file);
    assert_false(Uploader::limitWidth($file, 800), 'второй раз уменьшать нечего');
    assert_same($before, hash_file('sha256', $file));
    unlink($file);
});

test('security.txt: обязательные поля есть, без адреса файла нет', function () {
    $txt = SecurityTxtController::text('info@agency.uz', 'https://agency.uz/', ['uz', 'ru'], 1767225600);
    assert_contains("Contact: mailto:info@agency.uz\n", $txt);
    assert_contains("Expires: 2026-06-30T00:00:00Z\n", $txt);
    assert_contains("Preferred-Languages: uz, ru\n", $txt);
    assert_contains("Canonical: https://agency.uz/.well-known/security.txt\n", $txt);
    assert_same('', SecurityTxtController::text('', 'https://agency.uz', ['uz'], 0));
    assert_same('', SecurityTxtController::text("a@b.uz\nContact: x", 'https://agency.uz', ['uz'], 0));
    assert_false(LocalePreference::managesPath('/.well-known/security.txt'), 'языковой редирект файл не уводит');
});
