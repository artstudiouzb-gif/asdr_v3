<?php

declare(strict_types=1);

use App\Core\Database;
use App\Models\Language;

test('Скрытый язык: посетителю не виден, супер-админу виден, язык по умолчанию не скрывается', function () {
    $active = [
        ['code' => 'uz', 'is_default' => 1, 'is_public' => 0],
        ['code' => 'ru', 'is_default' => 0, 'is_public' => 1],
        ['code' => 'en', 'is_default' => 0, 'is_public' => 0],
        // Строка до миграции: колонки ещё нет — язык открыт, как и был.
        ['code' => 'tr', 'is_default' => 0],
    ];
    $codes = static fn (array $rows): array => array_column($rows, 'code');

    assert_same(['uz', 'ru', 'tr'], $codes(Language::forSite($active, false)));
    assert_same(['uz', 'ru', 'en', 'tr'], $codes(Language::forSite($active, true)));
});

test('Скрытый язык: нет в открытом списке, остаётся в админском (БД)', function () {
    ensure_test_db();
    $pdo = Database::pdo();
    $pdo->exec("DELETE FROM languages WHERE code = 'xx'");
    $id = Language::create(['code' => 'xx', 'name' => 'Тест', 'is_active' => true, 'is_public' => false]);

    assert_true(in_array('xx', Language::activeCodes(), true));
    assert_false(in_array('xx', Language::publicCodes(), true));
    // Без входа в панель предпросмотра нет.
    assert_false(in_array('xx', Language::siteCodes(), true));

    Language::update($id, ['code' => 'xx', 'name' => 'Тест', 'is_active' => true, 'is_public' => true]);
    assert_true(in_array('xx', Language::publicCodes(), true));

    Language::delete($id);
});

test('Скрытый язык: его адресов нет в карте сайта и RSS (БД)', function () {
    ensure_test_db();
    $pdo = Database::pdo();
    $pdo->exec("DELETE FROM languages WHERE code = 'xx'");
    $id = Language::create(['code' => 'xx', 'name' => 'Тест', 'is_active' => true, 'is_public' => false]);

    // Новость своей записью и страница с переводом отдельной записью.
    $pdo->exec("INSERT INTO news (title, slug, status, lang, published_at, created_at, updated_at)
                VALUES ('Скрытая', 'hidden-news', 'published', 'xx', '2026-09-01 10:00:00', NOW(), NOW())");
    $pdo->exec("INSERT INTO pages (title, slug, lang, entity_type, status, created_at, updated_at)
                VALUES ('Открытая', 'open-page', 'ru', 'page', 'published', NOW(), NOW())");
    $pageId = (int) $pdo->lastInsertId();
    $pdo->exec("UPDATE pages SET translation_group_id = {$pageId} WHERE id = {$pageId}");
    $pdo->exec("INSERT INTO pages (title, slug, lang, translation_group_id, entity_type, status, created_at, updated_at)
                VALUES ('Скрытая', 'hidden-page', 'xx', {$pageId}, 'page', 'published', NOW(), NOW())");
    $pdo->exec("INSERT INTO photo_albums (title, slug, is_published) VALUES ('Альбом', 'open-album', 1)");
    $albumId = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO photo_album_translations (album_id, lang, title) VALUES ({$albumId}, 'xx', 'Скрытый')");

    $render = static function (): array {
        ob_start();
        (new App\Controllers\Site\SitemapController())->rss();

        return [App\Controllers\Site\SitemapController::sitemapXml('https://example.uz'), (string) ob_get_clean()];
    };

    [$map, $rss] = $render();
    assert_contains('<loc>https://example.uz/open-page</loc>', $map, 'открытая версия остаётся');
    assert_contains('<loc>https://example.uz/albums/open-album</loc>', $map);
    assert_not_contains('/xx/', $map, 'скрытый язык отвечает 404 — в карте ему не место');
    assert_not_contains('hreflang="xx"', $map);
    assert_not_contains('hidden-news', $rss);

    // Открыли язык — адреса появились.
    Language::update($id, ['code' => 'xx', 'name' => 'Тест', 'is_active' => true, 'is_public' => true]);
    [$map, $rss] = $render();
    assert_contains('<loc>https://example.uz/xx/hidden-page</loc>', $map);
    assert_contains('<loc>https://example.uz/xx/news/hidden-news</loc>', $map);
    assert_contains('<loc>https://example.uz/xx/albums/open-album</loc>', $map);
    assert_contains('hidden-news', $rss);

    Language::delete($id);
});
