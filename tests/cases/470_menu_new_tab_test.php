<?php

declare(strict_types=1);

/*
 * «Открывать в новой вкладке» у произвольной ссылки меню: настройка доезжает
 * до шапки и подвала и не действует на страницы своего сайта.
 */

use App\Core\Locale;
use App\Models\MenuItem;

test('Меню: произвольная ссылка открывается в новой вкладке, страница сайта — на месте (БД)', function () {
    ensure_test_db();
    $lang = Locale::current();
    $base = ['lang' => $lang, 'is_active' => 1, 'new_tab' => 1];
    $parentId = MenuItem::create($base + ['title' => 'Портал', 'url_type' => 'custom', 'url_value' => 'https://example.com/portal']);
    $childId = MenuItem::create($base + ['title' => 'Вложенная', 'url_type' => 'custom', 'url_value' => 'https://example.com/child', 'parent_id' => $parentId]);
    $newsId = MenuItem::create($base + ['title' => 'Свои новости', 'url_type' => 'news_index', 'url_value' => null]);
    assert_same(0, (int) (MenuItem::findById($newsId)['new_tab'] ?? 1), 'своему разделу настройка не сохраняется');

    $tag = static function (string $html, string $href): string {
        assert_same(1, preg_match('~<a [^>]*href="' . preg_quote($href, '~') . '"[^>]*>~', $html, $m), 'ссылка выведена: ' . $href);

        return $m[0];
    };
    $header = render_site_header();
    foreach (['https://example.com/portal', 'https://example.com/child'] as $href) {
        assert_contains('target="_blank" rel="noopener"', $tag($header, $href));
    }
    assert_same(2, substr_count($header, 'link-external'), 'стрелка — только у ссылок в новую вкладку');
    assert_contains('visually-hidden"> (' . t('Откроется в новой вкладке'), $header);

    assert_false(\App\Core\SectionMenu::isUrlActive('https://portal.invalid/', '/'), 'чужой сайт не подсвечен как открытая страница');
    assert_false(\App\Core\SectionMenu::isCurrentPath('https://portal.invalid/news', '/news'));

    MenuItem::update($childId, ['new_tab' => 0, 'title' => 'Вложенная', 'url_type' => 'custom', 'url_value' => 'https://example.com/child', 'parent_id' => $parentId] + $base);
    assert_not_contains('_blank', $tag(render_site_header(), 'https://example.com/child'), 'снятая галочка возвращает обычную ссылку');
});
