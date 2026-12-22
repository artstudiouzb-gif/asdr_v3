<?php

declare(strict_types=1);

use App\Core\RedirectException;
use App\Core\Slug;

test('Закодированный slug: регистр байтов — один адрес, другой адрес — другой', function (): void {
    assert_true(Slug::same('o%CA%BBtkazildi', 'o%ca%bbtkazildi'));
    assert_true(Slug::same('oʻtkazildi', 'o%ca%bbtkazildi'));
    assert_true(!Slug::same('News-One', 'news-one'), 'регистр букв приводится редиректом, как прежде');
});

test('Новость с закодированным адресом открывается, а не уходит в бесконечный редирект (БД)', function (): void {
    ensure_test_db();
    \App\Models\News::create([
        'title' => 'Маслаҳатлашув', 'slug' => 'maslahat-o%ca%bbtkazildi', 'content' => '<p>Матн</p>',
        'excerpt' => '', 'status' => 'published', 'published_at' => '2026-01-01 10:00:00',
        'lang' => \App\Core\Locale::current(),
    ]);
    $slug = (string) \App\Core\Database::pdo()->query("SELECT slug FROM news WHERE title = 'Маслаҳатлашув'")->fetchColumn();
    assert_contains('%ca%bb', $slug);

    $open = static function (string $requested): ?string {
        ob_start();
        try {
            (new \App\Controllers\Site\NewsController())->show(['slug' => $requested]);

            return null;
        } catch (RedirectException $redirect) {
            return $redirect->url;
        } finally {
            ob_end_clean();
        }
    };
    assert_same(null, $open(str_replace('%ca%bb', '%CA%BB', $slug)), 'так адрес присылает браузер');
    assert_contains($slug, (string) $open(strtoupper(substr($slug, 0, 1)) . substr($slug, 1)), 'чужой регистр букв — постоянный редирект');
});
